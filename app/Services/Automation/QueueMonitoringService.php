<?php

namespace App\Services\Automation;

use App\Models\AutomationIncident;
use App\Models\QueueJobExecution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * One row per job ATTEMPT. Unique jobs are identified by job_uuid; a
 * durable dedupe key (connection|queue|physical job id|attempt) protects
 * against duplicate events across processes.
 *
 * Status of an attempt:
 *  completed  - handler returned and the job was deleted (technical success)
 *  retrying   - attempt threw, Laravel will release it for another attempt
 *  released   - handler released the job itself (consumes an attempt)
 *  failed     - terminal; job marked failed (exhausted or non-retryable)
 *  abandoned  - worker stopped/timed out during the attempt
 * Retrying/released attempts are superseded as soon as the next attempt of
 * the same job starts, so they are not counted as live retries forever.
 */
class QueueMonitoringService
{
    public function __construct(
        private MonitoringGuard $guard,
        private AutomationIncidentService $incidents,
        private AutomationFailureClassifier $classifier,
        private WorkerContext $worker
    ) {
    }

    public function start(string $connection, $job, ?string $workerKey = null): ?string
    {
        return $this->guard->run(['queue_job_executions'], function () use ($connection, $job, $workerKey) {
            $now = now();
            $jobUuid = $this->safeCall(fn () => $job->uuid());
            $jobId = $this->safeCall(fn () => (string) $job->getJobId());
            $attempt = (int) $this->safeCall(fn () => $job->attempts(), 1);
            $queue = (string) ($this->safeCall(fn () => $job->getQueue()) ?: 'default');
            $class = Str::limit((string) ($this->safeCall(fn () => $job->resolveName()) ?: 'unknown'), 255, '');
            $jobTries = $this->safeCall(fn () => $job->maxTries());
            $jobTimeout = $this->safeCall(fn () => $job->timeout());
            $retryUntil = $this->safeCall(fn () => $job->retryUntil());

            $dedupeKey = sha1(implode('|', [$connection, $queue, $jobId ?? '-', $attempt, $jobUuid ?? '-']));
            $previous = $jobUuid
                ? QueueJobExecution::query()->where('job_uuid', $jobUuid)->orderByDesc('id')->first()
                : null;

            $isManualRetry = $previous && $previous->status === QueueJobExecution::STATUS_FAILED;
            $retryCycle = $previous ? ((int) $previous->retry_cycle + ($isManualRetry ? 1 : 0)) : 1;
            $uuid = (string) Str::uuid();

            $inserted = DB::table('queue_job_executions')->insertOrIgnore([
                'execution_uuid' => $uuid,
                'dedupe_key' => $dedupeKey,
                'job_uuid' => $jobUuid,
                'job_id' => $jobId,
                'correlation_id' => $jobUuid,
                'job_class' => $class,
                'component_key' => $this->componentKeyFor($class),
                'connection' => $connection,
                'queue' => $queue,
                'attempt' => max(1, $attempt),
                'max_attempts' => $jobTries ?? $this->worker->maxTries(),
                'retry_cycle' => max(1, $retryCycle),
                'is_manual_retry' => $isManualRetry,
                'timeout_seconds' => $jobTimeout ?? $this->worker->timeout(),
                'status' => QueueJobExecution::STATUS_PROCESSING,
                'started_at' => $now,
                'hostname' => gethostname() ?: null,
                'worker_key' => $workerKey,
                'metadata' => json_encode(array_filter([
                    'max_attempts_source' => $jobTries !== null ? 'job' : ($this->worker->maxTries() !== null ? 'worker' : 'unknown'),
                    'retry_until' => $retryUntil ? (int) $retryUntil : null,
                    'uuid_available' => $jobUuid !== null,
                ], fn ($v) => $v !== null)),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (!$inserted) {
                // Duplicate JobProcessing for the same physical attempt.
                return null;
            }

            if ($jobUuid) {
                QueueJobExecution::query()
                    ->where('job_uuid', $jobUuid)
                    ->whereIn('status', [QueueJobExecution::STATUS_RETRYING, QueueJobExecution::STATUS_RELEASED])
                    ->whereNull('superseded_at')
                    ->where('execution_uuid', '!=', $uuid)
                    ->update(['superseded_at' => $now, 'updated_at' => $now]);
            }

            return $uuid;
        }, null, 'queue.start');
    }

    public function finish(?string $uuid, string $status, ?Throwable $exception = null, array $business = []): void
    {
        if (!$uuid) {
            return;
        }

        $this->guard->run(['queue_job_executions'], function () use ($uuid, $status, $exception, $business) {
            $execution = DB::transaction(function () use ($uuid, $status, $exception, $business) {
                $execution = QueueJobExecution::query()->where('execution_uuid', $uuid)->lockForUpdate()->first();

                if (!$execution || $execution->status !== QueueJobExecution::STATUS_PROCESSING) {
                    return null;
                }

                $finishedAt = now();
                $classification = $exception ? $this->classifier->classify($exception) : null;
                $errorType = $classification['error_type'] ?? null;
                $errorMessage = $classification['safe_message'] ?? null;

                if ($status === QueueJobExecution::STATUS_FAILED && !$errorType) {
                    $errorType = 'terminal_queue_failure';
                    $errorMessage = 'Queue job was marked as failed.';
                }

                if ($status === QueueJobExecution::STATUS_ABANDONED && !$errorType) {
                    $errorType = 'worker_terminated';
                    $errorMessage = 'Worker stopped during this attempt; outcome unknown.';
                }

                $metadata = $execution->metadata ?? [];
                $metadata['exception_class'] = $exception ? get_class($exception) : null;
                $metadata['retryable'] = $classification['retryable'] ?? null;
                $metadata['severity'] = $classification['severity'] ?? null;

                if ($exception && ($detail = $this->classifier->safeDetail($exception))) {
                    $metadata['detail'] = $detail;
                }

                $execution->forceFill([
                    'status' => $status,
                    'finished_at' => $finishedAt,
                    'duration_ms' => $execution->started_at ? (int) $execution->started_at->diffInMilliseconds($finishedAt) : null,
                    'error_type' => $errorType,
                    'error_message' => $errorMessage,
                    'business_status' => $business['status'] ?? null,
                    'business_error_type' => $business['error_type'] ?? null,
                    'metadata' => array_filter($metadata, fn ($v) => $v !== null),
                ])->save();

                return $execution;
            }, 3);

            if (!$execution) {
                return;
            }

            $name = 'Queue job ' . class_basename($execution->job_class) . ' (' . $execution->queue . ')';

            if ($status === QueueJobExecution::STATUS_FAILED) {
                $this->incidents->recordFailure(
                    AutomationIncident::TYPE_QUEUE,
                    $execution->component_key ?: $this->componentKeyFor($execution->job_class),
                    $execution->error_type,
                    $execution->error_message,
                    $execution->error_type === AutomationFailureClassifier::MAX_ATTEMPTS
                        ? AutomationIncident::SEVERITY_CRITICAL
                        : ($execution->metadata['severity'] ?? AutomationIncident::SEVERITY_WARNING),
                    ['name' => $name, 'occurred_at' => $execution->finished_at, 'reference' => $execution->job_uuid ?? $execution->execution_uuid]
                );

                return;
            }

            if (
                $status === QueueJobExecution::STATUS_COMPLETED
                && $execution->job_uuid
                && ($business['status'] ?? null) !== QueueJobExecution::BUSINESS_FAILED
            ) {
                // Only a successful re-execution of the SAME failed job
                // clears its queue incident; other jobs of the class do not.
                $this->incidents->recoverReference(
                    AutomationIncident::TYPE_QUEUE,
                    $execution->component_key ?: $this->componentKeyFor($execution->job_class),
                    $execution->job_uuid,
                    $execution->started_at,
                    'queue_job_retry_success',
                    'The failed job was re-executed successfully.'
                );
            }
        }, null, 'queue.finish');
    }

    public function componentKeyFor(string $jobClass): string
    {
        $key = 'queue:' . $jobClass;

        return strlen($key) > 191 ? substr($key, 0, 150) . ':' . sha1($key) : $key;
    }

    private function safeCall(callable $callback, $default = null)
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            return $default;
        }
    }
}
