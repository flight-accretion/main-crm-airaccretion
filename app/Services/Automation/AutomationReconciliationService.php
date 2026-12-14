<?php

namespace App\Services\Automation;

use App\Models\AutomationIncident;
use App\Models\AutomationScheduledTask;
use App\Models\AutomationWorkerHeartbeat;
use App\Models\QueueHealthSnapshot;
use App\Models\QueueJobExecution;
use App\Models\ScheduledTaskRun;
use Carbon\Carbon;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Evidence-based reconciliation. It only changes MONITORING records and
 * incidents; it never kills processes, deletes jobs or replays work.
 *
 * Each detector is isolated: one failing detector does not stop the others.
 */
class AutomationReconciliationService
{
    public function __construct(
        private MonitoringGuard $guard,
        private AutomationIncidentService $incidents,
        private SchedulerMonitoringService $scheduler,
        private QueueHealthSnapshotService $snapshots,
        private MonitoringState $state
    ) {
    }

    public function reconcile(?Schedule $schedule = null): array
    {
        $schedule = $schedule ?? app(Schedule::class);
        $result = [];

        foreach ([
            'registered_tasks' => fn () => $this->syncScheduleRegistry($schedule),
            'missed_executions' => fn () => $this->detectMissedExecutions($schedule),
            'stale_scheduled_tasks' => fn () => $this->detectStaleScheduledTasks($schedule),
            'stale_workers' => fn () => $this->detectStaleWorkers(),
            'unavailable_required_queues' => fn () => $this->checkRequiredWorkers(),
            'abandoned_queue_executions' => fn () => $this->detectStaleQueueExecutions(),
            'settled_retry_attempts' => fn () => $this->reconcileRetryingAttempts(),
            'monitoring_problems' => fn () => $this->checkMonitoringHealth(),
        ] as $name => $detector) {
            try {
                $result[$name] = (int) $detector();
            } catch (Throwable $e) {
                $this->guard->report('reconcile.' . $name, $e);
                $result[$name] = null;
            }
        }

        $this->state->put('last_reconciliation', ['at' => now()->toIso8601String(), 'result' => $result]);

        return $result;
    }

    /* ------------------------------------------------------------------
     | Schedule registry
     * ------------------------------------------------------------------ */

    public function syncScheduleRegistry(Schedule $schedule): int
    {
        if (!$this->guard->tableAvailable('automation_scheduled_tasks')) {
            return 0;
        }

        $now = now();
        $count = 0;

        foreach ($schedule->events() as $event) {
            $definition = $this->scheduler->definition($event);
            $next = null;

            try {
                $next = Carbon::instance($event->nextRunDate())->setTimezone(config('app.timezone'));
            } catch (Throwable $e) {
                $next = null;
            }

            $row = [
                'task_key' => $this->scheduler->taskKey($event),
                'command' => Str::limit($this->scheduler->commandName($event), 191, ''),
                'summary' => $this->scheduler->summary($event),
                'expression' => $event->expression,
                'timezone' => $definition['timezone'],
                'run_in_background' => (bool) $event->runInBackground,
                'without_overlapping' => (bool) $event->withoutOverlapping,
                'mutex_expires_minutes' => $definition['mutex_expires_minutes'],
                'has_filters' => $this->hasFilters($event),
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'next_due_at' => $next,
                'metadata' => json_encode(['environments' => $event->environments]),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            DB::table('automation_scheduled_tasks')->upsert(
                [$row],
                ['task_key'],
                ['command', 'summary', 'expression', 'timezone', 'run_in_background', 'without_overlapping',
                    'mutex_expires_minutes', 'has_filters', 'last_seen_at', 'next_due_at', 'metadata', 'updated_at']
            );

            $count++;
        }

        return $count;
    }

    /* ------------------------------------------------------------------
     | Missed cron detection
     * ------------------------------------------------------------------ */

    /**
     * A due occurrence is missed when, after the grace period, there is no
     * evidence of any kind for it (started, skipped by filter or overlap,
     * finished). Disabled schedules are not registered and are never
     * evaluated. Occurrences before the task was first registered with
     * monitoring, or before the lookback window, are never fabricated.
     */
    public function detectMissedExecutions(Schedule $schedule): int
    {
        if (!$this->guard->tableAvailable('automation_scheduled_tasks')) {
            return 0;
        }

        $now = now();
        $grace = (int) config('automation_monitoring.scheduler_missed_grace_minutes', 10);
        $lookback = (int) config('automation_monitoring.scheduler_missed_lookback_hours', 24);
        $until = $now->copy()->subMinutes($grace)->startOfMinute();
        $events = collect($schedule->events())->keyBy(fn (Event $e) => $this->scheduler->taskKey($e));
        $missed = 0;

        foreach (AutomationScheduledTask::query()->whereIn('task_key', $events->keys())->get() as $task) {
            /** @var Event $event */
            $event = $events[$task->task_key];

            if (!$event->runsInEnvironment(app()->environment())) {
                continue;
            }

            $from = collect([
                $task->first_seen_at->copy()->addMinute()->startOfMinute(),
                $task->checked_until ? $task->checked_until->copy()->addMinute() : null,
                $now->copy()->subHours($lookback)->startOfMinute(),
            ])->filter()->max();

            if ($from->gt($until)) {
                continue;
            }

            $occurrences = $this->occurrences($event->expression, $task->timezone, $from, $until);
            $evidence = ScheduledTaskRun::query()
                ->where('task_key', $task->task_key)
                ->whereBetween('scheduled_at', [$from, $until->copy()->endOfMinute()])
                ->pluck('scheduled_at')
                ->map(fn ($v) => Carbon::parse($v)->startOfMinute()->format('Y-m-d H:i'))
                ->flip();

            $taskMissed = 0;

            foreach ($occurrences as $occurrence) {
                if (isset($evidence[$occurrence->format('Y-m-d H:i')])) {
                    continue;
                }

                $inserted = DB::table('scheduled_task_runs')->insertOrIgnore([
                    'run_uuid' => (string) Str::uuid(),
                    'task_key' => $task->task_key,
                    'command' => $task->command,
                    'task_summary' => $task->summary,
                    'scheduled_at' => $occurrence,
                    'status' => ScheduledTaskRun::STATUS_MISSED,
                    'error_type' => 'missed_execution',
                    'error_message' => 'No execution, skip or overlap record exists for this due time.',
                    'metadata' => json_encode(['expression' => $task->expression, 'timezone' => $task->timezone, 'detected_at' => $now->toIso8601String()]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $taskMissed += $inserted;
            }

            DB::table('automation_scheduled_tasks')->where('id', $task->id)->update(['checked_until' => $until, 'updated_at' => $now]);

            if ($taskMissed > 0) {
                $missed += $taskMissed;
                $this->incidents->recordFailure(
                    AutomationIncident::TYPE_SCHEDULER,
                    $task->task_key,
                    'missed_execution',
                    $taskMissed . ' due execution(s) had no scheduler record (latest due ' . $occurrences->last()->format('Y-m-d H:i') . ').',
                    AutomationIncident::SEVERITY_WARNING,
                    ['name' => $task->summary, 'occurred_at' => $now]
                );
            }
        }

        return $missed;
    }

    /** Due minutes (in app timezone) of a cron expression evaluated in its own timezone. */
    public function occurrences(string $expression, string $timezone, Carbon $from, Carbon $until, int $limit = 2000)
    {
        $cron = new CronExpression($expression);
        $appTz = config('app.timezone');
        $cursor = $from->copy()->setTimezone($timezone)->subMinute();
        $result = collect();

        for ($i = 0; $i < $limit; $i++) {
            $next = Carbon::instance($cron->getNextRunDate($cursor, 0, false, $timezone))->setTimezone($appTz);

            if ($next->gt($until)) {
                break;
            }

            if ($next->gte($from)) {
                $result->push($next->copy()->startOfMinute());
            }

            $cursor = $next->copy()->setTimezone($timezone);
        }

        return $result;
    }

    /* ------------------------------------------------------------------
     | Scheduled runs without completion
     * ------------------------------------------------------------------ */

    public function detectStaleScheduledTasks(Schedule $schedule): int
    {
        $events = collect($schedule->events())->keyBy(fn (Event $e) => $this->scheduler->taskKey($e));
        $staleMinutes = (int) config('automation_monitoring.scheduler_execution_stale_minutes', 180);
        $count = 0;

        ScheduledTaskRun::query()
            ->running()
            ->where('started_at', '<', now()->subMinutes(15))
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->each(function (ScheduledTaskRun $run) use ($events, $staleMinutes, &$count) {
                $event = $events[$run->task_key] ?? null;
                $ageMinutes = $run->started_at->diffInMinutes(now());
                $background = (bool) (($run->metadata ?? [])['background'] ?? false);
                $mutexHeld = null;

                if ($event && $event->withoutOverlapping) {
                    try {
                        $mutexHeld = $event->mutex->exists($event);
                    } catch (Throwable $e) {
                        $mutexHeld = null;
                    }
                }

                $processGone = !$background && $this->processGone($run->hostname, $run->process_id);

                if ($mutexHeld === false || $processGone) {
                    // Execution ended (mutex released / scheduler process
                    // gone) without a completion record.
                    $this->closeRun($run, ScheduledTaskRun::STATUS_UNKNOWN,
                        $background ? 'background_completion_missing' : 'completion_missing',
                        $background
                            ? 'Background command ended without a completion callback; outcome unknown.'
                            : 'Scheduler process ended without recording completion; outcome unknown.');
                    $count++;

                    return;
                }

                $threshold = max(15, min($staleMinutes, $event && $event->withoutOverlapping ? (int) $event->expiresAt : $staleMinutes));

                if ($ageMinutes >= $threshold && $run->status === ScheduledTaskRun::STATUS_RUNNING) {
                    $run->forceFill([
                        'status' => ScheduledTaskRun::STATUS_POTENTIALLY_STUCK,
                        'error_type' => 'potentially_stuck',
                        'error_message' => 'Still running after ' . $ageMinutes . ' minutes' . ($mutexHeld ? ' (overlap mutex still held).' : '.'),
                    ])->save();

                    $this->incidents->recordFailure(
                        AutomationIncident::TYPE_SCHEDULER,
                        $run->task_key,
                        'potentially_stuck',
                        'Execution started ' . $run->started_at->format('Y-m-d H:i') . ' has not finished after ' . $ageMinutes . ' minutes.',
                        AutomationIncident::SEVERITY_WARNING,
                        ['name' => $run->task_summary ?: $run->command, 'reference' => $run->run_uuid]
                    );
                    $count++;
                }
            });

        return $count;
    }

    private function closeRun(ScheduledTaskRun $run, string $status, string $errorType, string $message): void
    {
        $run->forceFill([
            'status' => $status,
            'finished_at' => null,
            'error_type' => $errorType,
            'error_message' => $message,
            'metadata' => array_merge($run->metadata ?? [], ['reconciled_at' => now()->toIso8601String()]),
        ])->save();

        $this->incidents->recordFailure(
            AutomationIncident::TYPE_SCHEDULER,
            $run->task_key,
            $errorType,
            $message,
            AutomationIncident::SEVERITY_WARNING,
            ['name' => $run->task_summary ?: $run->command, 'reference' => $run->run_uuid]
        );
    }

    /* ------------------------------------------------------------------
     | Workers
     * ------------------------------------------------------------------ */

    public function detectStaleWorkers(): int
    {
        $count = 0;
        $now = now();

        AutomationWorkerHeartbeat::query()
            ->whereIn('status', AutomationWorkerHeartbeat::LIVE_STATUSES)
            ->get()
            ->each(function (AutomationWorkerHeartbeat $worker) use ($now, &$count) {
                $reason = $this->workerStaleReason($worker, $now);

                if ($reason === null) {
                    return;
                }

                $worker->forceFill([
                    'status' => AutomationWorkerHeartbeat::STATUS_UNRESPONSIVE,
                    'stale_detected_at' => $now,
                    'metadata' => array_merge($worker->metadata ?? [], ['stale_reason' => $reason]),
                ])->save();

                $count++;
            });

        return $count;
    }

    /** Null when the worker is healthy. A busy worker is judged by its job timeout. */
    public function workerStaleReason(AutomationWorkerHeartbeat $worker, Carbon $now): ?string
    {
        if ($this->processGone($worker->hostname, $worker->process_id)) {
            return 'process_not_running';
        }

        if ($worker->status === AutomationWorkerHeartbeat::STATUS_PROCESSING && $worker->current_job_started_at) {
            $timeout = (int) (($worker->metadata ?? [])['current_job_timeout'] ?? $worker->timeout_seconds
                ?? config('automation_monitoring.default_job_timeout_seconds', 60));
            $deadline = $worker->current_job_started_at->copy()
                ->addSeconds(max(1, $timeout) + (int) config('automation_monitoring.worker_job_grace_seconds', 120));

            return $now->gt($deadline) ? 'job_exceeded_timeout_without_heartbeat' : null;
        }

        $staleAfter = max(60, (int) config('automation_monitoring.worker_stale_after_seconds', 180));

        return $worker->last_seen_at && $worker->last_seen_at->lt($now->copy()->subSeconds($staleAfter))
            ? 'heartbeat_missing'
            : null;
    }

    public function liveWorkers()
    {
        $now = now();

        return AutomationWorkerHeartbeat::query()
            ->whereIn('status', AutomationWorkerHeartbeat::LIVE_STATUSES)
            ->get()
            ->filter(fn (AutomationWorkerHeartbeat $w) => $this->workerStaleReason($w, $now) === null)
            ->values();
    }

    /**
     * Queue availability is a separate scope from individual workers: a new
     * worker restores availability without implying the old one recovered.
     */
    public function checkRequiredWorkers(): int
    {
        $live = $this->liveWorkers();
        $unavailable = 0;

        foreach ((array) config('automation_monitoring.required_worker_queues', []) as $connection => $queues) {
            $storage = $this->snapshots->storageKey((string) $connection) ?? 'connection:' . $connection;

            foreach ((array) $queues as $queue) {
                $key = 'queue_workers:' . $storage . '|' . $queue;
                $covering = $live->filter(fn (AutomationWorkerHeartbeat $w) => (($this->snapshots->storageKey($w->connection) ?? 'connection:' . $w->connection) === $storage)
                    && in_array($queue, $w->queueNames(), true));

                if ($covering->isEmpty() && $this->restartingWithinGrace($storage, (string) $queue)) {
                    // A planned worker exit (--max-jobs, --max-time, queue:restart,
                    // memory limit) is waiting for its replacement. Neither an
                    // incident nor recovery evidence.
                    continue;
                }

                if ($covering->isEmpty()) {
                    $unavailable++;
                    $this->incidents->recordFailure(
                        AutomationIncident::TYPE_WORKER,
                        $key,
                        'worker_unavailable',
                        'No live worker is consuming queue "' . $queue . '".',
                        AutomationIncident::SEVERITY_CRITICAL,
                        ['name' => 'Workers for queue ' . $queue]
                    );

                    continue;
                }

                $latest = $covering->max(fn ($w) => $w->last_seen_at);
                $this->incidents->recoverComponent(
                    AutomationIncident::TYPE_WORKER,
                    $key,
                    Carbon::parse($latest),
                    'worker_available',
                    'A live worker heartbeat covers this queue (' . $covering->count() . ' worker(s)).',
                    null,
                    ['workers' => $covering->pluck('worker_key')->take(5)->all()]
                );
            }
        }

        return $unavailable;
    }

    /** Laravel 8 WorkerStopping statuses of planned exits: 0 (max jobs/time, restart signal) and 12 (memory limit). */
    private const PLANNED_EXIT_STATUSES = [0, 12];

    private function restartingWithinGrace(string $storage, string $queue): bool
    {
        $grace = (int) config('automation_monitoring.worker_restart_grace_seconds', 120);

        if ($grace <= 0) {
            return false;
        }

        return AutomationWorkerHeartbeat::query()
            ->where('status', AutomationWorkerHeartbeat::STATUS_STOPPED)
            ->where('stopped_at', '>=', now()->subSeconds($grace))
            ->get()
            ->contains(fn (AutomationWorkerHeartbeat $w) => in_array((int) (($w->metadata ?? [])['exit_status'] ?? -1), self::PLANNED_EXIT_STATUSES, true)
                && (($this->snapshots->storageKey($w->connection) ?? 'connection:' . $w->connection) === $storage)
                && in_array($queue, $w->queueNames(), true));
    }

    /* ------------------------------------------------------------------
     | Queue attempts
     * ------------------------------------------------------------------ */

    /** Attempts still "processing" well past their timeout. */
    public function detectStaleQueueExecutions(): int
    {
        $count = 0;
        $now = now();
        $grace = (int) config('automation_monitoring.worker_job_grace_seconds', 120);
        $default = (int) config('automation_monitoring.default_job_timeout_seconds', 60);

        QueueJobExecution::query()
            ->where('status', QueueJobExecution::STATUS_PROCESSING)
            ->where('started_at', '<', $now->copy()->subSeconds($grace + 60))
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->each(function (QueueJobExecution $execution) use ($now, $grace, $default, &$count) {
                $deadline = $execution->started_at->copy()->addSeconds(($execution->timeout_seconds ?: $default) + $grace);

                if ($now->lte($deadline)) {
                    return;
                }

                $worker = $execution->worker_key
                    ? AutomationWorkerHeartbeat::query()->where('worker_key', $execution->worker_key)->first()
                    : null;

                // A live worker still reporting this job (e.g. Windows, where
                // timeouts are not enforced) is a long-running job, not dead.
                if (
                    $worker
                    && $worker->status === AutomationWorkerHeartbeat::STATUS_PROCESSING
                    && $worker->current_job_uuid
                    && $worker->current_job_uuid === $execution->job_uuid
                    && !$this->processGone($worker->hostname, $worker->process_id)
                    && !function_exists('pcntl_alarm')
                ) {
                    $execution->forceFill(['metadata' => array_merge($execution->metadata ?? [], ['long_running_seen_at' => $now->toIso8601String()])])->save();

                    return;
                }

                $execution->forceFill([
                    'status' => QueueJobExecution::STATUS_ABANDONED,
                    'error_type' => 'worker_terminated',
                    'error_message' => 'No completion event after the job timeout; the worker stopped or was killed. Laravel re-runs the job after retry_after if attempts remain.',
                    'metadata' => array_merge($execution->metadata ?? [], ['reconciled_at' => $now->toIso8601String()]),
                ])->save();

                $this->incidents->recordFailure(
                    AutomationIncident::TYPE_QUEUE,
                    $execution->component_key ?: 'queue:' . $execution->job_class,
                    'worker_terminated',
                    'Attempt ' . $execution->attempt . ' ended without a completion event.',
                    AutomationIncident::SEVERITY_WARNING,
                    ['name' => 'Queue job ' . class_basename($execution->job_class) . ' (' . $execution->queue . ')', 'reference' => $execution->job_uuid ?? $execution->execution_uuid]
                );

                $count++;
            });

        return $count;
    }

    /**
     * Retrying/released attempts whose job is no longer queued and that have
     * no later attempt (deleted from the jobs table, flushed, or lost) are
     * marked superseded so they stop counting as live retries.
     */
    public function reconcileRetryingAttempts(): int
    {
        $settled = 0;
        $rows = QueueJobExecution::query()
            ->retrying()
            ->whereNotNull('job_uuid')
            ->where('finished_at', '<', now()->subMinutes(2))
            ->orderBy('id')
            ->limit(500)
            ->get();

        foreach ($rows->groupBy('connection') as $connection => $group) {
            $config = config('queue.connections.' . $connection);

            if (!is_array($config) || ($config['driver'] ?? null) !== 'database') {
                continue;
            }

            $db = DB::connection($config['connection'] ?? null);
            $table = $config['table'] ?? 'jobs';
            $uuids = $group->pluck('job_uuid')->unique()->values()->all();
            $driver = $db->getDriverName();
            $expression = $driver === 'pgsql'
                ? "(payload::json->>'uuid')"
                : ($driver === 'sqlite' ? "json_extract(payload, '$.uuid')" : "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.uuid'))");

            $queued = $db->table($table)->whereIn(DB::raw($expression), $uuids)->pluck(DB::raw($expression . ' AS uuid'))->flip();

            foreach ($group as $row) {
                if (isset($queued[$row->job_uuid])) {
                    continue;
                }

                $row->forceFill([
                    'superseded_at' => now(),
                    'metadata' => array_merge($row->metadata ?? [], ['settled' => 'job_no_longer_queued']),
                ])->save();
                $settled++;
            }
        }

        return $settled;
    }

    /* ------------------------------------------------------------------
     | Monitoring infrastructure
     * ------------------------------------------------------------------ */

    public function checkMonitoringHealth(): int
    {
        $problems = 0;
        $staleMinutes = (int) config('automation_monitoring.snapshot_stale_after_minutes', 15);
        $latest = QueueHealthSnapshot::query()->where('available', true)->max('captured_at');

        if (!$latest || Carbon::parse($latest)->lt(now()->subMinutes($staleMinutes))) {
            $problems++;
            $this->incidents->recordFailure(
                AutomationIncident::TYPE_MONITORING,
                'queue_snapshots',
                'snapshot_stale',
                $latest ? 'Latest queue snapshot is from ' . Carbon::parse($latest)->format('Y-m-d H:i') . '.' : 'No queue snapshot has been captured.',
                AutomationIncident::SEVERITY_WARNING,
                ['name' => 'Queue snapshot capture']
            );
        } else {
            $this->incidents->recoverComponent(
                AutomationIncident::TYPE_MONITORING,
                'queue_snapshots',
                Carbon::parse($latest),
                'fresh_snapshot',
                'A fresh queue snapshot was captured.'
            );
        }

        foreach (['scheduled_task_runs', 'queue_job_executions', 'automation_worker_heartbeats', 'automation_circuit_breakers'] as $table) {
            if (!$this->guard->tableAvailable($table)) {
                $problems++;
            }
        }

        return $problems;
    }

    /** True only with positive evidence (same host, POSIX available, PID absent). */
    public function processGone(?string $hostname, ?int $pid): bool
    {
        if (!$pid || !$hostname || $hostname !== gethostname() || !function_exists('posix_kill')) {
            return false;
        }

        if (@posix_kill($pid, 0)) {
            return false;
        }

        // EPERM means the process exists but belongs to another user.
        return function_exists('posix_get_last_error') && posix_get_last_error() === 3; // ESRCH
    }

    private function hasFilters(Event $event): bool
    {
        try {
            $filters = (new \ReflectionProperty($event, 'filters'));
            $filters->setAccessible(true);
            $rejects = (new \ReflectionProperty($event, 'rejects'));
            $rejects->setAccessible(true);

            return !empty($filters->getValue($event)) || !empty($rejects->getValue($event));
        } catch (Throwable $e) {
            return false;
        }
    }
}
