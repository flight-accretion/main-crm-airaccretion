<?php

namespace App\Listeners;

use App\Services\Automation\SchedulerMonitoringService;
use App\Models\ScheduledTaskRun;
use Carbon\Carbon;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Bound as a singleton so the before()/after() callbacks attached in
 * App\Console\Kernel and the scheduler events share state per process.
 */
class RecordScheduledTaskExecution
{
    public const RUN_ENV = 'CRM_AUTOMATION_RUN_UUID';

    private SchedulerMonitoringService $monitor;

    /** spl_object_id(task) => run uuid|null */
    private array $activeRuns = [];

    /** spl_object_id(task) => true once before() ran for the current dispatch */
    private array $begun = [];

    private array $previousEnvironment = [];

    private ?Carbon $tick = null;

    public function __construct(SchedulerMonitoringService $monitor)
    {
        $this->monitor = $monitor;
    }

    /**
     * Attach monitoring callbacks to every event of a schedule. Appended
     * after existing callbacks; every monitoring error is swallowed.
     */
    public static function attachTo(Schedule $schedule): void
    {
        foreach ($schedule->events() as $task) {
            $task->before(function () use ($task) {
                try {
                    app(self::class)->begin($task);
                } catch (Throwable $e) {
                    // Monitoring must not block execution.
                }
            });

            $task->after(function () use ($task) {
                try {
                    app(self::class)->complete($task);
                } catch (Throwable $e) {
                    // Monitoring must not block execution.
                }
            });
        }
    }

    /** The minute schedule:run evaluated due events = the scheduled time of every task in this run. */
    public function scheduledTick(): Carbon
    {
        return ($this->tick ?? now())->copy()->startOfMinute();
    }

    public function begin(Event $task): void
    {
        try {
            $key = spl_object_id($task);

            if (!empty($this->begun[$key])) {
                return;
            }

            $this->begun[$key] = true;
            $task->exitCode = null;

            $uuid = $this->monitor->start($task, $this->scheduledTick(), (bool) $task->runInBackground);
            $this->activeRuns[$key] = $uuid;

            if ($task->runInBackground && $uuid) {
                $this->exportRunUuid($key, $uuid);
            }
        } catch (Throwable $e) {
            $this->reportError($e);
        }
    }

    public function complete(Event $task): void
    {
        try {
            if ($task->runInBackground) {
                // Runs inside the `schedule:finish` process.
                $uuid = getenv(self::RUN_ENV);
                $this->monitor->finishBackground($task, $uuid !== false && $uuid !== '' ? $uuid : null);

                return;
            }

            $key = spl_object_id($task);
            $this->monitor->finish($this->activeRuns[$key] ?? null, $task->exitCode);
            unset($this->activeRuns[$key]);
        } catch (Throwable $e) {
            $this->reportError($e);
        }
    }

    public function handle($event): void
    {
        try {
            if ($event instanceof CommandStarting) {
                if (in_array($event->command, ['schedule:run', 'schedule:test'], true)) {
                    $this->tick = now();
                }

                return;
            }

            $task = $event->task;
            $key = spl_object_id($task);

            if ($event instanceof ScheduledTaskSkipped) {
                // Laravel 8 implements withoutOverlapping() as a skip filter
                // that checks the mutex, so an overlap arrives here as well.
                $this->monitor->skipped($task, $this->scheduledTick(), $this->overlapHeld($task)
                    ? ScheduledTaskRun::SKIP_OVERLAP
                    : ScheduledTaskRun::SKIP_FILTER);

                return;
            }

            if ($event instanceof ScheduledTaskStarting) {
                // Does not prove execution: the overlap mutex is taken afterwards.
                unset($this->begun[$key]);

                return;
            }

            if ($event instanceof ScheduledTaskFailed) {
                $this->monitor->finish($this->activeRuns[$key] ?? null, $task->exitCode, $event->exception);
                $this->endDispatch($key);

                return;
            }

            if ($event instanceof ScheduledTaskFinished) {
                if (empty($this->begun[$key])) {
                    // Event::run() returned without running callbacks: the
                    // overlap mutex was held by a previous execution.
                    $this->monitor->skipped(
                        $task,
                        $this->scheduledTick(),
                        $task->withoutOverlapping ? ScheduledTaskRun::SKIP_OVERLAP : 'not_started'
                    );
                } elseif (!$task->runInBackground && array_key_exists($key, $this->activeRuns)) {
                    // after() callbacks did not complete the run; finish defensively.
                    $this->monitor->finish($this->activeRuns[$key], $task->exitCode);
                }

                $this->endDispatch($key);
            }
        } catch (Throwable $e) {
            $this->reportError($e);
        }
    }

    /**
     * Symfony Process (env = null) only forwards getenv() entries that also
     * exist in $_SERVER, plus $_ENV. putenv() alone is silently dropped, so
     * the UUID is written to all three.
     */
    private function exportRunUuid(int $key, string $uuid): void
    {
        $this->previousEnvironment[$key] = [
            'env' => getenv(self::RUN_ENV),
            'server' => $_SERVER[self::RUN_ENV] ?? null,
            'superglobal_env' => $_ENV[self::RUN_ENV] ?? null,
        ];

        putenv(self::RUN_ENV . '=' . $uuid);
        $_SERVER[self::RUN_ENV] = $uuid;
        $_ENV[self::RUN_ENV] = $uuid;
    }

    private function overlapHeld(Event $task): bool
    {
        if (!$task->withoutOverlapping) {
            return false;
        }

        try {
            return (bool) $task->mutex->exists($task);
        } catch (Throwable $e) {
            return false;
        }
    }

    private function endDispatch(int $key): void
    {
        unset($this->activeRuns[$key], $this->begun[$key]);

        if (!array_key_exists($key, $this->previousEnvironment)) {
            return;
        }

        $previous = $this->previousEnvironment[$key];
        unset($this->previousEnvironment[$key]);

        putenv($previous['env'] === false ? self::RUN_ENV : self::RUN_ENV . '=' . $previous['env']);

        if ($previous['server'] === null) {
            unset($_SERVER[self::RUN_ENV]);
        } else {
            $_SERVER[self::RUN_ENV] = $previous['server'];
        }

        if ($previous['superglobal_env'] === null) {
            unset($_ENV[self::RUN_ENV]);
        } else {
            $_ENV[self::RUN_ENV] = $previous['superglobal_env'];
        }
    }

    private function reportError(Throwable $e): void
    {
        try {
            Log::warning('crm.automation_monitoring.scheduler_listener_failed', ['exception_type' => get_class($e)]);
        } catch (Throwable $ignored) {
            // Monitoring must not interrupt CRM.
        }
    }
}
