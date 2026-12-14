<?php

namespace Tests\Feature;

use App\Exceptions\AiProviderCircuitOpenException;
use App\Exceptions\AiProviderException;
use App\Listeners\RecordScheduledTaskExecution;
use App\Models\AiModelProfile;
use App\Models\AutomationCircuitBreaker;
use App\Models\AutomationIncident;
use App\Models\AutomationWorkerHeartbeat;
use App\Models\QueueHealthSnapshot;
use App\Models\QueueJobExecution;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Models\UserType;
use App\Services\Ai\AiProviderManager;
use App\Services\Automation\AutomationFailureClassifier;
use App\Services\Automation\AutomationIncidentService;
use App\Services\Automation\AutomationMetricsAggregator;
use App\Services\Automation\AutomationOutcomeRecorder;
use App\Services\Automation\AutomationReportingService;
use App\Services\Automation\MonitoringGuard;
use App\Services\Automation\MonitoringState;
use App\Services\Automation\ProviderCircuitBreaker;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\IsolatedWave2PostgresTestCase;
use Throwable;

/**
 * Business-behaviour protection for Automation Monitoring, against the
 * isolated PostgreSQL QA database (every test is rolled back).
 *
 * Proves: the circuit breaker is off by default and cannot be switched on
 * by anything but an explicit true value; with it off every provider call
 * is sent and fails exactly as before (same exception, message and retry
 * flag) while failures are still observed; the probe action respects the
 * disabled breaker; manual resolution is never shown as recovery; the Lead
 * AI schedule entry is unchanged; retention never deletes unless approved;
 * aggregated history equals detailed history.
 */
class AutomationBehaviourProtectionPostgresTest extends IsolatedWave2PostgresTestCase
{
    private const ENV_KEY = 'AUTOMATION_CIRCUIT_BREAKER_ENABLED';

    protected function setUp(): void
    {
        parent::setUp();
        config(['automation_monitoring.enabled' => true]);
        app(MonitoringGuard::class)->forgetTableCache();
    }

    /* ==============================================================
     | Circuit breaker default and activation
     * ============================================================== */

    public function test_circuit_breaker_config_is_off_unless_env_is_an_explicit_true_value(): void
    {
        $this->assertFalse(getenv(self::ENV_KEY), 'QA environment does not set the flag');
        $this->assertFalse(config('automation_monitoring.circuit_breaker.enabled'));
        $this->assertFalse(app(ProviderCircuitBreaker::class)->enabled());

        $cases = [
            [null, false], ['', false], ['false', false], ['FALSE', false], ['0', false], ['off', false], ['no', false],
            ['null', false], ['(false)', false], ['disabled', false], ['enabled', false], ['2', false], ['yes please', false],
            ['true', true], ['TRUE', true], ['(true)', true], ['1', true], ['on', true], ['yes', true],
        ];
        $actual = [];
        $expected = [];

        foreach ($cases as [$raw, $enabled]) {
            $evaluated = $this->evaluateConfigWithEnv($raw);
            $label = $raw === null ? '<unset>' : $raw;
            $actual[$label] = [$evaluated, gettype($evaluated), var_export($evaluated, true)];
            // config:cache stores var_export() of the evaluated value, so a strict bool is cached.
            $expected[$label] = [$enabled, 'boolean', $enabled ? 'true' : 'false'];
        }

        $this->assertSame($expected, $actual);
    }

    public function test_runtime_enable_check_requires_strict_boolean_true(): void
    {
        $breaker = app(ProviderCircuitBreaker::class);

        foreach (['true', 1, '1', 'yes', 'on', null, false, 0, []] as $value) {
            config(['automation_monitoring.circuit_breaker.enabled' => $value]);
            $this->assertFalse($breaker->enabled(), 'value ' . var_export($value, true) . ' must not enable enforcement');
        }

        config(['automation_monitoring.circuit_breaker.enabled' => true]);
        $this->assertTrue($breaker->enabled());

        // Monitoring switched off also switches enforcement off.
        config(['automation_monitoring.enabled' => false]);
        $this->assertFalse($breaker->enabled());
    }

    /* ==============================================================
     | Disabled breaker: original provider-call behaviour
     * ============================================================== */

    public function test_disabled_breaker_sends_every_call_and_still_observes_failure_and_recovery(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $profile = $this->profile('gemini', 'QA billing');
        $circuitsBefore = AutomationCircuitBreaker::query()->count();

        Http::swap(new Factory());
        Http::fake(['*' => Http::sequence()
            ->push(['error' => ['message' => 'Billing account not active']], 402)
            ->push(['error' => ['message' => 'Billing account not active']], 402)
            ->push(['error' => ['message' => 'Billing account not active']], 402)
            ->push(['error' => ['message' => 'Billing account not active']], 402)
            ->push(['error' => ['message' => 'Billing account not active']], 402)
            ->push(['candidates' => [['content' => ['parts' => [['text' => 'provider ok']]]]]], 200)]);

        foreach (range(1, 5) as $attempt) {
            $caught = $this->callProvider($profile);
            $this->assertNotInstanceOf(AiProviderCircuitOpenException::class, $caught, 'never blocked while disabled');
            $this->assertOriginalProviderFailure($caught, 402);
        }

        $this->assertCount(5, Http::recorded(), 'every call reached the provider');
        $this->assertSame($circuitsBefore, AutomationCircuitBreaker::query()->count(), 'no circuit state while disabled');
        $this->assertSame(0, AutomationIncident::query()->where('component_key', 'like', 'circuit:%')
            ->where('component_name', 'like', '%QA billing%')->count());

        $incident = $this->providerIncident('QA billing');
        $this->assertSame([AutomationIncident::STATUS_OPEN, 5, AutomationFailureClassifier::BILLING, AutomationIncident::SEVERITY_CRITICAL],
            [$incident->status, (int) $incident->failure_count, $incident->error_type, $incident->severity]);

        // A later successful call is the recovery evidence.
        Carbon::setTestNow('2026-12-10 10:05:00');
        $this->assertSame('provider ok', app(AiProviderManager::class)->generate($profile, 'instructions', 'input'));
        $this->assertCount(6, Http::recorded());

        $incident->refresh();
        $this->assertSame(AutomationIncident::STATUS_RECOVERED, $incident->status);
        $this->assertSame('provider_call_success', $incident->recovery_type);
        $this->assertNotNull($incident->recovered_at);
        $this->assertNull($incident->resolved_at);
    }

    public function test_provider_http_errors_keep_original_exception_and_retry_flag_with_observational_category(): void
    {
        $expectedCategory = [
            400 => AutomationFailureClassifier::INVALID_INPUT,
            401 => AutomationFailureClassifier::AUTHENTICATION,
            402 => AutomationFailureClassifier::BILLING,
            403 => AutomationFailureClassifier::PERMISSION,
            404 => AutomationFailureClassifier::RESOURCE_NOT_FOUND,
            408 => AutomationFailureClassifier::TIMEOUT,
            422 => AutomationFailureClassifier::INVALID_INPUT,
            429 => AutomationFailureClassifier::RATE_LIMIT,
            500 => AutomationFailureClassifier::PROVIDER_UNAVAILABLE,
            503 => AutomationFailureClassifier::PROVIDER_UNAVAILABLE,
        ];
        $classifier = app(AutomationFailureClassifier::class);
        $actual = [];
        $expected = [];

        foreach (['gemini', 'openai'] as $provider) {
            $profile = $this->profile($provider, 'QA ' . $provider . ' statuses');

            foreach ($expectedCategory as $status => $category) {
                Http::swap(new Factory());
                Http::fake(['*' => Http::response(['error' => ['message' => 'provider said no']], $status)]);

                $caught = $this->callProvider($profile);
                $this->assertOriginalProviderFailure($caught, $status);
                $actual[$provider][$status] = [count(Http::recorded()), $classifier->classify($caught)['error_type']];
                $expected[$provider][$status] = [1, $category];
            }
        }

        $this->assertSame($expected, $actual);
    }

    /* ==============================================================
     | Lead AI encoding and monitoring messages
     * ============================================================== */

    public function test_lead_ai_encoding_failure_is_reported_without_input_and_monitoring_message_is_sanitized(): void
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
        $payload = ['note' => 'Customer Ravi secret 9876543210 ravi@example.com', 'amount' => INF];

        try {
            json_encode($payload, $flags);
            $this->fail('INF must not encode');
        } catch (\JsonException $json) {
            $exception = new AiProviderException('Unable to encode lead scoring input: ' . $json->getMessage(), true, null, $json);
        }

        foreach (['Ravi', '9876543210', 'ravi@example.com', 'secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $exception->getMessage());
        }

        $classification = app(AutomationFailureClassifier::class)->classify($exception);
        $this->assertSame(AutomationFailureClassifier::INVALID_INPUT, $classification['error_type']);
        $this->assertTrue($exception->retryable, 'original retry behaviour preserved');

        app(AutomationOutcomeRecorder::class)->failure('lead_ai_scoring', 'Lead AI scoring', $exception, 'score-encode');
        $incident = AutomationIncident::query()->where('component_key', 'lead_ai_scoring.items')->sole();
        $this->assertSame(AutomationFailureClassifier::INVALID_INPUT, $incident->error_type);

        foreach (['Ravi', '9876543210', 'ravi@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $incident->last_error);
        }
    }

    public function test_outcome_recorder_never_replaces_the_business_exception(): void
    {
        $this->app->instance(AutomationFailureClassifier::class, new class extends AutomationFailureClassifier {
            public function classify(Throwable $exception, ?int $httpStatus = null): array
            {
                throw new \LogicException('classifier broke');
            }
        });
        $this->app->forgetInstance(AutomationOutcomeRecorder::class);

        $result = app(AutomationOutcomeRecorder::class)->failure('lead_ai_scoring', 'Lead AI scoring', new RuntimeException('x'), 'score-1');

        $this->assertSame('unknown', $result['error_type']);
    }

    /* ==============================================================
     | Dashboard: probe action and manual resolution
     * ============================================================== */

    public function test_probe_action_respects_disabled_breaker_and_dashboard_says_enforcement_is_disabled(): void
    {
        $circuit = AutomationCircuitBreaker::query()->create([
            'scope_key' => hash('sha256', 'qa-probe-' . Str::uuid()), 'provider' => 'ai:gemini', 'operation' => 'generation',
            'scope_label' => 'Gemini / QA probe / model', 'state' => AutomationCircuitBreaker::STATE_OPEN,
            'failure_category' => AutomationFailureClassifier::BILLING, 'consecutive_failures' => 2,
            'opened_at' => now()->subHour(), 'open_until' => now()->addHours(5), 'config_fingerprint' => hash('sha256', 'fp'),
        ]);
        $before = $circuit->fresh()->only(['state', 'open_until', 'probe_token', 'probe_started_at', 'metadata', 'updated_at']);

        foreach ([UserType::SUPER_ADMIN, UserType::OWNER] as $role) {
            $user = $this->userWithRole($role);
            $page = $this->actingAs($user)->get('/admin/automation-health')->assertOk();
            $page->assertSee('data-circuit-enforcement="disabled"', false);
            $page->assertSee('Gemini / QA probe / model');
            $page->assertDontSee('Allow one probe');
            $page->assertSee('<span class="side-menu__label">Automation Health</span>', false);

            $this->actingAs($user)->post('/admin/automation-health/circuits/' . $circuit->id . '/probe')
                ->assertRedirect()->assertSessionHas('error');
            $this->assertEquals($before, $circuit->fresh()->only(array_keys($before)), $role . ' probe must not change the circuit');
        }

        // Explicitly enabled: the probe action is offered and works as before.
        config(['automation_monitoring.circuit_breaker.enabled' => true]);
        $admin = $this->userWithRole(UserType::SUPER_ADMIN);
        $this->actingAs($admin)->get('/admin/automation-health')->assertOk()->assertSee('Allow one probe')
            ->assertDontSee('data-circuit-enforcement="disabled"', false);
        $this->actingAs($admin)->post('/admin/automation-health/circuits/' . $circuit->id . '/probe')
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame((string) $admin->id, $circuit->fresh()->metadata['probe_requested']['by']);
    }

    public function test_manual_resolution_is_labelled_and_counted_separately_from_automatic_recovery(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $incidents = app(AutomationIncidentService::class);
        $recovered = $incidents->recordFailure('scheduler', 'qa:auto-recovers', 'non_zero_exit_code', 'exit 1', 'warning', ['name' => 'QA auto task']);
        $manual = $incidents->recordFailure('scheduler', 'qa:manual-fix', 'non_zero_exit_code', 'exit 1', 'warning', ['name' => 'QA manual task']);

        Carbon::setTestNow('2026-12-10 10:05:00');
        $incidents->recoverComponent('scheduler', 'qa:auto-recovers', now(), 'scheduler_success', 'Later run succeeded.');
        $admin = $this->userWithRole(UserType::SUPER_ADMIN);
        $this->assertTrue($incidents->resolveManually($manual->fresh(), (string) $admin->id, 'Fixed by hand after review'));

        $this->assertSame([AutomationIncident::STATUS_RECOVERED, 'scheduler_success'], [$recovered->fresh()->status, $recovered->fresh()->recovery_type]);
        $this->assertSame([AutomationIncident::STATUS_RESOLVED, 'manual_resolution', null], [$manual->fresh()->status, $manual->fresh()->recovery_type, $manual->fresh()->recovered_at]);

        $page = $this->actingAs($admin)->get('/admin/automation-health?period=daily&date=2026-12-10')->assertOk();
        $page->assertSee('<span class="k-tag neutral" data-incident-status="resolved">Resolved manually</span>', false);
        $page->assertSee('<span class="k-tag green" data-incident-status="recovered">Recovered</span>', false);

        $detail = $this->actingAs($admin)->getJson('/admin/automation-health/incidents/' . $manual->id)->assertOk()->json();
        $this->assertSame(['resolved', 'manual_resolution', null], [$detail['status'], $detail['recovery_type'], $detail['recovered_at']]);

        $reports = app(AutomationReportingService::class);
        $history = $reports->history(...$reports->periodBounds('daily', '2026-12-10'));
        $recoveredToday = AutomationIncident::query()->whereBetween('recovered_at', $reports->periodBounds('daily', '2026-12-10'))->count();
        $resolvedToday = AutomationIncident::query()->whereBetween('resolved_at', $reports->periodBounds('daily', '2026-12-10'))->count();
        $this->assertSame([$recoveredToday, $resolvedToday], [$history['incidents_recovered'], $history['incidents_resolved']]);
        $this->assertSame(0, AutomationIncident::query()->whereKey($manual->id)->whereNotNull('recovered_at')->count(), 'manual resolution is not a recovery');
    }

    /* ==============================================================
     | Scheduler: Lead AI entry and failure exit code
     * ============================================================== */

    public function test_lead_ai_schedule_entry_is_unchanged_and_has_only_monitoring_callbacks(): void
    {
        $schedule = new Schedule(config('app.timezone'));
        $define = new \ReflectionMethod(\App\Console\Kernel::class, 'schedule');
        $define->setAccessible(true);
        $define->invoke(app(\Illuminate\Contracts\Console\Kernel::class), $schedule);

        $events = collect($schedule->events())->filter(fn ($e) => str_contains((string) $e->command, 'lead-ai:process-pending'))->values();
        $this->assertCount(1, $events);
        $event = $events->first();

        $this->assertStringEndsWith("'artisan' lead-ai:process-pending --limit=2", str_replace('"', "'", $event->command));
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(30, $event->expiresAt);
        $this->assertFalse($event->runInBackground);
        $this->assertTrue($event->shouldAppendOutput);
        $this->assertSame(storage_path('logs/lead-ai-scoring.log'), $event->output);

        foreach (['beforeCallbacks', 'afterCallbacks'] as $property) {
            $reflection = new \ReflectionProperty($event, $property);
            $reflection->setAccessible(true);
            $callbacks = $reflection->getValue($event);
            $this->assertCount(1, $callbacks, $property . ': only the monitoring hook is attached');
            $this->assertSame(RecordScheduledTaskExecution::class, (new \ReflectionFunction($callbacks[0]))->getClosureScopeClass()->getName());
        }
    }

    public function test_failed_exit_code_releases_the_mutex_and_runs_nothing_else(): void
    {
        $schedule = new Schedule(config('app.timezone'));
        $event = $schedule->exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('exit(1);'))
            ->everyMinute()->withoutOverlapping(30)->description('qa:lead-ai-like-failure');
        RecordScheduledTaskExecution::attachTo($schedule);

        Carbon::setTestNow('2026-12-10 10:00:00');
        $event->run($this->app);
        $this->assertSame(1, $event->exitCode);
        $this->assertFalse($event->mutex->exists($event), 'mutex released after a failing exit code');

        // The next minute (a new schedule:run process) is not blocked, and
        // nothing re-runs the command in between.
        Carbon::setTestNow('2026-12-10 10:01:00');
        $this->assertSame(1, ScheduledTaskRun::query()->where('command', 'qa:lead-ai-like-failure')->count());
        $this->app->forgetInstance(RecordScheduledTaskExecution::class);
        $event->run($this->app);
        $this->assertSame(1, $event->exitCode);
        $this->assertFalse($event->mutex->exists($event));
        $runs = ScheduledTaskRun::query()->where('command', 'qa:lead-ai-like-failure')->get();
        $this->assertSame([ScheduledTaskRun::STATUS_FAILED, ScheduledTaskRun::STATUS_FAILED], $runs->pluck('status')->all());
        $this->assertSame([1, 1], $runs->pluck('exit_code')->map(fn ($v) => (int) $v)->all());
    }

    /* ==============================================================
     | Retention and aggregation
     * ============================================================== */

    public function test_retention_dry_run_and_disabled_cleanup_delete_nothing(): void
    {
        $this->assertFalse(config('automation_monitoring.retention.cleanup_enabled'));
        Carbon::setTestNow('2026-12-10 10:00:00');
        $old = Carbon::parse('2026-01-15 10:00:00');

        $run = ScheduledTaskRun::create(['run_uuid' => (string) Str::uuid(), 'task_key' => 'qa:retention', 'command' => 'qa:retention',
            'scheduled_at' => $old, 'started_at' => $old, 'finished_at' => $old, 'status' => ScheduledTaskRun::STATUS_SUCCESS]);
        $run->forceFill(['created_at' => $old])->saveQuietly();
        $execution = QueueJobExecution::create(['execution_uuid' => (string) Str::uuid(), 'job_uuid' => (string) Str::uuid(), 'job_class' => 'App\\Jobs\\QaRetention',
            'component_key' => 'queue:App\\Jobs\\QaRetention', 'connection' => 'database', 'queue' => 'default', 'attempt' => 1,
            'status' => QueueJobExecution::STATUS_COMPLETED, 'started_at' => $old, 'finished_at' => $old]);
        $execution->forceFill(['created_at' => $old])->saveQuietly();
        QueueHealthSnapshot::create(['connection' => 'database', 'queue' => 'qa-retention', 'storage_key' => 'x', 'available' => true, 'pending_count' => 1,
            'processing_count' => 0, 'delayed_count' => 0, 'retrying_count' => 0, 'failed_count' => 0, 'captured_at' => Carbon::parse('2025-06-01 10:00:00')]);
        AutomationWorkerHeartbeat::create(['worker_key' => str_repeat('e', 64), 'connection' => 'database', 'queue' => 'default', 'hostname' => 'h',
            'process_id' => 7, 'status' => 'stopped', 'started_at' => $old, 'last_seen_at' => $old, 'stopped_at' => $old])
            ->forceFill(['updated_at' => $old])->saveQuietly();

        $tables = ['scheduled_task_runs', 'queue_job_executions', 'queue_health_snapshots', 'automation_incidents',
            'automation_worker_heartbeats', 'automation_daily_aggregates', 'automation_monitoring_state'];
        $counts = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
        $before = $counts();
        $boundary = app(MonitoringState::class)->get('execution_pruned_before');

        $this->assertSame(0, Artisan::call('crm:prune-automation-monitoring', ['--dry-run' => true]));
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/\[dry-run\] scheduled_task_runs: [1-9]\d* rows eligible/', $output);
        $this->assertMatchesRegularExpression('/\[dry-run\] queue_job_executions: [1-9]\d* rows eligible/', $output);
        $this->assertSame($before, $counts(), 'dry-run deletes and aggregates nothing');

        $this->assertSame(0, Artisan::call('crm:prune-automation-monitoring'));
        $this->assertStringContainsString('Retention cleanup is disabled', Artisan::output());
        $this->assertSame($before, $counts(), 'disabled cleanup deletes nothing');
        $this->assertSame($boundary, app(MonitoringState::class)->get('execution_pruned_before'));
    }

    public function test_aggregated_history_equals_detailed_history_for_every_day_in_the_qa_database(): void
    {
        // Known scheduler mix on a fixed day, on top of whatever the QA database already holds.
        $day = '2026-11-20';
        foreach ([ScheduledTaskRun::STATUS_SUCCESS, ScheduledTaskRun::STATUS_SUCCESS, ScheduledTaskRun::STATUS_FAILED,
            ScheduledTaskRun::STATUS_UNKNOWN, ScheduledTaskRun::STATUS_MISSED, ScheduledTaskRun::STATUS_SKIPPED] as $i => $status) {
            ScheduledTaskRun::create(['run_uuid' => (string) Str::uuid(), 'task_key' => 'qa:aggregate', 'command' => 'qa:aggregate',
                'scheduled_at' => "$day 0$i:00:00", 'status' => $status]);
        }

        $days = collect(DB::select("
            SELECT DISTINCT d FROM (
                SELECT CAST(started_at AS DATE) AS d FROM queue_job_executions WHERE started_at IS NOT NULL
                UNION SELECT CAST(finished_at AS DATE) FROM queue_job_executions WHERE finished_at IS NOT NULL
                UNION SELECT CAST(scheduled_at AS DATE) FROM scheduled_task_runs WHERE scheduled_at IS NOT NULL
                UNION SELECT CAST(started_at AS DATE) FROM scheduled_task_runs WHERE started_at IS NOT NULL
            ) days ORDER BY d DESC LIMIT 60"))->pluck('d')->map(fn ($d) => substr((string) $d, 0, 10));
        $this->assertContains($day, $days->all());

        $reports = app(AutomationReportingService::class);
        $state = app(MonitoringState::class);
        $aggregator = app(AutomationMetricsAggregator::class);
        $mismatches = [];

        foreach ($days as $date) {
            DB::table('automation_monitoring_state')->where('state_key', 'execution_pruned_before')->delete();
            [$start, $end] = $reports->periodBounds('daily', $date);
            $detailed = $reports->history($start, $end);

            $aggregator->aggregateDay(Carbon::parse($date));
            $state->put('execution_pruned_before', Carbon::parse($date)->addDay()->toDateString());
            $aggregated = $reports->history($start, $end);

            if ($aggregated['source'] !== 'aggregated') {
                $mismatches[$date] = 'source ' . $aggregated['source'];
            } elseif ([$detailed['queue'], $detailed['scheduler']] !== [$aggregated['queue'], $aggregated['scheduler']]) {
                $mismatches[$date] = ['detailed' => [$detailed['queue'], $detailed['scheduler']], 'aggregated' => [$aggregated['queue'], $aggregated['scheduler']]];
            }

            if ($date === $day) {
                // failed = failed + unknown (the reporting definition).
                $this->assertSame(['succeeded' => 2, 'failed' => 2, 'missed' => 1, 'skipped' => 1],
                    $reports->history($start, $end, ['automation' => 'qa:aggregate'])['scheduler']);
            }
        }

        $this->assertSame([], $mismatches, 'aggregated and detailed history differ');
    }

    /* ==============================================================
     | Helpers
     * ============================================================== */

    private function evaluateConfigWithEnv(?string $raw)
    {
        $saved = [getenv(self::ENV_KEY), $_ENV[self::ENV_KEY] ?? null, $_SERVER[self::ENV_KEY] ?? null];

        try {
            if ($raw === null) {
                putenv(self::ENV_KEY);
                unset($_ENV[self::ENV_KEY], $_SERVER[self::ENV_KEY]);
            } else {
                putenv(self::ENV_KEY . '=' . $raw);
                $_ENV[self::ENV_KEY] = $_SERVER[self::ENV_KEY] = $raw;
            }

            return (require config_path('automation_monitoring.php'))['circuit_breaker']['enabled'];
        } finally {
            $saved[0] === false ? putenv(self::ENV_KEY) : putenv(self::ENV_KEY . '=' . $saved[0]);
            if ($saved[1] === null) {
                unset($_ENV[self::ENV_KEY]);
            } else {
                $_ENV[self::ENV_KEY] = $saved[1];
            }
            if ($saved[2] === null) {
                unset($_SERVER[self::ENV_KEY]);
            } else {
                $_SERVER[self::ENV_KEY] = $saved[2];
            }
        }
    }

    private function profile(string $provider, string $name): AiModelProfile
    {
        $profile = new AiModelProfile(['name' => $name, 'provider' => $provider, 'model' => $provider . '-qa-model', 'enabled' => true]);
        $profile->setApiKey('qa-test-key-not-real');
        $profile->save();

        return $profile;
    }

    private function callProvider(AiModelProfile $profile): Throwable
    {
        try {
            app(AiProviderManager::class)->generate($profile, 'instructions', 'input');
        } catch (Throwable $e) {
            return $e;
        }

        $this->fail('provider call was expected to fail');
    }

    /** The exception callers saw before this change: a RuntimeException with this message, still retryable. */
    private function assertOriginalProviderFailure(Throwable $caught, int $status): void
    {
        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertInstanceOf(AiProviderException::class, $caught);
        $this->assertSame('AI provider request failed.', $caught->getMessage());
        $this->assertTrue($caught->retryable, 'HTTP ' . $status . ' stays retryable');
        $this->assertSame($status, $caught->statusCode);
    }

    private function providerIncident(string $profileName): AutomationIncident
    {
        return AutomationIncident::query()->where('component_type', AutomationIncident::TYPE_PROVIDER)
            ->where('component_key', 'like', 'provider:%')->where('component_name', 'like', '%' . $profileName . '%')->sole();
    }

    private function userWithRole(string $role): User
    {
        $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);
        $user = User::where('email', 'operations@wave1.invalid')->firstOrFail()->replicate();
        $user->forceFill(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@wave1.invalid', 'user_type_id' => $type->id,
            'name' => 'Automation QA ' . $role])->saveQuietly();

        return $user;
    }
}
