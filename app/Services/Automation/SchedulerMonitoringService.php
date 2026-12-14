<?php

namespace App\Services\Automation;

use App\Models\AutomationIncident;
use App\Models\ScheduledTaskRun;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Records scheduled task executions.
 *
 * Laravel 8.83 semantics (verified in vendor/laravel/framework):
 * - ScheduledTaskStarting is dispatched BEFORE the overlap mutex is taken,
 *   so it does not prove execution. Execution is recorded from the task's
 *   before() callback, which only runs after the mutex was acquired.
 * - If the mutex is held, Event::run() returns silently and
 *   ScheduledTaskFinished is still dispatched: that is an overlap skip.
 * - Background tasks: before() runs in the scheduler process; after()
 *   runs later in a separate `schedule:finish` process.
 */
class SchedulerMonitoringService
{
    public function __construct(
        private MonitoringGuard $guard,
        private AutomationIncidentService $incidents
    ) {
    }

    public function taskKey(Event $task): string
    {
        return hash('sha256', $task->mutexName());
    }

    public function start(Event $task, CarbonInterface $scheduledAt, bool $background): ?string
    {
        return $this->guard->run(['scheduled_task_runs'], function () use ($task, $scheduledAt, $background) {
            $uuid = (string) Str::uuid();

            ScheduledTaskRun::create([
                'run_uuid' => $uuid,
                'task_key' => $this->taskKey($task),
                'command' => $this->commandName($task),
                'task_summary' => $this->summary($task),
                'scheduled_at' => $scheduledAt,
                'started_at' => now(),
                'status' => ScheduledTaskRun::STATUS_RUNNING,
                'hostname' => gethostname() ?: null,
                'process_id' => getmypid() ?: null,
                'correlation' => $background ? null : ScheduledTaskRun::CORRELATION_FOREGROUND,
                'metadata' => $this->definition($task),
            ]);

            return $uuid;
        }, null, 'scheduler.start');
    }

    public function finish(?string $uuid, ?int $exitCode, ?Throwable $exception = null, ?string $correlation = null): void
    {
        if (!$uuid) {
            return;
        }

        $this->guard->run(['scheduled_task_runs'], function () use ($uuid, $exitCode, $exception, $correlation) {
            $result = DB::transaction(function () use ($uuid, $exitCode, $exception, $correlation) {
                $run = ScheduledTaskRun::query()->where('run_uuid', $uuid)->lockForUpdate()->first();

                // Duplicate or late completion: only an open run can be completed.
                if (!$run || !in_array($run->status, [ScheduledTaskRun::STATUS_RUNNING, ScheduledTaskRun::STATUS_POTENTIALLY_STUCK], true)) {
                    return null;
                }

                $finishedAt = now();
                $failed = $exception !== null || ($exitCode !== null && $exitCode !== 0);
                $status = $failed
                    ? ScheduledTaskRun::STATUS_FAILED
                    : ($exitCode === 0 ? ScheduledTaskRun::STATUS_SUCCESS : ScheduledTaskRun::STATUS_UNKNOWN);

                $classification = $exception ? app(AutomationFailureClassifier::class)->classify($exception) : null;
                $errorType = $classification['error_type'] ?? ($failed ? 'non_zero_exit_code' : null);
                $errorMessage = $classification
                    ? $classification['safe_message']
                    : ($failed ? 'Command exited with code ' . $exitCode . '. See the command log for details.' : null);

                $run->forceFill([
                    'status' => $status,
                    'exit_code' => $exitCode,
                    'finished_at' => $finishedAt,
                    'duration_ms' => $run->started_at ? (int) $run->started_at->diffInMilliseconds($finishedAt) : null,
                    'error_type' => $errorType,
                    'error_message' => $errorMessage,
                    'correlation' => $correlation ?? $run->correlation,
                ])->save();

                return [$run, $status, $errorType, $errorMessage];
            }, 3);

            if (!$result) {
                return;
            }

            [$run, $status, $errorType, $errorMessage] = $result;

            if ($status === ScheduledTaskRun::STATUS_FAILED) {
                $this->incidents->recordFailure(
                    AutomationIncident::TYPE_SCHEDULER,
                    $run->task_key,
                    $errorType,
                    $errorMessage,
                    AutomationIncident::SEVERITY_WARNING,
                    ['name' => $run->task_summary ?: $run->command, 'occurred_at' => $run->finished_at, 'reference' => $run->run_uuid]
                );
            } elseif ($status === ScheduledTaskRun::STATUS_SUCCESS && $run->started_at) {
                $this->incidents->recoverComponent(
                    AutomationIncident::TYPE_SCHEDULER,
                    $run->task_key,
                    $run->started_at,
                    'scheduled_success',
                    'A later scheduled execution of the same task completed with exit code 0.',
                    null,
                    ['run_uuid' => $run->run_uuid]
                );
            }
        }, null, 'scheduler.finish');
    }

    public function skipped(Event $task, CarbonInterface $scheduledAt, string $reason): void
    {
        $this->guard->run(['scheduled_task_runs'], function () use ($task, $scheduledAt, $reason) {
            ScheduledTaskRun::create([
                'run_uuid' => (string) Str::uuid(),
                'task_key' => $this->taskKey($task),
                'command' => $this->commandName($task),
                'task_summary' => $this->summary($task),
                'scheduled_at' => $scheduledAt,
                'finished_at' => now(),
                'status' => ScheduledTaskRun::STATUS_SKIPPED,
                'hostname' => gethostname() ?: null,
                'process_id' => getmypid() ?: null,
                'metadata' => ['skip_reason' => $reason] + $this->definition($task),
            ]);
        }, null, 'scheduler.skipped');
    }

    /**
     * Completion of a background task, called from the separate
     * `schedule:finish` process. The run UUID is propagated through the
     * process environment; if it is missing, a single open background run
     * of the same task is used (recorded as an inferred correlation).
     */
    public function finishBackground(Event $task, ?string $uuid): void
    {
        $this->guard->run(['scheduled_task_runs'], function () use ($task, $uuid) {
            $taskKey = $this->taskKey($task);

            if ($uuid && Str::isUuid($uuid)) {
                $exists = ScheduledTaskRun::query()
                    ->where('run_uuid', $uuid)
                    ->where('task_key', $taskKey)
                    ->exists();

                if ($exists) {
                    $this->finish($uuid, $task->exitCode, null, ScheduledTaskRun::CORRELATION_ENVIRONMENT);

                    return;
                }
            }

            $open = ScheduledTaskRun::query()
                ->where('task_key', $taskKey)
                ->running()
                ->whereNotNull('started_at')
                ->limit(2)
                ->pluck('run_uuid');

            if ($open->count() === 1) {
                $this->finish($open->first(), $task->exitCode, null, ScheduledTaskRun::CORRELATION_INFERRED);
            }
            // Ambiguous: leave for reconciliation rather than guess.
        }, null, 'scheduler.finish_background');
    }

    public function commandName(Event $task): string
    {
        $command = (string) $task->command;

        if (preg_match('/\bartisan["\']?\s+["\']?([a-zA-Z0-9:_-]+)/', $command, $matches)) {
            return $matches[1];
        }

        return $task->description ? Str::limit($task->description, 191, '') : 'scheduled-command';
    }

    /** Command with arguments, without the PHP binary path and with secrets masked. */
    public function summary(Event $task): string
    {
        $command = (string) $task->command;

        if (preg_match('/\bartisan["\']?\s+(.+)$/', $command, $matches)) {
            $command = $matches[1];
        }

        $command = preg_replace('/\s*>{1,2}\s*.*$/', '', $command) ?? $command;
        $command = preg_replace('/(--?[a-z_-]*(?:token|key|secret|password|pass)[a-z_-]*=)\S+/i', '$1***', $command) ?? $command;
        $command = str_replace(["'", '"'], '', $command);

        return Str::limit(trim($command), 255, '');
    }

    public function definition(Event $task): array
    {
        return [
            'expression' => $task->expression,
            'timezone' => $this->timezoneName($task),
            'background' => (bool) $task->runInBackground,
            'without_overlapping' => (bool) $task->withoutOverlapping,
            'mutex_expires_minutes' => $task->withoutOverlapping ? (int) $task->expiresAt : null,
        ];
    }

    public function timezoneName(Event $task): string
    {
        $timezone = $task->timezone ?: config('app.timezone');

        return $timezone instanceof \DateTimeZone ? $timezone->getName() : (string) $timezone;
    }
}
