<?php

namespace Tests\Feature;

use App\Exceptions\AiProviderException;
use App\Models\AutomationIncident;
use App\Models\AutomationWorkerHeartbeat;
use App\Models\QueueHealthSnapshot;
use App\Models\User;
use App\Services\Automation\AutomationHealthSummaryService;
use App\Services\Automation\AutomationIncidentService;
use App\Services\Automation\AutomationOutcomeRecorder;
use App\Services\Automation\AutomationReconciliationService;
use App\Services\Automation\MonitoringGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Owner Dashboard "Automation & Queue Health" card against the isolated
 * PostgreSQL QA database. Every value on the card must equal the Automation
 * Health dashboard for the same data (same read model), stay current
 * regardless of the Owner financial period, and never show unavailable data
 * as zero. Each test runs in a transaction that is rolled back.
 */
class OwnerAutomationHealthPostgresTest extends IsolatedWave2PostgresTestCase
{
    private string $heartbeatPath;

    private ?string $heartbeatBefore = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 240, 'after_commit' => false],
            // A separate physical table, so google-chat coverage is independent of the default worker.
            'queue.connections.google_chat' => ['driver' => 'database', 'table' => 'jobs_google_chat_qa', 'queue' => 'google-chat', 'retry_after' => 240, 'after_commit' => false],
            'automation_monitoring.enabled' => true,
            'automation_monitoring.queues' => ['database' => ['default'], 'google_chat' => ['google-chat']],
            'automation_monitoring.required_worker_queues' => ['database' => ['default'], 'google_chat' => ['google-chat']],
        ]);
        app(MonitoringGuard::class)->forgetTableCache();

        $this->heartbeatPath = storage_path('framework/scheduler-heartbeat.txt');
        $this->heartbeatBefore = File::exists($this->heartbeatPath) ? File::get($this->heartbeatPath) : null;
        File::delete($this->heartbeatPath);

        foreach (['queue_health_snapshots', 'automation_incidents', 'automation_worker_heartbeats', 'queue_job_executions', 'scheduled_task_runs'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "$table must start empty in the QA database");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->heartbeatPath)) {
            $this->heartbeatBefore === null ? File::delete($this->heartbeatPath) : File::put($this->heartbeatPath, $this->heartbeatBefore);
        }

        parent::tearDown();
    }

    /* ==============================================================
     | Reconciliation with the Automation Health dashboard
     * ============================================================== */

    public function test_owner_card_and_automation_health_show_identical_current_values(): void
    {
        $this->seedMonitoring();
        $owner = $this->user('owner');

        $detail = $this->actingAs($owner)->get('/admin/automation-health')->assertOk();
        $live = $detail->viewData('live');
        $history = $detail->viewData('history');

        $page = $this->actingAs($owner)->get(route('admin.owner.dashboard'))->assertOk();
        $card = $page->viewData('automation')['health'];

        $this->assertSame('available', $card['state']);
        $this->assertSame($live['overall'], $card['overall']);
        $this->assertSame('critical', $card['overall']);
        $this->assertSame([
            'pending' => $live['totals']['pending'],
            'running' => $live['totals']['processing'],
            'retrying' => $live['totals']['retrying'],
            'failed' => $live['totals']['failed_retained'],
        ], $card['queues']);
        $this->assertSame(['pending' => 11, 'running' => 3, 'retrying' => 2, 'failed' => 5], $card['queues']);

        $required = collect($live['required_queues'])->keyBy('queue');
        $this->assertSame(['status' => 'running', 'workers' => $required['default']['workers']], $card['workers']['default']);
        $this->assertSame(['status' => 'no_worker', 'workers' => 0], $card['workers']['google_chat']);
        $this->assertFalse($required['google-chat']['available']);

        $this->assertSame('running', $card['scheduler']['status']);
        $this->assertFalse($live['scheduler']['stale']);
        $this->assertSame($live['scheduler']['heartbeat_at']->toDateTimeString(), $card['scheduler']['heartbeat_at']->toDateTimeString());

        $this->assertSame($live['open_incidents']['critical'], $card['incidents']['critical']);
        $this->assertSame($live['open_incidents']['warning'], $card['incidents']['warning']);
        $this->assertSame(AutomationIncident::open()->count(), $card['incidents']['open']);
        $this->assertSame(AutomationIncident::open()->where('component_type', 'application')->count(), $card['incidents']['business_open']);
        $this->assertSame($history['queue']['business_failures'], $card['incidents']['business_failures_today']);
        $this->assertSame($history['incidents_recovered'], $card['incidents']['recovered_today']);
        $this->assertSame(1, $card['incidents']['recovered_today']);
        $this->assertSame($live['latest_snapshot_at']->toDateTimeString(), $card['latest_update_at']->toDateTimeString());

        // The detailed dashboard lists the same open incidents (default daily view).
        $detailOpen = collect($detail->viewData('incidents')->items())->where('status', 'open')->pluck('id')->sort()->values()->all();
        $this->assertSame($detailOpen, collect($card['issues'])->pluck('id')->sort()->values()->all());

        // Rendered card: same numbers, and a billing failure is distinguishable from a worker outage.
        $html = $this->cardHtml($page->getContent());
        foreach (['pending' => 11, 'running' => 3, 'retrying' => 2, 'failed' => 5, 'open_incidents' => $card['incidents']['open'], 'recovered_today' => 1] as $metric => $value) {
            $this->assertMatchesRegularExpression('~data-ah-metric="'.$metric.'">\s*<span>[^<]+</span>\s*<b data-tnum>'.$value.'</b>~', $html, $metric);
        }
        $this->assertStringContainsString('data-overall="critical"', $html);
        $this->assertStringContainsString('data-ah-worker="default" data-status="running"', $html);
        $this->assertStringContainsString('data-ah-worker="google_chat" data-status="no_worker"', $html);
        $this->assertStringContainsString('data-component-type="application" data-error-type="billing_required"', $html);
        $this->assertStringContainsString('data-component-type="worker" data-error-type="worker_unavailable"', $html);
        $this->assertStringContainsString('Business automation &middot; Billing required', $html);
        $this->assertStringContainsString('Queue worker &middot; Worker unavailable', $html);
        $this->assertStringContainsString(e(AutomationHealthSummaryService::suggestedCheck('billing_required')), $html);
        $this->assertStringContainsString(e(AutomationHealthSummaryService::suggestedCheck('worker_unavailable')), $html);
        $this->assertStringContainsString('data-href="'.route('admin.automation-health.index').'"', $html);
        $this->assertStringContainsString('data-ah-open>View Automation Health', $html);
        $this->assertStringNotContainsString('no credit', $html, 'raw provider error text is not shown on the Owner card');
    }

    public function test_business_failure_is_visible_when_no_jobs_are_pending(): void
    {
        $this->snapshot('database', 'default', 0, 0, 0, 0);
        $this->snapshot('google_chat', 'google-chat', 0, 0, 0, 0);
        $this->worker('default,google-chat', 'database');
        $this->worker('google-chat', 'google_chat');
        File::put($this->heartbeatPath, now()->toDateTimeString());
        app(AutomationOutcomeRecorder::class)->failure('lead_ai_scoring', 'Lead AI scoring',
            new AiProviderException('AI provider request failed (402): no credit', false, 402), 'score-qa-1');

        $page = $this->actingAs($this->user('owner'))->get(route('admin.owner.dashboard'))->assertOk();
        $card = $page->viewData('automation')['health'];
        $live = $this->actingAs($this->user('owner'))->get('/admin/automation-health')->viewData('live');

        $this->assertSame(0, $card['queues']['pending']);
        $this->assertSame(1, $card['incidents']['business_open']);
        $this->assertSame($live['overall'], $card['overall']);
        $this->assertNotSame('healthy', $card['overall']);
        $this->assertSame('running', $card['workers']['default']['status']);
        $this->assertSame('running', $card['workers']['google_chat']['status']);
        $this->assertSame([['application', 'billing_required']], array_map(fn ($i) => [$i['component_type'], $i['error_type']], $card['issues']));

        $html = $this->cardHtml($page->getContent());
        $this->assertMatchesRegularExpression('~data-ah-metric="business_failures">\s*<span>[^<]+</span>\s*<b data-tnum>1</b>~', $html);
        $this->assertStringContainsString('Lead AI scoring — provider', $html);
    }

    public function test_recovery_is_reflected_in_both_dashboards(): void
    {
        $this->seedMonitoring();
        $owner = $this->user('owner');
        $before = $this->actingAs($owner)->get(route('admin.owner.dashboard'))->viewData('automation')['health'];

        // A later successful business operation recovers the provider incident.
        app(AutomationOutcomeRecorder::class)->success('lead_ai_scoring', now()->addSecond(), null);

        $after = $this->actingAs($owner)->get(route('admin.owner.dashboard'))->viewData('automation')['health'];
        $detail = $this->actingAs($owner)->get('/admin/automation-health');

        $this->assertSame($before['incidents']['open'] - 1, $after['incidents']['open']);
        $this->assertSame($before['incidents']['business_open'] - 1, $after['incidents']['business_open']);
        $this->assertSame($before['incidents']['recovered_today'] + 1, $after['incidents']['recovered_today']);
        $this->assertSame($detail->viewData('history')['incidents_recovered'], $after['incidents']['recovered_today']);
        $this->assertSame($detail->viewData('live')['open_incidents']['critical'], $after['incidents']['critical']);
        $this->assertNotContains('billing_required', array_column($after['issues'], 'error_type'));
        $this->assertSame('recovered', AutomationIncident::where('component_key', 'lead_ai_scoring.provider')->value('status'));
    }

    public function test_zero_queue_counts_are_zero_not_unavailable_on_both_dashboards(): void
    {
        // Regression: a 0 count on one queue must not turn the total into "unavailable".
        $this->snapshot('database', 'default', 7, 0, 0, 0);
        $this->snapshot('google_chat', 'google-chat', 0, 0, 0, 0);
        $this->worker('default', 'database');
        $this->worker('google-chat', 'google_chat');
        File::put($this->heartbeatPath, now()->toDateTimeString());
        $owner = $this->user('owner');

        $detail = $this->actingAs($owner)->get('/admin/automation-health')->assertOk();
        $this->assertSame(['pending' => 7, 'processing' => 0, 'delayed' => 0, 'retrying' => 0, 'failed_retained' => 0],
            array_intersect_key($detail->viewData('live')['totals'], array_flip(['pending', 'processing', 'delayed', 'retrying', 'failed_retained'])));
        $this->assertMatchesRegularExpression('~data-metric="processing">\s*<span>[^<]+</span>\s*<strong>0</strong>~', $detail->getContent());

        $page = $this->actingAs($owner)->get(route('admin.owner.dashboard'))->assertOk();
        $this->assertSame(['pending' => 7, 'running' => 0, 'retrying' => 0, 'failed' => 0], $page->viewData('automation')['health']['queues']);
        $this->assertSame('healthy', $page->viewData('automation')['health']['overall']);
        $this->assertSame($detail->viewData('live')['overall'], $page->viewData('automation')['health']['overall']);
        $html = $this->cardHtml($page->getContent());
        $this->assertStringContainsString('data-ah-metric="running"> <span>Running</span> <b data-tnum>0</b>', $html);
        $this->assertStringContainsString('data-ah-overall>Healthy', $html);
    }

    public function test_historical_financial_period_does_not_change_current_health(): void
    {
        $this->seedMonitoring();
        $owner = $this->user('owner');
        $strip = function (array $health) {
            unset($health['generated_at']);
            $health['scheduler']['heartbeat_at'] = (string) $health['scheduler']['heartbeat_at'];
            $health['latest_update_at'] = (string) $health['latest_update_at'];
            $health['issues'] = array_map(fn ($i) => array_merge($i, ['last_failed_at' => (string) $i['last_failed_at']]), $health['issues']);

            return $health;
        };

        $current = $strip($this->actingAs($owner)->get(route('admin.owner.dashboard'))->viewData('automation')['health']);
        foreach ([
            ['period' => 'monthly', 'month' => '2025-01'],
            ['period' => 'monthly', 'month' => now()->subMonths(6)->format('Y-m')],
            ['period' => 'custom', 'from_month' => '2025-01', 'to_month' => '2025-03'],
        ] as $query) {
            $response = $this->actingAs($owner)->get(route('admin.owner.dashboard', $query))->assertOk();
            $this->assertSame($current, $strip($response->viewData('automation')['health']), json_encode($query));
            $this->assertNotSame(now()->format('Y-m'), $response->viewData('period')['start']->format('Y-m'), 'the financial period really changed');
        }
    }

    /* ==============================================================
     | Missing data and fail-open
     * ============================================================== */

    public function test_monitoring_not_started_is_shown_as_unavailable_not_zero(): void
    {
        $page = $this->actingAs($this->user('owner'))->get(route('admin.owner.dashboard'))->assertOk();
        $card = $page->viewData('automation')['health'];

        $this->assertSame('not_initialized', $card['state']);
        $this->assertSame('unknown', $card['overall']);
        $this->assertSame(['pending' => null, 'running' => null, 'retrying' => null, 'failed' => null], $card['queues']);
        $this->assertSame('unavailable', $card['workers']['default']['status']);
        $this->assertSame('unavailable', $card['workers']['google_chat']['status']);
        $this->assertSame('unavailable', $card['scheduler']['status']);
        $this->assertNull($card['incidents']['open']);
        $this->assertNull($card['incidents']['business_failures_today']);
        $this->assertNull($card['incidents']['recovered_today']);

        $html = $this->cardHtml($page->getContent());
        $this->assertStringContainsString('Monitoring not started', $html);
        $this->assertDoesNotMatchRegularExpression('~<b data-tnum>0</b>~', $html);
        $this->assertStringNotContainsString('Healthy', $html);
        $this->assertStringContainsString('Scheduler heartbeat unavailable', $page->getContent());
    }

    public function test_missing_monitoring_tables_never_break_the_owner_dashboard(): void
    {
        DB::statement('ALTER TABLE queue_health_snapshots RENAME TO queue_health_snapshots_hidden_qa');
        app(MonitoringGuard::class)->forgetTableCache();

        $page = $this->actingAs($this->user('owner'))->get(route('admin.owner.dashboard'))->assertOk();
        $this->assertSame('not_migrated', $page->viewData('automation')['health']['state']);
        $page->assertSee('Monitoring unavailable')->assertSee('Exceptional Dashboard');
        $this->assertDoesNotMatchRegularExpression('~<b data-tnum>0</b>~', $this->cardHtml($page->getContent()));

        DB::statement('ALTER TABLE queue_health_snapshots_hidden_qa RENAME TO queue_health_snapshots');
        app(MonitoringGuard::class)->forgetTableCache();
    }

    /* ==============================================================
     | Permissions, performance and preserved infrastructure
     * ============================================================== */

    public function test_role_permissions_are_unchanged(): void
    {
        $this->actingAs($this->user('owner'))->get(route('admin.owner.dashboard'))->assertOk()
            ->assertSee('data-ah-open', false);
        $this->actingAs($this->user('owner'))->get('/admin/automation-health')->assertOk();

        foreach (['super-admin', 'admin', 'sales-manager', 'sales-executive', 'operations', 'accounts', 'hr'] as $role) {
            $this->actingAs($this->user($role))->get(route('admin.owner.dashboard'))->assertForbidden();
        }
        foreach (['admin', 'sales-manager', 'sales-executive', 'operations', 'accounts', 'hr'] as $role) {
            $this->actingAs($this->user($role))->get('/admin/automation-health')->assertForbidden();
        }
        $this->actingAs($this->user('super-admin'))->get('/admin/automation-health')->assertOk();
    }

    public function test_summary_query_count_is_bounded_and_makes_no_external_calls(): void
    {
        Http::fake();
        $this->seedMonitoring();
        $summary = app(AutomationHealthSummaryService::class);

        $count = function () use ($summary) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $summary->current();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $summary->current(); // warm the 60-second table-availability cache
        $small = $count();
        $incidents = app(AutomationIncidentService::class);
        for ($i = 0; $i < 40; $i++) {
            $incidents->recordFailure('scheduler', 'qa-volume-task-'.$i, 'command_failed', 'QA volume failure', 'warning', ['name' => 'QA volume '.$i]);
        }
        $large = $count();

        $this->assertSame($small, $large, 'query count does not grow with incident volume');
        $this->assertLessThanOrEqual(40, $large);
        $this->assertCount(AutomationHealthSummaryService::ISSUE_LIMIT, $summary->current()['issues']);
        Http::assertNothingSent();

        // Preserved infrastructure defaults.
        $this->assertFalse(config('automation_monitoring.circuit_breaker.enabled'));
        $this->assertFalse(config('automation_monitoring.retention.cleanup_enabled'));
    }

    /* ==============================================================
     | Fixtures
     * ============================================================== */

    private function seedMonitoring(): void
    {
        $this->snapshot('database', 'default', 7, 2, 1, 3);
        $this->snapshot('google_chat', 'google-chat', 4, 1, 1, 2);
        $this->worker('default', 'database');
        File::put($this->heartbeatPath, now()->toDateTimeString());

        // Real reconciliation: no live worker for google-chat opens a worker incident.
        $this->assertSame(1, app(AutomationReconciliationService::class)->checkRequiredWorkers());

        // Real business outcome: AI provider billing failure (HTTP 402).
        app(AutomationOutcomeRecorder::class)->failure('lead_ai_scoring', 'Lead AI scoring',
            new AiProviderException('AI provider request failed (402): no credit', false, 402), 'score-qa-1');

        // A scheduler failure that already recovered today.
        $incidents = app(AutomationIncidentService::class);
        $incidents->recordFailure('scheduler', 'qa-recovered-task', 'command_failed', 'QA failure', 'warning', ['name' => 'QA recovered task']);
        $this->assertSame(1, $incidents->recoverComponent('scheduler', 'qa-recovered-task', now()->addSecond(), 'scheduler_success', 'QA later success'));
    }

    private function snapshot(string $connection, string $queue, int $pending, int $processing, int $retrying, int $failed): void
    {
        QueueHealthSnapshot::create([
            'connection' => $connection, 'queue' => $queue, 'storage_key' => 'qa:'.$connection, 'available' => true,
            'pending_count' => $pending, 'processing_count' => $processing, 'delayed_count' => 0, 'retrying_count' => $retrying,
            'failed_count' => $failed, 'captured_at' => now()->startOfMinute(),
        ]);
    }

    private function worker(string $queues, string $connection): void
    {
        AutomationWorkerHeartbeat::create([
            'worker_key' => hash('sha256', $connection.$queues), 'connection' => $connection, 'queue' => $queues,
            'hostname' => 'qa-worker-host', 'process_id' => 4242, 'status' => AutomationWorkerHeartbeat::STATUS_RUNNING,
            'started_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    private function user(string $role): User
    {
        return User::where('email', $role.'@wave1.invalid')->firstOrFail();
    }

    private function cardHtml(string $html): string
    {
        preg_match('~<div class="ow-card s7 ow-ah".*?<h3 class="ow-ah-sub">~s', $html, $card);
        $this->assertNotEmpty($card, 'Automation & Queue Health card rendered');

        return preg_replace('/\s+/', ' ', $card[0]);
    }
}
