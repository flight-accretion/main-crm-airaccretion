<?php

namespace App\Listeners;

use App\Services\Automation\WorkerHeartbeatService;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Looping (connectionName, queue) fires on every worker loop iteration,
 * including right after each job; WorkerStopping (status) fires on graceful
 * stop, queue:restart, memory/max-jobs/max-time limits and timeouts (before
 * SIGKILL). Forced kills (SIGKILL, container removal) fire nothing and are
 * detected by reconciliation as unresponsive.
 */
class RecordWorkerHeartbeat
{
    private WorkerHeartbeatService $heartbeat;

    public function __construct(WorkerHeartbeatService $heartbeat)
    {
        $this->heartbeat = $heartbeat;
    }

    public function handle($event): void
    {
        try {
            if ($event instanceof WorkerStopping) {
                $this->heartbeat->stopped((int) $event->status);

                return;
            }

            if (($event->connectionName ?? null) === 'sync') {
                return;
            }

            if ($event instanceof Looping) {
                $this->heartbeat->heartbeat((string) $event->connectionName, (string) $event->queue);

                return;
            }

            if ($event instanceof JobProcessing) {
                $this->heartbeat->processing((string) $event->connectionName, $event->job);
            }
        } catch (Throwable $e) {
            try {
                Log::warning('crm.automation_monitoring.worker_listener_failed', ['exception_type' => get_class($e)]);
            } catch (Throwable $ignored) {
                // Monitoring must not stop workers.
            }
        }
    }
}
