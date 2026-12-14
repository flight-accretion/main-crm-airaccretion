<?php

namespace App\Console\Commands;

use App\Services\Automation\MonitoringGuard;
use App\Services\Automation\QueueHealthSnapshotService;
use Illuminate\Console\Command;
use Throwable;

class CaptureQueueHealthSnapshots extends Command
{
    protected $signature = 'crm:capture-queue-health';

    protected $description = 'Capture current CRM queue health snapshots (pending, processing, delayed, retrying, failed)';

    public function handle(QueueHealthSnapshotService $service, MonitoringGuard $guard): int
    {
        if (!$guard->enabled()) {
            $this->warn('Automation monitoring is disabled.');

            return self::SUCCESS;
        }

        if (!$guard->tableAvailable('queue_health_snapshots')) {
            $this->error('Monitoring tables are not migrated yet.');

            return self::FAILURE;
        }

        $queues = $service->monitoredQueues();

        if (empty($queues)) {
            $this->error('No monitored queues configured.');

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($queues as $definition) {
            $connection = $definition['connection'];
            $queue = $definition['queue'];

            try {
                $snapshot = $service->capture($connection, $queue);

                $this->info(sprintf(
                    '%s/%s: pending=%d processing=%d delayed=%d retrying=%s failed=%s',
                    $connection,
                    $queue,
                    $snapshot->pending_count,
                    $snapshot->processing_count,
                    $snapshot->delayed_count,
                    $snapshot->retrying_count ?? 'n/a',
                    $snapshot->failed_count ?? 'n/a'
                ));
            } catch (Throwable $e) {
                $failed++;

                try {
                    $service->captureUnavailable($connection, $queue, class_basename($e));
                } catch (Throwable $ignored) {
                    // Snapshot storage itself unavailable.
                }

                $this->error($connection . '/' . $queue . ': snapshot failed (' . get_class($e) . ')');
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
