<?php

namespace Tests\Feature;

use App\Models\AutomationCircuitBreaker;
use App\Models\AutomationIncident;
use App\Models\QueueHealthSnapshot;
use App\Services\Automation\ProviderCircuitBreaker;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real multi-process races against the isolated PostgreSQL QA database.
 * Rows are committed (no wrapping transaction) under a unique marker and
 * removed in tearDown.
 */
class AutomationMonitoringConcurrencyPostgresTest extends TestCase
{
    private const PROCESSES = 6;

    private string $marker;

    public function createApplication()
    {
        if (!getenv('CRM_WAVE1_QA_ROOT')) {
            $this->markTestSkipped('Requires the isolated PostgreSQL QA environment.');
        }

        $app = require __DIR__ . '/../Support/wave1_qa_bootstrap.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $identity = DB::selectOne('SELECT current_database() AS db, current_user AS role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);
        $this->marker = 'qa-conc-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        AutomationIncident::query()->where('component_key', $this->marker)->delete();
        AutomationIncident::query()->where('component_key', 'like', 'circuit:%')->where('component_name', 'like', '%' . $this->marker . '%')->delete();
        QueueHealthSnapshot::query()->where('queue', $this->marker)->delete();
        AutomationCircuitBreaker::query()->where('scope_label', $this->marker)->delete();
        parent::tearDown();
    }

    /** @return array<int, array> decoded worker outputs */
    private function race(string $scenario, int $iterations): array
    {
        // Keep every process inside one clock minute (snapshot dedupe key).
        while ((int) date('s') > 40) {
            usleep(200000);
        }

        $startAt = microtime(true) + 4.0;
        $processes = [];

        for ($i = 0; $i < self::PROCESSES; $i++) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/Automation/automation_concurrency_worker.php'), $scenario, $this->marker, (string) $startAt, (string) $iterations], base_path(), null, null, 120);
            $process->start();
            $processes[] = $process;
        }

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
            $results[] = json_decode(trim($process->getOutput()), true);
        }

        $pids = array_unique(array_column($results, 'pid'));
        $this->assertCount(self::PROCESSES, $pids, 'separate OS processes');

        return $results;
    }

    public function test_concurrent_failures_create_one_incident_with_exact_count(): void
    {
        $results = $this->race('incident', 15);

        $this->assertSame([], array_merge(...array_column($results, 'errors')));
        $incidents = AutomationIncident::query()->where('component_key', $this->marker)->get();
        $this->assertCount(1, $incidents, 'one active incident despite concurrent first failures');
        $this->assertSame(self::PROCESSES * 15, $incidents->first()->failure_count, 'no lost updates');
    }

    public function test_concurrent_snapshot_capture_writes_one_row_per_minute(): void
    {
        $results = $this->race('snapshot', 5);

        $this->assertSame([], array_merge(...array_column($results, 'errors')));
        $this->assertSame(1, QueueHealthSnapshot::query()->where('queue', $this->marker)->count());
    }

    public function test_concurrent_callers_claim_exactly_one_probe(): void
    {
        config(['automation_monitoring.circuit_breaker.enabled' => true]);
        $breaker = app(ProviderCircuitBreaker::class);
        $scope = $breaker->scope('ai:qa', 'generation', $this->marker, $this->marker, hash('sha256', 'fp'));
        AutomationCircuitBreaker::query()->create([
            'scope_key' => $scope['key'], 'provider' => 'ai:qa', 'operation' => 'generation', 'scope_label' => $this->marker,
            'state' => AutomationCircuitBreaker::STATE_OPEN, 'failure_category' => 'provider_unavailable', 'consecutive_failures' => 5,
            'opened_at' => now()->subMinutes(10), 'open_until' => now()->subMinute(), 'config_fingerprint' => hash('sha256', 'fp'),
        ]);

        $results = $this->race('probe', 1);

        $this->assertSame([], array_merge(...array_column($results, 'errors')));
        $this->assertSame(1, array_sum(array_column($results, 'probe')), 'single-flight probe');
        $this->assertSame(self::PROCESSES - 1, array_sum(array_column($results, 'blocked')));
        $this->assertSame(0, array_sum(array_column($results, 'ok')), 'nobody bypasses the open circuit');
        $this->assertSame(AutomationCircuitBreaker::STATE_HALF_OPEN, AutomationCircuitBreaker::query()->where('scope_key', $scope['key'])->value('state'));
    }
}
