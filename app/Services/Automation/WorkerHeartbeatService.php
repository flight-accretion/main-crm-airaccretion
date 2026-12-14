<?php

namespace App\Services\Automation;

use App\Models\AutomationWorkerHeartbeat;
use Illuminate\Support\Str;

/**
 * One row per worker process (random worker_key per process, so a restart
 * produces a new row and never "revives" the old one).
 *
 * Writes: one on start, one per job start, one on the first Looping after a
 * job, and otherwise at most one per heartbeat interval while idle.
 * A worker running a long job cannot heartbeat; its liveness is judged from
 * current_job_started_at + job timeout, never from last_seen_at alone.
 */
class WorkerHeartbeatService
{
    private ?string $workerKey = null;

    private ?string $connection = null;

    private ?string $queue = null;

    private int $lastHeartbeat = 0;

    private bool $processing = false;

    public function __construct(
        private MonitoringGuard $guard,
        private WorkerContext $context
    ) {
    }

    public function workerKey(): ?string
    {
        return $this->workerKey;
    }

    public function heartbeat(string $connection, string $queue, bool $force = false): void
    {
        $this->connection = $connection;
        $this->queue = $queue;

        $interval = max(5, (int) config('automation_monitoring.worker_heartbeat_interval_seconds', 30));

        if (!$force && !$this->processing && $this->workerKey && time() - $this->lastHeartbeat < $interval) {
            return;
        }

        $this->processing = false;

        $this->write([
            'status' => AutomationWorkerHeartbeat::STATUS_RUNNING,
            'last_seen_at' => now(),
            'stopped_at' => null,
            'stale_detected_at' => null,
            'current_job_uuid' => null,
            'current_job_class' => null,
            'current_job_started_at' => null,
        ]);
    }

    public function processing(string $connection, $job): void
    {
        $this->connection = $this->connection ?? $connection;
        $this->queue = $this->queue ?? (string) $job->getQueue();
        $this->processing = true;

        $timeout = null;

        try {
            $timeout = $job->timeout();
        } catch (\Throwable $e) {
            $timeout = null;
        }

        $this->write([
            'status' => AutomationWorkerHeartbeat::STATUS_PROCESSING,
            'last_seen_at' => now(),
            'stopped_at' => null,
            'stale_detected_at' => null,
            'current_job_uuid' => $job->uuid(),
            'current_job_class' => Str::limit((string) $job->resolveName(), 255, ''),
            'current_job_started_at' => now(),
            'metadata' => ['current_job_timeout' => $timeout ?? $this->context->timeout()],
        ]);
    }

    public function stopped(int $status = 0): void
    {
        if (!$this->workerKey) {
            return;
        }

        $this->guard->run(['automation_worker_heartbeats'], function () use ($status) {
            AutomationWorkerHeartbeat::query()->where('worker_key', $this->workerKey)->update([
                'status' => AutomationWorkerHeartbeat::STATUS_STOPPED,
                'last_seen_at' => now(),
                'stopped_at' => now(),
                'updated_at' => now(),
                'metadata' => json_encode(['exit_status' => $status]),
            ]);
        }, null, 'worker.stopped');
    }

    private function write(array $attributes): void
    {
        $this->guard->run(['automation_worker_heartbeats'], function () use ($attributes) {
            if (!$this->workerKey) {
                $this->workerKey = hash('sha256', (string) Str::uuid());
            }

            $worker = AutomationWorkerHeartbeat::firstOrNew(['worker_key' => $this->workerKey]);

            if (!$worker->exists) {
                $worker->started_at = now();
            }

            $worker->fill(array_merge([
                'connection' => Str::limit((string) $this->connection, 100, ''),
                'queue' => Str::limit((string) $this->queue, 191, ''),
                'hostname' => Str::limit(gethostname() ?: 'unknown', 191, ''),
                'process_id' => getmypid() ?: 0,
                'timeout_seconds' => $this->context->timeout(),
                'max_tries' => $this->context->maxTries(),
            ], $attributes));

            $worker->save();
            $this->lastHeartbeat = time();
        }, null, 'worker.write');
    }
}
