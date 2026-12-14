<?php

/*
 * Separate-process worker for AutomationMonitoringConcurrencyPostgresTest.
 * Usage: php automation_concurrency_worker.php <scenario> <marker> <startAtMicrotime> <iterations>
 * Only touches rows identified by <marker> in the isolated QA database.
 */

require __DIR__ . '/../../../vendor/autoload.php';

$app = require __DIR__ . '/../wave1_qa_bootstrap.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Exceptions\AiProviderCircuitOpenException;
use App\Services\Automation\AutomationIncidentService;
use App\Services\Automation\ProviderCircuitBreaker;
use App\Services\Automation\QueueHealthSnapshotService;
use Illuminate\Support\Facades\DB;

[$script, $scenario, $marker, $startAt, $iterations] = $argv + [null, null, null, null, 1];

if (!preg_match('/^qa-conc-[a-f0-9]{12}$/', (string) $marker)) {
    fwrite(STDERR, "invalid marker\n");
    exit(2);
}

$identity = DB::selectOne('SELECT current_database() AS db, current_user AS role');
if ($identity->db !== 'accretion_wave1_qa' || $identity->role !== 'accretion_wave1_qa_role') {
    fwrite(STDERR, "isolation check failed\n");
    exit(3);
}

config([
    'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 240],
    'queue.failed' => ['driver' => 'database-uuids', 'database' => config('database.default'), 'table' => 'failed_jobs'],
    'automation_monitoring.enabled' => true,
    // Enforcement is off by default; only the probe race exercises it.
    'automation_monitoring.circuit_breaker.enabled' => $scenario === 'probe',
]);

// Barrier: every process starts at the same instant.
while (microtime(true) < (float) $startAt) {
    usleep(500);
}

$result = ['pid' => getmypid(), 'ok' => 0, 'blocked' => 0, 'probe' => 0, 'errors' => []];

for ($i = 0; $i < (int) $iterations; $i++) {
    try {
        switch ($scenario) {
            case 'incident':
                app(AutomationIncidentService::class)->recordFailure('scheduler', $marker, 'non_zero_exit_code', 'exit 1', 'warning', ['name' => $marker]);
                $result['ok']++;
                break;

            case 'snapshot':
                app(QueueHealthSnapshotService::class)->capture('database', $marker);
                $result['ok']++;
                break;

            case 'probe':
                $breaker = app(ProviderCircuitBreaker::class);
                $scope = $breaker->scope('ai:qa', 'generation', $marker, $marker, hash('sha256', 'fp'));
                try {
                    $token = $breaker->beforeCall($scope);
                    $token === null ? $result['ok']++ : $result['probe']++;
                } catch (AiProviderCircuitOpenException $e) {
                    $result['blocked']++;
                }
                break;

            default:
                throw new RuntimeException('unknown scenario');
        }
    } catch (Throwable $e) {
        $result['errors'][] = get_class($e) . ': ' . substr($e->getMessage(), 0, 200);
    }
}

echo json_encode($result) . PHP_EOL;
