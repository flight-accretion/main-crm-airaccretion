<?php

namespace App\Listeners;

use App\Models\QueueJobExecution;
use App\Services\Automation\AutomationOutcomeRecorder;
use App\Services\Automation\QueueMonitoringService;
use App\Services\Automation\WorkerHeartbeatService;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Laravel 8.83 Worker event order (verified in Illuminate\Queue\Worker):
 *  success:            JobProcessing -> JobProcessed
 *  retryable failure:  JobProcessing -> JobExceptionOccurred -> (release)
 *  final failure:      JobProcessing -> JobFailed -> JobExceptionOccurred
 *  manual release:     JobProcessing -> JobProcessed (job->isReleased())
 *  timeout:            SIGALRM -> [JobFailed if exhausted] -> WorkerStopping -> SIGKILL
 * Bound as a singleton; the sync connection is not monitored.
 */
class RecordQueueJobExecution
{
    private QueueMonitoringService $monitor;

    private AutomationOutcomeRecorder $outcomes;

    /** spl_object_id(job) => execution uuid|null */
    private array $activeRuns = [];

    public function __construct(QueueMonitoringService $monitor, AutomationOutcomeRecorder $outcomes)
    {
        $this->monitor = $monitor;
        $this->outcomes = $outcomes;
    }

    public function handle($event): void
    {
        try {
            if ($event instanceof WorkerStopping) {
                // The attempt in flight (timeout or stop signal) has no completion event.
                foreach ($this->activeRuns as $key => $uuid) {
                    $this->monitor->finish($uuid, QueueJobExecution::STATUS_ABANDONED, null, $this->outcomes->pullBusinessOutcome());
                    unset($this->activeRuns[$key]);
                }

                return;
            }

            if (($event->connectionName ?? null) === 'sync') {
                return;
            }

            $job = $event->job;
            $key = spl_object_id($job);

            if ($event instanceof JobProcessing) {
                if (array_key_exists($key, $this->activeRuns)) {
                    return;
                }

                $uuid = $this->monitor->start(
                    $event->connectionName,
                    $job,
                    app(WorkerHeartbeatService::class)->workerKey()
                );

                $this->activeRuns[$key] = $uuid;
                $this->outcomes->beginExecution($uuid);

                return;
            }

            if (!array_key_exists($key, $this->activeRuns)) {
                return;
            }

            $uuid = $this->activeRuns[$key];
            unset($this->activeRuns[$key]);

            if ($event instanceof JobFailed) {
                $this->monitor->finish($uuid, QueueJobExecution::STATUS_FAILED, $event->exception, $this->outcomes->pullBusinessOutcome());

                return;
            }

            if ($event instanceof JobExceptionOccurred) {
                if ($job->hasFailed()) {
                    $status = QueueJobExecution::STATUS_FAILED;
                } elseif ($job->isReleased()) {
                    $status = QueueJobExecution::STATUS_RELEASED;
                } elseif ($job->isDeleted()) {
                    $status = QueueJobExecution::STATUS_UNKNOWN;
                } else {
                    // Laravel releases the job right after this event.
                    $status = QueueJobExecution::STATUS_RETRYING;
                }

                $this->monitor->finish($uuid, $status, $event->exception, $this->outcomes->pullBusinessOutcome());

                return;
            }

            if ($event instanceof JobProcessed) {
                if ($job->hasFailed()) {
                    $status = QueueJobExecution::STATUS_FAILED;
                } elseif ($job->isReleased()) {
                    $status = QueueJobExecution::STATUS_RELEASED;
                } elseif ($job->isDeleted()) {
                    $status = QueueJobExecution::STATUS_COMPLETED;
                } else {
                    $status = QueueJobExecution::STATUS_UNKNOWN;
                }

                $this->monitor->finish($uuid, $status, null, $this->outcomes->pullBusinessOutcome());
            }
        } catch (Throwable $e) {
            try {
                Log::warning('crm.automation_monitoring.queue_listener_failed', ['exception_type' => get_class($e)]);
            } catch (Throwable $ignored) {
                // Never interrupt actual queue execution.
            }
        }
    }
}
