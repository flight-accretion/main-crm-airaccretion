<?php

namespace App\Providers;

use App\Listeners\RecordQueueJobExecution;
use App\Listeners\RecordScheduledTaskExecution;
use App\Listeners\RecordWorkerHeartbeat;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * Automation monitoring listeners are bound as singletons in
     * AppServiceProvider so per-process state is shared with the scheduler
     * before()/after() callbacks. Heartbeat runs before execution recording
     * on JobProcessing so the execution row can reference the worker.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],

        CommandStarting::class => [RecordScheduledTaskExecution::class],
        ScheduledTaskStarting::class => [RecordScheduledTaskExecution::class],
        ScheduledTaskFinished::class => [RecordScheduledTaskExecution::class],
        ScheduledTaskFailed::class => [RecordScheduledTaskExecution::class],
        ScheduledTaskSkipped::class => [RecordScheduledTaskExecution::class],

        Looping::class => [RecordWorkerHeartbeat::class],
        JobProcessing::class => [RecordWorkerHeartbeat::class, RecordQueueJobExecution::class],
        JobProcessed::class => [RecordQueueJobExecution::class],
        JobFailed::class => [RecordQueueJobExecution::class],
        JobExceptionOccurred::class => [RecordQueueJobExecution::class],
        WorkerStopping::class => [RecordQueueJobExecution::class, RecordWorkerHeartbeat::class],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        //
    }
}
