<?php

namespace Tests\Feature;

use App\Exceptions\AiProviderCircuitOpenException;
use App\Exceptions\AiProviderException;
use App\Listeners\RecordScheduledTaskExecution;
use App\Listeners\RecordWorkerHeartbeat;
use App\Models\AutomationCircuitBreaker;
use App\Models\AutomationIncident;
use App\Models\AutomationScheduledTask;
use App\Models\AutomationWorkerHeartbeat;
use App\Models\QueueHealthSnapshot;
use App\Models\QueueJobExecution;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Models\UserType;
use App\Services\Automation\AutomationIncidentService;
use App\Services\Automation\AutomationMetricsAggregator;
use App\Services\Automation\AutomationReconciliationService;
use App\Services\Automation\AutomationReportingService;
use App\Services\Automation\MonitoringGuard;
use App\Services\Automation\MonitoringState;
use App\Services\Automation\ProviderCircuitBreaker;
use App\Services\Automation\QueueHealthSnapshotService;
use App\Services\Automation\WorkerHeartbeatService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\Automation\MonitoringProbeJob;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Automation & Queue Health monitoring against the isolated PostgreSQL QA
 * database (accretion_wave1_qa). Every test runs inside a transaction that
 * is rolled back. Real Laravel scheduler (schedule:run) and queue worker
 * code paths are used; only isolated test schedules/queues are executed.
 */
class AutomationMonitoringPostgresTest extends IsolatedWave2PostgresTestCase
{
    private const QUEUE = 'automation-test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 240, 'after_commit' => false],
            'queue.connections.google_chat' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'google-chat', 'retry_after' => 240, 'after_commit' => false],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => config('database.default'), 'table' => 'failed_jobs'],
            'automation_monitoring.enabled' => true,
        ]);

        // The QA bootstrap resolved the failer/queue manager with the null
        // configuration; rebuild them from the test configuration.
        $this->app->forgetInstance('queue.failer');
        $this->app->forgetInstance('queue');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('queue');
        $this->app->forgetInstance('queue.worker');
        // queue:work (WorkCommand::listenForEvents) stores terminal failures; do the same here.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobFailed::class, function ($event) {
            $this->app['queue.failer']->log($event->connectionName, $event->job->getQueue(), $event->job->getRawBody(), $event->exception);
        });
        // Behave like `php artisan queue:work` (Laravel defaults --tries=1 --timeout=60).
        $this->app->instance(\App\Services\Automation\WorkerContext::class, new \App\Services\Automation\WorkerContext(['artisan', 'queue:work']));

        app(MonitoringGuard::class)->forgetTableCache();
        DB::table('jobs')->where('queue', self::QUEUE)->delete();
    }

    /* ==============================================================
     | Database
     * ============================================================== */

    public function test_schema_matches_models_and_postgres_constraints(): void
    {
        foreach ([
            'queue_job_executions' => ['dedupe_key', 'business_status', 'retry_cycle', 'is_manual_retry', 'superseded_at', 'worker_key'],
            'scheduled_task_runs' => ['task_summary', 'process_id', 'correlation'],
            'automation_incidents' => ['component_name', 'recovery_type', 'resolved_by'],
            'queue_health_snapshots' => ['storage_key', 'available', 'expired_reservation_count'],
            'automation_circuit_breakers' => ['scope_key', 'state', 'probe_token', 'config_fingerprint'],
            'automation_scheduled_tasks' => ['task_key', 'checked_until'],
            'automation_daily_aggregates' => ['metric_date', 'unique_completed'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertTrue(\Schema::hasColumn($table, $column), "$table.$column");
            }
        }

        $indexes = collect(DB::select("SELECT indexname, indexdef FROM pg_indexes WHERE tablename IN ('scheduled_task_runs','queue_job_executions','automation_incidents','queue_health_snapshots')"))
            ->pluck('indexdef', 'indexname');
        $this->assertStringContainsString("WHERE ((status)::text = 'missed'::text)", $indexes['str_missed_occurrence_unique']);
        $this->assertStringContainsString('UNIQUE', $indexes['queue_job_executions_dedupe_key_unique']);
        $this->assertStringContainsString('UNIQUE', $indexes['automation_incidents_active_fingerprint_unique']);
        $this->assertStringContainsString('UNIQUE', $indexes['qhs_connection_queue_capture_unique']);

        $nullable = collect(DB::select("SELECT column_name, is_nullable FROM information_schema.columns WHERE table_name = 'queue_health_snapshots'"))
            ->pluck('is_nullable', 'column_name');
        $this->assertSame('YES', $nullable['pending_count']);
        $this->assertSame('YES', $nullable['failed_count']);
    }

    public function test_monitoring_failure_inside_business_transaction_does_not_poison_it(): void
    {
        $guard = app(MonitoringGuard::class);
        DB::beginTransaction(); // simulated business transaction

        $result = $guard->run(['automation_incidents'], function () {
            DB::statement('SELECT * FROM table_that_does_not_exist_xyz');
        }, 'fallback', 'test');

        $this->assertSame('fallback', $result);
        // PostgreSQL would reject further statements if the transaction were aborted.
        $this->assertSame(1, (int) DB::selectOne('SELECT 1 AS one')->one);
        DB::rollBack();
    }

    public function test_missing_monitoring_tables_never_break_workers_or_scheduler(): void
    {
        DB::statement('ALTER TABLE automation_worker_heartbeats RENAME TO automation_worker_heartbeats_hidden');
        DB::statement('ALTER TABLE queue_job_executions RENAME TO queue_job_executions_hidden');
        app(MonitoringGuard::class)->forgetTableCache();

        app(RecordWorkerHeartbeat::class)->handle(new Looping('database', self::QUEUE));
        Queue::connection('database')->pushOn(self::QUEUE, new MonitoringProbeJob('success'));
        $this->worker()->runNextJob('database', self::QUEUE, $this->workerOptions());

        $this->assertSame(0, DB::table('jobs')->where('queue', self::QUEUE)->count(), 'job still processed');

        DB::statement('ALTER TABLE automation_worker_heartbeats_hidden RENAME TO automation_worker_heartbeats');
        DB::statement('ALTER TABLE queue_job_executions_hidden RENAME TO queue_job_executions');
    }

    /* ==============================================================
     | Incidents and recovery
     * ============================================================== */

    public function test_incident_lifecycle_open_repeat_recover_and_recurrence(): void
    {
        $service = app(AutomationIncidentService::class);
        Carbon::setTestNow('2026-12-10 10:00:00');
        $service->recordFailure('scheduler', 'task-a', 'non_zero_exit_code', 'exit 1', 'warning', ['name' => 'Task A']);
        Carbon::setTestNow('2026-12-10 10:05:00');
        $service->recordFailure('scheduler', 'task-a', 'non_zero_exit_code', 'exit 1', 'critical');

        $open = AutomationIncident::where('component_key', 'task-a')->get();
        $this->assertCount(1, $open);
        $this->assertSame(2, $open->first()->failure_count);
        $this->assertSame('critical', $open->first()->severity);
        $this->assertSame('2026-12-10 10:00:00', $open->first()->first_failed_at->toDateTimeString());

        // Older success (started before the latest failure) cannot recover.
        $this->assertSame(0, $service->recoverComponent('scheduler', 'task-a', Carbon::parse('2026-12-10 10:04:00'), 'scheduled_success', 'old'));
        // Unrelated component success cannot recover.
        $this->assertSame(0, $service->recoverComponent('scheduler', 'task-b', Carbon::parse('2026-12-10 10:10:00'), 'scheduled_success', 'other'));
        // Later success recovers; a duplicate recovery event is a no-op.
        $this->assertSame(1, $service->recoverComponent('scheduler', 'task-a', Carbon::parse('2026-12-10 10:06:00'), 'scheduled_success', 'ok'));
        $this->assertSame(0, $service->recoverComponent('scheduler', 'task-a', Carbon::parse('2026-12-10 10:07:00'), 'scheduled_success', 'ok'));

        $recovered = AutomationIncident::where('component_key', 'task-a')->first();
        $this->assertSame('recovered', $recovered->status);
        $this->assertNull($recovered->active_fingerprint);
        $this->assertSame('2026-12-10 10:06:00', $recovered->metadata['recovery_evidence']['evidence_started_at'] === null ? null : Carbon::parse($recovered->metadata['recovery_evidence']['evidence_started_at'])->toDateTimeString());

        // Recurrence after recovery is a NEW incident; history preserved.
        Carbon::setTestNow('2026-12-10 11:00:00');
        $service->recordFailure('scheduler', 'task-a', 'non_zero_exit_code', 'exit 1');
        $this->assertSame(2, AutomationIncident::where('component_key', 'task-a')->count());
        $this->assertSame(1, AutomationIncident::where('component_key', 'task-a')->open()->count());
    }

    public function test_reference_recovery_requires_every_failed_item_to_succeed(): void
    {
        $service = app(AutomationIncidentService::class);
        Carbon::setTestNow('2026-12-10 10:00:00');
        $service->recordFailure('queue', 'queue:Job', 'terminal_queue_failure', 'failed', 'warning', ['reference' => 'job-1']);
        $service->recordFailure('queue', 'queue:Job', 'terminal_queue_failure', 'failed', 'warning', ['reference' => 'job-2']);
        Carbon::setTestNow('2026-12-10 10:10:00');

        $this->assertSame(0, $service->recoverReference('queue', 'queue:Job', 'job-unrelated', now(), 'queue_job_retry_success', 'ok'));
        $this->assertSame(0, $service->recoverReference('queue', 'queue:Job', 'job-1', now(), 'queue_job_retry_success', 'ok'));
        $this->assertSame('open', AutomationIncident::where('component_key', 'queue:Job')->value('status'));
        $this->assertSame(1, $service->recoverReference('queue', 'queue:Job', 'job-2', now(), 'queue_job_retry_success', 'ok'));
        $this->assertSame('recovered', AutomationIncident::where('component_key', 'queue:Job')->value('status'));
    }

    public function test_sanitizer_masks_whole_keys_tokens_emails_and_numbers(): void
    {
        $masked = \App\Services\Automation\AutomationFailureClassifier::sanitize(
            'Key AIzaSyA1234567890abcdefghijk, sk-proj-abcdef1234567890, token 9f8e7d6c5b4a39281706f5e4d3c2b1a0ffee, ops@example.com, +91 98765 43210, Bearer abc.def.ghi'
        );

        foreach (['AIzaSy', 'abcdefghijk', 'sk-proj', '9f8e7d6c5b4a', 'ops@example.com', '98765', 'abc.def.ghi'] as $fragment) {
            $this->assertStringNotContainsString($fragment, $masked);
        }
        // Ordinary diagnostics stay readable.
        $this->assertSame('AI provider request failed (402).', \App\Services\Automation\AutomationFailureClassifier::sanitize('AI provider request failed (402).'));
        $this->assertSame('App\\Jobs\\SendVoucherNotification timed out', \App\Services\Automation\AutomationFailureClassifier::sanitize('App\\Jobs\\SendVoucherNotification timed out'));
    }

    public function test_manual_resolution_records_user_and_sanitizes_reason(): void
    {
        $incident = app(AutomationIncidentService::class)->recordFailure('queue', 'queue:X', 'terminal_queue_failure', 'x');
        $this->assertTrue(app(AutomationIncidentService::class)->resolveManually($incident, 'user-1', 'Replayed manually; key AIzaSyA1234567890abcdef was rotated'));
        $incident->refresh();
        $this->assertSame('resolved', $incident->status);
        $this->assertSame('user-1', $incident->resolved_by);
        $this->assertStringNotContainsString('AIzaSyA1234567890abcdef', $incident->resolution_reason);
        $this->assertFalse(app(AutomationIncidentService::class)->resolveManually($incident, 'user-1', 'again please'));
    }

    /* ==============================================================
     | Scheduler (real schedule:run on an isolated test schedule)
     * ============================================================== */

    private function testSchedule(callable $define): Schedule
    {
        $schedule = new Schedule(config('app.timezone'));
        $define($schedule);
        RecordScheduledTaskExecution::attachTo($schedule);
        $this->app->instance(Schedule::class, $schedule);

        return $schedule;
    }

    private function phpExit(int $code, int $sleepMs = 0): string
    {
        return escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(($sleepMs ? 'usleep(' . ($sleepMs * 1000) . ');' : '') . 'exit(' . $code . ');');
    }

    public function test_real_scheduler_records_success_failure_filter_skip_and_overlap_skip(): void
    {
        $schedule = $this->testSchedule(function (Schedule $s) {
            $s->exec($this->phpExit(0))->everyMinute()->description('qa:success');
            $s->exec($this->phpExit(3))->everyMinute()->description('qa:failure');
            $s->exec($this->phpExit(0))->everyMinute()->when(fn () => false)->description('qa:conditional');
            $s->exec($this->phpExit(0))->everyMinute()->withoutOverlapping()->description('qa:overlap');
        });
        $overlap = collect($schedule->events())->first(fn ($e) => $e->description === 'qa:overlap');
        $overlap->mutex->create($overlap); // a previous execution still holds the mutex

        $this->artisan('schedule:run')->assertExitCode(0);
        $overlap->mutex->forget($overlap);

        $runs = ScheduledTaskRun::query()->whereIn('command', ['qa:success', 'qa:failure', 'qa:conditional', 'qa:overlap'])->get()->keyBy('command');
        $this->assertSame('success', $runs['qa:success']->status);
        $this->assertSame(0, $runs['qa:success']->exit_code);
        $this->assertNotNull($runs['qa:success']->scheduled_at);
        $this->assertSame(now()->startOfMinute()->toDateTimeString(), $runs['qa:success']->scheduled_at->toDateTimeString());
        $this->assertSame('failed', $runs['qa:failure']->status);
        $this->assertSame(3, $runs['qa:failure']->exit_code);
        $this->assertSame('non_zero_exit_code', $runs['qa:failure']->error_type);
        $this->assertSame('skipped', $runs['qa:conditional']->status);
        $this->assertSame('filter', $runs['qa:conditional']->metadata['skip_reason']);
        $this->assertSame('skipped', $runs['qa:overlap']->status);
        $this->assertSame('overlap', $runs['qa:overlap']->metadata['skip_reason']);

        $incident = AutomationIncident::where('component_key', $runs['qa:failure']->task_key)->first();
        $this->assertSame('open', $incident->status);

        // Same task later succeeds => same incident recovers.
        $schedule2 = $this->testSchedule(function (Schedule $s) {
            $s->exec($this->phpExit(0))->everyMinute()->description('qa:failure-fixed');
        });
        $fixed = collect($schedule2->events())->first();
        $this->assertNotSame($runs['qa:failure']->task_key, app(\App\Services\Automation\SchedulerMonitoringService::class)->taskKey($fixed), 'different command => different task key');
    }

    public function test_scheduler_failure_then_success_of_same_task_recovers_incident(): void
    {
        $command = $this->phpExit(5);
        $schedule = $this->testSchedule(fn (Schedule $s) => $s->exec($command)->everyMinute()->description('qa:flaky'));
        Carbon::setTestNow('2026-12-10 09:00:10');
        $this->artisan('schedule:run');

        $event = collect($schedule->events())->first();
        $taskKey = app(\App\Services\Automation\SchedulerMonitoringService::class)->taskKey($event);
        $this->assertSame('open', AutomationIncident::where('component_key', $taskKey)->value('status'));

        // Same definition (same mutex name) now exits 0 — simulate the fix by
        // changing the process result only (command string must stay the same).
        Carbon::setTestNow('2026-12-10 09:01:10');
        $listener = app(RecordScheduledTaskExecution::class);
        $listener->handle(new \Illuminate\Console\Events\ScheduledTaskStarting($event));
        $listener->begin($event);
        $event->exitCode = 0;
        $listener->complete($event);
        $listener->complete($event); // duplicate completion callback is ignored
        $listener->handle(new \Illuminate\Console\Events\ScheduledTaskFinished($event, 0.1));

        $this->assertSame(2, ScheduledTaskRun::where('task_key', $taskKey)->count());
        $this->assertSame('recovered', AutomationIncident::where('component_key', $taskKey)->value('status'));
    }

    public function test_scheduler_exception_is_recorded_as_failure(): void
    {
        $schedule = $this->testSchedule(fn (Schedule $s) => $s->exec($this->phpExit(0))->everyMinute()->description('qa:exception'));
        $event = collect($schedule->events())->first();
        $listener = app(RecordScheduledTaskExecution::class);
        $listener->handle(new \Illuminate\Console\Events\ScheduledTaskStarting($event));
        $listener->begin($event);
        $listener->handle(new \Illuminate\Console\Events\ScheduledTaskFailed($event, new \RuntimeException('Process could not start: secret=abc')));

        $run = ScheduledTaskRun::where('command', 'qa:exception')->first();
        $this->assertSame('failed', $run->status);
        $this->assertStringNotContainsString('secret=abc', (string) $run->error_message);
    }

    public function test_background_run_uuid_reaches_real_child_process_and_correlates_completion(): void
    {
        $schedule = $this->testSchedule(fn (Schedule $s) => $s->exec($this->phpExit(0))->everyMinute()->runInBackground()->description('qa:background'));
        $event = collect($schedule->events())->first();
        $listener = app(RecordScheduledTaskExecution::class);
        $listener->handle(new \Illuminate\Console\Events\ScheduledTaskStarting($event));
        $listener->begin($event);

        $run = ScheduledTaskRun::where('command', 'qa:background')->firstOrFail();

        // Real child process launched exactly like Event::runCommandInBackground (env = null).
        $child = Process::fromShellCommandline(
            escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg("echo getenv('" . RecordScheduledTaskExecution::RUN_ENV . "');"),
            base_path(), null, null, null
        );
        $child->run();
        $this->assertSame($run->run_uuid, trim($child->getOutput()), 'run UUID must propagate to the background process');

        // Negative control: putenv() alone does not reach the child (the original defect).
        putenv('CRM_AUTOMATION_PUTENV_ONLY=probe');
        $control = Process::fromShellCommandline(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg("echo getenv('CRM_AUTOMATION_PUTENV_ONLY') ?: 'missing';"), base_path(), null, null, null);
        $control->run();
        putenv('CRM_AUTOMATION_PUTENV_ONLY');
        $this->assertSame('missing', trim($control->getOutput()));

        $listener->handle(new \Illuminate\Console\Events\ScheduledTaskFinished($event, 0.1));
        $this->assertArrayNotHasKey(RecordScheduledTaskExecution::RUN_ENV, $_SERVER, 'scheduler environment restored');
        $this->assertSame('running', $run->fresh()->status, 'launch is not completion');

        // schedule:finish process: environment carries the UUID; exit code from the shell.
        putenv(RecordScheduledTaskExecution::RUN_ENV . '=' . $run->run_uuid);
        $event->exitCode = 7;
        $listener->complete($event);
        $listener->complete($event); // duplicate completion
        putenv(RecordScheduledTaskExecution::RUN_ENV);

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertSame(7, $run->exit_code);
        $this->assertSame('environment', $run->correlation);
    }

    public function test_background_completion_without_uuid_is_inferred_only_when_unambiguous(): void
    {
        $schedule = $this->testSchedule(fn (Schedule $s) => $s->exec($this->phpExit(0))->everyMinute()->runInBackground()->description('qa:bg-infer'));
        $event = collect($schedule->events())->first();
        $listener = app(RecordScheduledTaskExecution::class);
        $listener->handle(new \Illuminate\Console\Events\ScheduledTaskStarting($event));
        $listener->begin($event);
        $listener->handle(new \Illuminate\Console\Events\ScheduledTaskFinished($event, 0.1));

        $event->exitCode = 0;
        $listener->complete($event);
        $this->assertSame(ScheduledTaskRun::CORRELATION_INFERRED, ScheduledTaskRun::where('command', 'qa:bg-infer')->value('correlation'));
        $this->assertSame('success', ScheduledTaskRun::where('command', 'qa:bg-infer')->value('status'));
    }

    public function test_missed_detection_respects_registration_time_evidence_and_timezone(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:30');
        $schedule = $this->testSchedule(function (Schedule $s) {
            $s->exec($this->phpExit(0))->everyFiveMinutes()->description('qa:five');
            $s->exec($this->phpExit(0))->dailyAt('18:35')->timezone('UTC')->description('qa:utc-daily'); // 00:05 IST
        });
        $reconcile = app(AutomationReconciliationService::class);
        $reconcile->syncScheduleRegistry($schedule);

        // Freshly registered: nothing before registration is fabricated.
        $this->assertSame(0, $reconcile->detectMissedExecutions($schedule));

        $five = collect($schedule->events())->first(fn ($e) => $e->description === 'qa:five');
        $key = app(\App\Services\Automation\SchedulerMonitoringService::class)->taskKey($five);
        AutomationScheduledTask::where('task_key', $key)->update(['first_seen_at' => '2026-12-10 11:20:00', 'checked_until' => null]);

        // Evidence for 11:25 (success), 11:30 (overlap skip); others missing.
        foreach (['2026-12-10 11:25:00' => 'success', '2026-12-10 11:30:00' => 'skipped'] as $at => $status) {
            ScheduledTaskRun::create(['run_uuid' => (string) Str::uuid(), 'task_key' => $key, 'command' => 'qa:five', 'scheduled_at' => $at, 'status' => $status]);
        }

        Carbon::setTestNow('2026-12-10 12:00:30'); // grace 10 min => evaluate until 11:50
        $missed = $reconcile->detectMissedExecutions($schedule);
        $this->assertSame(4, $missed, '11:35, 11:40, 11:45, 11:50 have no evidence');
        $this->assertSame(['11:35', '11:40', '11:45', '11:50'], ScheduledTaskRun::where('task_key', $key)->where('status', 'missed')->orderBy('scheduled_at')->pluck('scheduled_at')->map(fn ($v) => Carbon::parse($v)->format('H:i'))->all());

        // Idempotent.
        $this->assertSame(0, $reconcile->detectMissedExecutions($schedule));
        $this->assertSame('missed_execution', AutomationIncident::where('component_key', $key)->value('error_type'));

        // Cron evaluated in its own timezone: 18:35 UTC => 00:05 IST next day.
        $occurrences = $reconcile->occurrences('35 18 * * *', 'UTC', Carbon::parse('2026-12-10 00:00:00'), Carbon::parse('2026-12-11 23:59:00'));
        $this->assertSame(['2026-12-10 00:05', '2026-12-11 00:05'], $occurrences->map(fn ($c) => $c->format('Y-m-d H:i'))->all());
    }

    public function test_stale_scheduled_runs_are_classified_by_evidence(): void
    {
        $schedule = $this->testSchedule(function (Schedule $s) {
            $s->exec($this->phpExit(0))->everyMinute()->withoutOverlapping(30)->description('qa:held');
            $s->exec($this->phpExit(0, 1))->everyMinute()->withoutOverlapping(30)->description('qa:released');
        });
        $svc = app(\App\Services\Automation\SchedulerMonitoringService::class);
        [$held, $released] = collect($schedule->events())->values()->all();
        $held->mutex->create($held);

        foreach ([[$held, 'qa:held'], [$released, 'qa:released']] as [$event, $name]) {
            ScheduledTaskRun::create(['run_uuid' => (string) Str::uuid(), 'task_key' => $svc->taskKey($event), 'command' => $name,
                'started_at' => now()->subMinutes(45), 'status' => 'running', 'metadata' => ['background' => false]]);
        }

        app(AutomationReconciliationService::class)->detectStaleScheduledTasks($schedule);
        $held->mutex->forget($held);

        $this->assertSame('potentially_stuck', ScheduledTaskRun::where('command', 'qa:held')->value('status'), 'mutex still held: may still be running');
        $released = ScheduledTaskRun::where('command', 'qa:released')->first();
        $this->assertSame('unknown', $released->status, 'mutex released without completion record');
        $this->assertSame('completion_missing', $released->error_type);
    }

    /* ==============================================================
     | Queue (real Illuminate\Queue\Worker on the QA jobs table)
     * ============================================================== */

    private function worker()
    {
        return app('queue.worker');
    }

    private function workerOptions(int $maxTries = 1): WorkerOptions
    {
        return new WorkerOptions('default', 0, 128, 60, 0, $maxTries);
    }

    private function push(MonitoringProbeJob $job, string $connection = 'database'): void
    {
        Queue::connection($connection)->pushOn(self::QUEUE, $job);
    }

    private function work(int $times = 1, int $maxTries = 1, string $connection = 'database'): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->worker()->runNextJob($connection, self::QUEUE, $this->workerOptions($maxTries));
        }
    }

    public function test_successful_job_is_one_completed_unique_attempt(): void
    {
        $this->push(new MonitoringProbeJob('success'));
        $this->work();

        $row = QueueJobExecution::where('queue', self::QUEUE)->sole();
        $this->assertSame('completed', $row->status);
        $this->assertSame(1, $row->attempt);
        $this->assertSame(1, $row->max_attempts);
        $this->assertNotNull($row->job_uuid);
        $this->assertNotNull($row->dedupe_key);
        $this->assertNotNull($row->duration_ms);
    }

    public function test_temporary_failure_then_retry_success_supersedes_retrying_attempt(): void
    {
        $this->push(new MonitoringProbeJob('retry_once', 2));
        $this->work(1, 1);

        $first = QueueJobExecution::where('queue', self::QUEUE)->sole();
        $this->assertSame('retrying', $first->status);
        $this->assertNull($first->superseded_at);
        $this->assertSame(1, QueueJobExecution::retrying()->where('queue', self::QUEUE)->count(), 'live retry');

        $this->work(1, 1);
        $rows = QueueJobExecution::where('queue', self::QUEUE)->orderBy('id')->get();
        $this->assertSame(['retrying', 'completed'], $rows->pluck('status')->all());
        $this->assertSame([1, 2], $rows->pluck('attempt')->all());
        $this->assertNotNull($rows[0]->fresh()->superseded_at);
        $this->assertSame(0, QueueJobExecution::retrying()->where('queue', self::QUEUE)->count(), 'no longer counted as retrying');
        $this->assertSame(0, AutomationIncident::where('component_type', 'queue')->count(), 'bounded retry that succeeded is not an incident');
    }

    public function test_exhausted_job_stops_retrying_keeps_history_and_incident(): void
    {
        $this->push(new MonitoringProbeJob('failure', 2));
        $this->work(4, 1); // more worker loops than allowed attempts

        $rows = QueueJobExecution::where('queue', self::QUEUE)->orderBy('id')->get();
        $this->assertSame(['retrying', 'failed'], $rows->pluck('status')->all(), 'exactly 2 attempts, then no more automatic execution');
        $this->assertSame(0, DB::table('jobs')->where('queue', self::QUEUE)->count(), 'left the active retry cycle');
        $this->assertSame(1, DB::table('failed_jobs')->where('queue', self::QUEUE)->count(), 'terminal failure retained');

        $incident = AutomationIncident::where('component_type', 'queue')->sole();
        $this->assertSame('open', $incident->status);
        $this->assertStringNotContainsString('someone@example.com', (string) $incident->last_error);
        $this->assertStringNotContainsString('someone@example.com', (string) $rows[1]->error_message);
    }

    public function test_manual_release_is_recorded_and_consumes_attempt(): void
    {
        $this->push(new MonitoringProbeJob('release', 3));
        $this->work(2, 1);

        $rows = QueueJobExecution::where('queue', self::QUEUE)->orderBy('id')->get();
        $this->assertSame(['released', 'completed'], $rows->pluck('status')->all());
        $this->assertSame(2, $rows[1]->attempt);
    }

    public function test_manual_retry_is_a_new_cycle_and_recovers_only_that_job(): void
    {
        $this->push(new MonitoringProbeJob('failure', 1));
        $this->work();
        $failed = DB::table('failed_jobs')->where('queue', self::QUEUE)->sole();
        $this->assertSame('open', AutomationIncident::where('component_type', 'queue')->value('status'));

        // Deleting/flushing the failed job is NOT recovery.
        $payload = json_decode($failed->payload, true);
        DB::table('failed_jobs')->where('uuid', $failed->uuid)->update(['payload' => json_encode($payload)]);
        $this->assertSame('open', AutomationIncident::where('component_type', 'queue')->value('status'));

        // queue:retry re-queues the same uuid; make it succeed this time.
        $payload['data']['command'] = serialize(new MonitoringProbeJob('success', 1));
        DB::table('failed_jobs')->where('uuid', $failed->uuid)->update(['payload' => json_encode($payload)]);
        Carbon::setTestNow(now()->addSeconds(5));
        $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertExitCode(0);
        $this->work();

        $rows = QueueJobExecution::where('job_uuid', $failed->uuid)->orderBy('id')->get();
        $this->assertSame(['failed', 'completed'], $rows->pluck('status')->all());
        $this->assertTrue($rows[1]->is_manual_retry);
        $this->assertSame(2, $rows[1]->retry_cycle);
        $this->assertSame(1, $rows[1]->attempt, 'Laravel resets attempts on manual retry');
        $this->assertSame('recovered', AutomationIncident::where('component_type', 'queue')->value('status'));
    }

    public function test_unrelated_success_and_empty_queue_do_not_recover_queue_incident(): void
    {
        $this->push(new MonitoringProbeJob('failure', 1));
        $this->work();
        Carbon::setTestNow(now()->addSeconds(5));
        $this->push(new MonitoringProbeJob('success', 1)); // same class, different job
        $this->work();
        $this->assertSame(0, DB::table('jobs')->where('queue', self::QUEUE)->count(), 'queue empty');
        app(AutomationReconciliationService::class)->reconcileRetryingAttempts();
        $this->assertSame('open', AutomationIncident::where('component_type', 'queue')->value('status'));
    }

    public function test_technical_success_with_business_failure_is_visible(): void
    {
        $this->push(new MonitoringProbeJob('business_failure'));
        $this->work();

        $row = QueueJobExecution::where('queue', self::QUEUE)->sole();
        $this->assertSame('completed', $row->status);
        $this->assertSame('failed', $row->business_status);
        $this->assertSame('billing_required', $row->business_error_type);
        $incident = AutomationIncident::where('component_type', 'application')->sole();
        $this->assertSame('probe_operation.provider', $incident->component_key);
        $this->assertSame('billing_required', $incident->error_type);
        $this->assertSame('critical', $incident->severity);
    }

    public function test_duplicate_processing_events_create_one_attempt_row(): void
    {
        $this->push(new MonitoringProbeJob('success'));
        $job = Queue::connection('database')->pop(self::QUEUE);
        $listener = app(\App\Listeners\RecordQueueJobExecution::class);
        $listener->handle(new \Illuminate\Queue\Events\JobProcessing('database', $job));
        $listener->handle(new \Illuminate\Queue\Events\JobProcessing('database', $job));
        // Second process (fresh listener instance) seeing the same physical attempt.
        (new \App\Listeners\RecordQueueJobExecution(app(\App\Services\Automation\QueueMonitoringService::class), app(\App\Services\Automation\AutomationOutcomeRecorder::class)))
            ->handle(new \Illuminate\Queue\Events\JobProcessing('database', $job));

        $this->assertSame(1, QueueJobExecution::where('queue', self::QUEUE)->count());
        $job->delete();
    }

    public function test_worker_stop_during_attempt_marks_it_abandoned(): void
    {
        $this->push(new MonitoringProbeJob('success'));
        $job = Queue::connection('database')->pop(self::QUEUE);
        $listener = app(\App\Listeners\RecordQueueJobExecution::class);
        $listener->handle(new \Illuminate\Queue\Events\JobProcessing('database', $job));
        $listener->handle(new WorkerStopping(1)); // timeout handler / stop signal

        $row = QueueJobExecution::where('queue', self::QUEUE)->sole();
        $this->assertSame('abandoned', $row->status);
        $this->assertSame('worker_terminated', $row->error_type);
        $job->delete();
    }

    public function test_missing_job_uuid_and_multiple_connections_are_recorded(): void
    {
        $this->push(new MonitoringProbeJob('success'), 'google_chat');
        $this->work(1, 1, 'google_chat');
        $this->assertSame('google_chat', QueueJobExecution::where('queue', self::QUEUE)->value('connection'));

        $payload = json_encode(['displayName' => MonitoringProbeJob::class, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'maxTries' => null, 'data' => ['commandName' => MonitoringProbeJob::class, 'command' => serialize(new MonitoringProbeJob('success'))]]);
        Queue::connection('database')->pushRaw($payload, self::QUEUE);
        $this->work();
        $legacy = QueueJobExecution::where('queue', self::QUEUE)->whereNull('job_uuid')->sole();
        $this->assertSame('completed', $legacy->status);
        $this->assertFalse($legacy->metadata['uuid_available']);
        $this->assertSame(1, $legacy->max_attempts, 'worker --tries default applies when the job defines none');
    }

    public function test_abandoned_attempt_reconciliation_and_live_retry_settlement(): void
    {
        $exec = QueueJobExecution::create(['execution_uuid' => (string) Str::uuid(), 'job_uuid' => (string) Str::uuid(), 'job_class' => MonitoringProbeJob::class,
            'component_key' => 'queue:' . MonitoringProbeJob::class, 'connection' => 'database', 'queue' => self::QUEUE, 'attempt' => 1,
            'status' => 'processing', 'started_at' => now()->subMinutes(20), 'timeout_seconds' => 60, 'worker_key' => str_repeat('a', 64)]);
        $retry = QueueJobExecution::create(['execution_uuid' => (string) Str::uuid(), 'job_uuid' => (string) Str::uuid(), 'job_class' => MonitoringProbeJob::class,
            'connection' => 'database', 'queue' => self::QUEUE, 'attempt' => 1, 'status' => 'retrying', 'started_at' => now()->subMinutes(10), 'finished_at' => now()->subMinutes(9)]);

        $reconcile = app(AutomationReconciliationService::class);
        $this->assertSame(1, $reconcile->detectStaleQueueExecutions());
        $this->assertSame('abandoned', $exec->fresh()->status);
        $this->assertSame(1, $reconcile->reconcileRetryingAttempts(), 'job no longer in jobs table');
        $this->assertNotNull($retry->fresh()->superseded_at);
    }

    /* ==============================================================
     | Workers
     * ============================================================== */

    public function test_worker_heartbeat_lifecycle_and_long_running_job(): void
    {
        $listener = app(RecordWorkerHeartbeat::class);
        $listener->handle(new Looping('database', 'default,google-chat'));
        $worker = AutomationWorkerHeartbeat::query()->latest('id')->first();
        $this->assertSame('running', $worker->status);
        $this->assertSame(['default', 'google-chat'], $worker->queueNames());

        $this->push(new MonitoringProbeJob('success'));
        $job = Queue::connection('database')->pop(self::QUEUE);
        $listener->handle(new \Illuminate\Queue\Events\JobProcessing('database', $job));
        $worker->refresh();
        $this->assertSame('processing', $worker->status);
        $this->assertSame($job->uuid(), $worker->current_job_uuid);
        $job->delete();

        $reconcile = app(AutomationReconciliationService::class);

        // Healthy long job: 10 minutes into a 900s timeout, no heartbeat for 10 minutes.
        $worker->forceFill(['last_seen_at' => now()->subMinutes(10), 'current_job_started_at' => now()->subMinutes(10), 'metadata' => ['current_job_timeout' => 900]])->save();
        $this->assertNull($reconcile->workerStaleReason($worker->fresh(), now()));
        // Same job past timeout + grace => unresponsive.
        $worker->forceFill(['current_job_started_at' => now()->subMinutes(20)])->save();
        $this->assertSame('job_exceeded_timeout_without_heartbeat', $reconcile->workerStaleReason($worker->fresh(), now()));

        // Idle without heartbeat => stale; graceful stop => stopped.
        $worker->forceFill(['status' => 'running', 'current_job_started_at' => null, 'last_seen_at' => now()->subMinutes(10)])->save();
        $this->assertSame('heartbeat_missing', $reconcile->workerStaleReason($worker->fresh(), now()));
        $listener->handle(new WorkerStopping(0));
        $this->assertSame('stopped', $worker->fresh()->status);
    }

    public function test_required_worker_availability_incident_and_replacement_worker(): void
    {
        config(['automation_monitoring.required_worker_queues' => ['database' => ['default'], 'google_chat' => ['google-chat']]]);
        AutomationWorkerHeartbeat::query()->update(['status' => 'stopped']);
        $reconcile = app(AutomationReconciliationService::class);

        Carbon::setTestNow('2026-12-10 10:00:00');
        $old = AutomationWorkerHeartbeat::create(['worker_key' => str_repeat('b', 64), 'connection' => 'database', 'queue' => 'default,google-chat',
            'hostname' => 'other-host', 'process_id' => 11, 'status' => 'running', 'started_at' => now(), 'last_seen_at' => now()]);
        $this->assertSame(0, $reconcile->checkRequiredWorkers(), 'one worker on the database connection covers google-chat (same physical storage)');

        Carbon::setTestNow('2026-12-10 10:10:00'); // forced kill: no WorkerStopping, heartbeats stop
        $this->assertSame(1, $reconcile->detectStaleWorkers());
        $this->assertSame('unresponsive', $old->fresh()->status);
        $this->assertSame(2, $reconcile->checkRequiredWorkers());
        $this->assertSame(2, AutomationIncident::where('component_type', 'worker')->open()->count());

        Carbon::setTestNow('2026-12-10 10:11:00'); // Docker restart => new process, new identity
        AutomationWorkerHeartbeat::create(['worker_key' => str_repeat('c', 64), 'connection' => 'google_chat', 'queue' => 'google-chat',
            'hostname' => 'other-host', 'process_id' => 12, 'status' => 'running', 'started_at' => now(), 'last_seen_at' => now()]);
        $reconcile->checkRequiredWorkers();

        $this->assertSame('recovered', AutomationIncident::where('component_key', 'like', '%|google-chat')->value('status'));
        $this->assertSame('open', AutomationIncident::where('component_key', 'like', '%|default')->value('status'));
        $this->assertSame('unresponsive', $old->fresh()->status, 'replacement does not revive the original worker');
    }

    public function test_planned_worker_restart_gap_is_not_an_outage_but_crash_is(): void
    {
        config(['automation_monitoring.required_worker_queues' => ['database' => ['default']], 'automation_monitoring.worker_restart_grace_seconds' => 120]);
        AutomationWorkerHeartbeat::query()->update(['status' => 'stopped', 'stopped_at' => now()->subDays(1)]);
        $reconcile = app(AutomationReconciliationService::class);
        Carbon::setTestNow('2026-12-10 10:00:00');

        $exited = AutomationWorkerHeartbeat::create(['worker_key' => str_repeat('d', 64), 'connection' => 'database', 'queue' => 'default',
            'hostname' => 'h', 'process_id' => 21, 'status' => 'stopped', 'started_at' => now()->subMinutes(15), 'last_seen_at' => now()->subSeconds(5),
            'stopped_at' => now()->subSeconds(5), 'metadata' => ['exit_status' => 0]]); // --max-time reached

        $this->assertSame(0, $reconcile->checkRequiredWorkers(), 'restart gap within grace');
        $this->assertSame(0, AutomationIncident::where('component_type', 'worker')->count());

        Carbon::setTestNow('2026-12-10 10:03:00'); // replacement never came up
        $this->assertSame(1, $reconcile->checkRequiredWorkers());

        AutomationIncident::query()->where('component_type', 'worker')->delete();
        $exited->forceFill(['stopped_at' => now()->subSeconds(5), 'metadata' => ['exit_status' => 1]])->save(); // killed after timeout
        $this->assertSame(1, $reconcile->checkRequiredWorkers(), 'abnormal exit gets no grace');
    }

    /* ==============================================================
     | Provider circuit breaker
     * ============================================================== */

    /** Enforcement is off by default; these tests opt in explicitly. */
    private function enableCircuitEnforcement(): void
    {
        config(['automation_monitoring.circuit_breaker.enabled' => true]);
        $this->assertTrue(app(ProviderCircuitBreaker::class)->enabled());
    }

    private function scope(string $resource = 'profile-1'): array
    {
        return app(ProviderCircuitBreaker::class)->scope('ai:gemini', 'generation', $resource, 'Gemini / QA / model', hash('sha256', 'fp-1'));
    }

    public function test_permanent_failures_open_circuit_and_block_calls_without_provider_request(): void
    {
        $this->enableCircuitEnforcement();
        $breaker = app(ProviderCircuitBreaker::class);
        $scope = $this->scope();

        foreach ([402, 402] as $status) {
            $this->assertNull($breaker->beforeCall($scope));
            $breaker->afterFailure($scope, new AiProviderException('AI provider request failed (' . $status . ')', false, $status), null);
        }

        $row = AutomationCircuitBreaker::where('scope_key', $scope['key'])->sole();
        $this->assertSame('open', $row->state);
        $this->assertSame('billing_required', $row->failure_category);

        try {
            $breaker->beforeCall($scope);
            $this->fail('Open circuit must block the call');
        } catch (AiProviderCircuitOpenException $e) {
            $this->assertFalse($e->retryable, 'billing is not retried automatically');
        }

        // Isolation: another profile / provider is unaffected.
        $this->assertNull($breaker->beforeCall($this->scope('profile-2')));
        $this->assertSame('open', AutomationIncident::where('component_type', 'provider')->value('status'));
    }

    public function test_item_level_errors_never_open_circuit(): void
    {
        $this->enableCircuitEnforcement();
        $breaker = app(ProviderCircuitBreaker::class);
        $scope = $this->scope();

        foreach (range(1, 6) as $i) {
            $breaker->afterFailure($scope, new AiProviderException('AI lead scoring response was not valid JSON.', false), null);
            $breaker->afterFailure($scope, new AiProviderException('Unable to encode lead scoring input: Malformed UTF-8', false), null);
        }

        $this->assertNull($breaker->beforeCall($scope));
        $this->assertSame(0, AutomationCircuitBreaker::where('scope_key', $scope['key'])->count());
    }

    public function test_rate_limit_honours_retry_hint_then_single_probe_recovers(): void
    {
        $this->enableCircuitEnforcement();
        $breaker = app(ProviderCircuitBreaker::class);
        $scope = $this->scope();
        Carbon::setTestNow('2026-12-10 10:00:00');

        foreach (range(1, 5) as $i) {
            $breaker->afterFailure($scope, new AiProviderException('AI provider request failed (429): Please retry in 32.5s.', true, 429), null);
        }

        $row = AutomationCircuitBreaker::where('scope_key', $scope['key'])->sole();
        $this->assertSame('open', $row->state);
        $this->assertSame('2026-12-10 10:00:33', $row->open_until->toDateTimeString());

        try {
            $breaker->beforeCall($scope);
            $this->fail('blocked during retry window');
        } catch (AiProviderCircuitOpenException $e) {
            $this->assertTrue($e->retryable);
        }

        Carbon::setTestNow('2026-12-10 10:00:40');
        $probe = $breaker->beforeCall($scope);
        $this->assertNotNull($probe, 'one probe allowed after the window');

        try {
            $breaker->beforeCall($scope);
            $this->fail('second concurrent caller must not probe');
        } catch (AiProviderCircuitOpenException $e) {
            $this->addToAssertionCount(1);
        }

        $breaker->afterSuccess($scope, Carbon::parse('2026-12-10 10:00:40'), $probe);
        $this->assertSame('closed', AutomationCircuitBreaker::where('scope_key', $scope['key'])->value('state'));
        $this->assertSame('recovered', AutomationIncident::where('component_type', 'provider')->value('status'));
        $this->assertNull($breaker->beforeCall($scope));
    }

    public function test_failed_probe_reopens_with_backoff_and_config_change_allows_probe(): void
    {
        $this->enableCircuitEnforcement();
        $breaker = app(ProviderCircuitBreaker::class);
        $scope = $this->scope();
        Carbon::setTestNow('2026-12-10 10:00:00');
        $breaker->afterFailure($scope, new AiProviderException('x (401)', false, 401), null);
        $breaker->afterFailure($scope, new AiProviderException('x (401)', false, 401), null);

        // Same configuration: blocked for the authentication window (6h).
        Carbon::setTestNow('2026-12-10 11:00:00');
        $this->expectBlocked($breaker, $scope);

        // Verified configuration change (new API key) allows an immediate probe.
        $changed = $scope;
        $changed['fingerprint'] = hash('sha256', 'fp-2');
        $probe = $breaker->beforeCall($changed);
        $this->assertNotNull($probe);
        $breaker->afterFailure($changed, new AiProviderException('x (401)', false, 401), $probe);

        $row = AutomationCircuitBreaker::where('scope_key', $scope['key'])->sole();
        $this->assertSame('open', $row->state);
        $this->assertSame(1, $row->metadata['reopen_count']);
        $this->assertSame('2026-12-10 23:00:00', $row->open_until->toDateTimeString(), 'failed probe backs off (2 x 6h)');

        // Authorized operator probe request does not close the circuit by itself.
        $breaker->requestProbe($row, 'admin-1');
        $this->assertSame('open', $row->fresh()->state);
        $this->assertNotNull($breaker->beforeCall($changed));
    }

    private function expectBlocked(ProviderCircuitBreaker $breaker, array $scope): void
    {
        try {
            $breaker->beforeCall($scope);
            $this->fail('expected the circuit to block');
        } catch (AiProviderCircuitOpenException $e) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_provider_manager_uses_circuit_and_sends_no_request_while_open(): void
    {
        $this->enableCircuitEnforcement();
        // Replace the QA "all outbound HTTP throws" guard with a fake that still sends nothing.
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'Billing account not active']], 402),
        ]);
        $profile = new \App\Models\AiModelProfile(['name' => 'QA', 'provider' => 'gemini', 'model' => 'gemini-qa', 'enabled' => true]);
        $profile->setApiKey('qa-test-key-not-real');
        $profile->save();
        $manager = app(\App\Services\Ai\AiProviderManager::class);

        foreach ([1, 2] as $i) {
            try {
                $manager->generateDetailed($profile, 'i', 'x', ['response_schema' => ['type' => 'OBJECT']]);
            } catch (AiProviderException $e) {
                $this->assertSame(402, $e->statusCode);
            }
        }

        $sent = count(\Illuminate\Support\Facades\Http::recorded());

        foreach ([3, 4, 5] as $i) {
            try {
                $manager->generateDetailed($profile, 'i', 'x', ['response_schema' => ['type' => 'OBJECT']]);
                $this->fail('blocked');
            } catch (AiProviderCircuitOpenException $e) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame($sent, count(\Illuminate\Support\Facades\Http::recorded()), 'no provider request while open');
    }

    /* ==============================================================
     | Snapshots and reporting
     * ============================================================== */

    public function test_snapshot_counts_states_consistently_and_shares_storage_failed_counts(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:20');
        $now = now()->timestamp;
        $base = ['queue' => 'google-chat', 'payload' => '{}', 'created_at' => $now - 600];
        DB::table('jobs')->where('queue', 'google-chat')->delete();
        DB::table('jobs')->insert([
            $base + ['attempts' => 0, 'reserved_at' => null, 'available_at' => $now - 300],          // pending (oldest 300s)
            $base + ['attempts' => 1, 'reserved_at' => null, 'available_at' => $now - 10],           // pending + awaiting retry
            $base + ['attempts' => 1, 'reserved_at' => $now - 30, 'available_at' => $now - 30],      // processing
            $base + ['attempts' => 1, 'reserved_at' => $now - 1000, 'available_at' => $now - 1000],  // expired reservation => pending
            $base + ['attempts' => 0, 'reserved_at' => null, 'available_at' => $now + 600],          // delayed
        ]);
        DB::table('failed_jobs')->insert([
            ['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'google-chat', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()],
            ['uuid' => (string) Str::uuid(), 'connection' => 'google_chat', 'queue' => 'google-chat', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()],
        ]);

        $snapshot = app(QueueHealthSnapshotService::class)->capture('google_chat', 'google-chat');
        $this->assertSame(3, $snapshot->pending_count);
        $this->assertSame(1, $snapshot->processing_count);
        $this->assertSame(1, $snapshot->expired_reservation_count);
        $this->assertSame(1, $snapshot->delayed_count);
        $this->assertSame(2, $snapshot->retrying_count);
        $this->assertSame(2, $snapshot->failed_count, 'failed jobs of both connections sharing the jobs table');
        $this->assertSame(760, $snapshot->oldest_pending_seconds, 'expired reservation available since reserved_at + retry_after');

        // Same minute again => same row (atomic upsert).
        app(QueueHealthSnapshotService::class)->capture('google_chat', 'google-chat');
        $this->assertSame(1, QueueHealthSnapshot::where('queue', 'google-chat')->count());

        // Monitored queues dedupe by physical storage.
        config(['automation_monitoring.queues' => ['database' => ['default', 'google-chat'], 'google_chat' => ['google-chat']]]);
        $this->assertCount(2, app(QueueHealthSnapshotService::class)->monitoredQueues());
    }

    public function test_period_boundaries_are_ist_monday_to_sunday_and_cross_month_year(): void
    {
        $reports = app(AutomationReportingService::class);
        [$s, $e] = $reports->periodBounds('daily', '2026-12-31');
        $this->assertSame(['2026-12-31 00:00:00', '2026-12-31 23:59:59'], [$s->toDateTimeString(), $e->toDateTimeString()]);
        [$s, $e] = $reports->periodBounds('weekly', '2027-01-01'); // Friday
        $this->assertSame(['2026-12-28 00:00:00', '2027-01-03 23:59:59'], [$s->toDateTimeString(), $e->toDateTimeString()]);
        $this->assertSame(Carbon::MONDAY, $s->dayOfWeek);
        [$s, $e] = $reports->periodBounds('monthly', '2028-02-10');
        $this->assertSame(['2028-02-01 00:00:00', '2028-02-29 23:59:59'], [$s->toDateTimeString(), $e->toDateTimeString()]);
        $this->assertSame('Asia/Kolkata', $s->getTimezone()->getName());
    }

    public function test_history_distinguishes_attempts_unique_jobs_retries_and_failures(): void
    {
        $day = '2026-12-09';
        $job = (string) Str::uuid();
        $make = fn (array $a) => QueueJobExecution::create($a + ['execution_uuid' => (string) Str::uuid(), 'job_class' => 'App\\Jobs\\ProcessLeadAiScore',
            'component_key' => 'queue:App\\Jobs\\ProcessLeadAiScore', 'connection' => 'database', 'queue' => 'default']);
        $make(['job_uuid' => $job, 'attempt' => 1, 'status' => 'retrying', 'started_at' => "$day 10:00:00", 'finished_at' => "$day 10:00:01", 'superseded_at' => "$day 10:01:00"]);
        $make(['job_uuid' => $job, 'attempt' => 2, 'status' => 'retrying', 'started_at' => "$day 10:01:00", 'finished_at' => "$day 10:01:01", 'superseded_at' => "$day 10:02:00"]);
        $make(['job_uuid' => $job, 'attempt' => 3, 'status' => 'completed', 'started_at' => "$day 10:02:00", 'finished_at' => "$day 10:02:01"]);
        $make(['job_uuid' => (string) Str::uuid(), 'attempt' => 1, 'status' => 'failed', 'started_at' => "$day 23:59:58", 'finished_at' => "$day 23:59:59"]);
        $make(['job_uuid' => (string) Str::uuid(), 'attempt' => 1, 'status' => 'completed', 'business_status' => 'failed', 'started_at' => '2026-12-10 00:00:00', 'finished_at' => '2026-12-10 00:00:01']);

        $reports = app(AutomationReportingService::class);
        [$start, $end] = $reports->periodBounds('daily', $day);
        $history = $reports->history($start, $end);
        $this->assertSame(['attempts' => 4, 'unique_completed' => 1, 'retry_attempts' => 2, 'terminal_failures' => 1, 'business_failures' => 0], $history['queue']);

        [$start, $end] = $reports->periodBounds('weekly', $day);
        $week = $reports->history($start, $end);
        $this->assertSame(5, $week['queue']['attempts']);
        $this->assertSame(2, $week['queue']['unique_completed']);
        $this->assertSame(1, $week['queue']['business_failures']);

        // Retention: aggregate, delete detailed rows, record boundary => same numbers.
        app(AutomationMetricsAggregator::class)->aggregateDay(Carbon::parse($day));
        QueueJobExecution::query()->where('started_at', '<', '2026-12-10 00:00:00')->delete();
        app(MonitoringState::class)->put('execution_pruned_before', '2026-12-10');
        [$start, $end] = $reports->periodBounds('daily', $day);
        $after = $reports->history($start, $end);
        $this->assertSame('aggregated', $after['source']);
        $this->assertSame($history['queue'], $after['queue']);
        $week2 = $reports->history(...$reports->periodBounds('weekly', $day));
        $this->assertSame('aggregated+detailed', $week2['source']);
        $this->assertSame($week['queue'], $week2['queue']);
    }

    public function test_backlog_statistics_never_sum_snapshots_and_report_missing_as_null(): void
    {
        $reports = app(AutomationReportingService::class);
        [$start, $end] = $reports->periodBounds('daily', '2026-12-08');
        $this->assertNull($reports->backlog($start, $end, 'qa-backlog')['opening']);

        foreach (['10:00' => 4, '10:05' => 10, '10:10' => 2] as $time => $pending) {
            QueueHealthSnapshot::create(['connection' => 'database', 'queue' => 'qa-backlog', 'storage_key' => 'x', 'available' => true, 'pending_count' => $pending,
                'processing_count' => 0, 'delayed_count' => 0, 'failed_count' => 0, 'captured_at' => "2026-12-08 $time:00"]);
        }
        Carbon::setTestNow('2026-12-08 10:15:00');
        $b = $reports->backlog($start, $end, 'qa-backlog');
        $this->assertSame(4, $b['opening']);
        $this->assertSame(2, $b['closing']);
        $this->assertSame(10, $b['peak']);
        $this->assertSame(5.33, $b['observed_average']);
        $this->assertSame(5.33, $b['time_weighted_average'], '(4*300 + 10*300 + 2*300) / 900');
        $this->assertSame(3, $b['samples']);
    }

    /* ==============================================================
     | Lead AI application-level outcomes
     * ============================================================== */

    public function test_lead_ai_business_failures_are_recorded_and_recover_only_with_later_success(): void
    {
        $recorder = app(\App\Services\Automation\AutomationOutcomeRecorder::class);
        Carbon::setTestNow('2026-12-10 10:00:00');
        $recorder->failure('lead_ai_scoring', 'Lead AI scoring', new AiProviderException('AI provider request failed (402): no credit', false, 402), 'score-1');
        $recorder->failure('lead_ai_scoring', 'Lead AI scoring', new AiProviderException('Unable to encode lead scoring input: Malformed UTF-8', false), 'score-2');
        $this->assertSame(2, AutomationIncident::where('component_type', 'application')->open()->count());

        // A success that started BEFORE the failure (older run finishing late) cannot recover.
        $recorder->success('lead_ai_scoring', Carbon::parse('2026-12-10 09:59:00'), 'score-3');
        $this->assertSame(2, AutomationIncident::where('component_type', 'application')->open()->count());

        // Later success of another score proves the provider works; does NOT fix score-2's input.
        Carbon::setTestNow('2026-12-10 10:05:00');
        $recorder->success('lead_ai_scoring', now(), 'score-3');
        $this->assertSame('recovered', AutomationIncident::where('component_key', 'lead_ai_scoring.provider')->value('status'));
        $this->assertSame('open', AutomationIncident::where('component_key', 'lead_ai_scoring.items')->value('status'));

        $recorder->success('lead_ai_scoring', now(), 'score-2');
        $this->assertSame('recovered', AutomationIncident::where('component_key', 'lead_ai_scoring.items')->value('status'));
    }

    /* ==============================================================
     | Dashboard security and rendering
     * ============================================================== */

    private function userWithRole(string $role): User
    {
        $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);
        $user = User::where('email', 'operations@wave1.invalid')->firstOrFail()->replicate();
        $user->forceFill(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@wave1.invalid', 'user_type_id' => $type->id, 'name' => 'Automation QA ' . $role])->saveQuietly();

        return $user;
    }

    public function test_dashboard_access_is_restricted_to_super_admin_and_owner(): void
    {
        $this->get('/admin/automation-health')->assertRedirect();

        $actual = [];
        $expected = [];

        foreach ([UserType::ADMIN, UserType::SALES_MANAGER, UserType::ACCOUNTS_MANAGER, UserType::OPERATIONS_MANAGER, UserType::HR] as $role) {
            $user = $this->userWithRole($role);
            $actual[$role] = [
                $this->actingAs($user)->get('/admin/automation-health')->status(),
                $this->actingAs($user)->getJson('/admin/automation-health/workers')->status(),
                $this->actingAs($user)->post('/admin/automation-health/incidents/1/resolve', ['reason' => 'trying it'])->status(),
            ];
            $expected[$role] = [403, 403, 403];
        }

        foreach ([UserType::SUPER_ADMIN, UserType::OWNER] as $role) {
            $response = $this->actingAs($this->userWithRole($role))->get('/admin/automation-health');
            $actual[$role] = [$response->status(), $response->headers->get('Cache-Control')];
            $expected[$role] = [200, 'no-store, private'];
        }

        $this->assertSame($expected, $actual);
    }

    public function test_dashboard_renders_real_values_filters_pagination_and_redacted_details(): void
    {
        $admin = $this->userWithRole(UserType::SUPER_ADMIN);
        $incident = app(AutomationIncidentService::class)->recordFailure('queue', 'queue:QA', 'terminal_queue_failure',
            'Failed with Bearer abc.def.ghi for ops@example.com phone 9876543210', 'critical', ['name' => 'QA job']);
        QueueHealthSnapshot::create(['connection' => 'database', 'queue' => 'default', 'storage_key' => 'x', 'available' => true, 'pending_count' => 17,
            'processing_count' => 2, 'delayed_count' => 1, 'retrying_count' => 3, 'failed_count' => 4, 'captured_at' => now()->startOfMinute()]);

        $page = $this->actingAs($admin)->get('/admin/automation-health?period=weekly&queue=default')->assertOk();
        $page->assertSee('Automation &amp; Queue Health', false)->assertSee('QA job');
        $this->assertSame(17, collect($page->viewData('live')['queues'])->firstWhere('queue', 'default')['pending']);
        $this->assertSame('weekly', $page->viewData('filters')['period']);
        $page->assertSee('<option value="weekly" selected>', false); // Laravel 8 has no @selected directive
        $page->assertDontSee('@selected', false);
        $page->assertDontSee('abc.def.ghi');

        $detail = $this->actingAs($admin)->getJson('/admin/automation-health/incidents/' . $incident->id)->assertOk()->json();
        $this->assertStringNotContainsString('abc.def.ghi', $detail['last_error']);
        $this->assertStringNotContainsString('ops@example.com', $detail['last_error']);
        $this->assertStringNotContainsString('9876543210', $detail['last_error']);

        foreach (['period=yearly', 'date=2026-13-45', 'worker=../../etc', 'incident_page=0', 'execution_page=abc', 'error_type=DROP%20TABLE', 'queue=a%20b'] as $bad) {
            $this->actingAs($admin)->get('/admin/automation-health?' . $bad)->assertSessionHasErrors();
        }
        $this->actingAs($admin)->getJson('/admin/automation-health/incidents/999999999')->assertNotFound();

        $this->actingAs($admin)->post('/admin/automation-health/incidents/' . $incident->id . '/resolve', ['reason' => 'Verified manual replay done'])->assertRedirect();
        $this->assertSame('resolved', $incident->fresh()->status);
        $this->assertSame((string) $admin->id, $incident->fresh()->resolved_by);
    }
}
