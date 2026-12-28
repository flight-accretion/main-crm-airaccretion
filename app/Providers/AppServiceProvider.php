<?php

namespace App\Providers;

use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\LeadRide;
use App\Observers\ClientObserver;
use App\Observers\LeadFollowupObserver;
use App\Observers\LeadObserver;
use App\Observers\LeadRideObserver;
use Illuminate\Support\ServiceProvider;
use App\Models\LeadChatMessage;
use App\Observers\LeadChatMessageObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->scoped(\App\Services\Attendance\AttendanceCalendarService::class);
        $this->app->scoped(\App\Services\SidebarPendingCounts::class);
        // One instance per request / queue job, so the customer_payment_reversals
        // availability check runs once instead of once per payment query.
        $this->app->scoped(\App\Services\EffectiveCustomerPayments::class);
        // WhatsApp AI Drive knowledge: read-only client, swappable in tests.
        $this->app->bind(\App\Services\Knowledge\KnowledgeDriveClient::class, \App\Services\Knowledge\GoogleDriveKnowledgeClient::class);
        // Automation monitoring keeps per-process state (active runs, worker
        // identity, current business outcome); these must be singletons.
        foreach ([
            \App\Listeners\RecordScheduledTaskExecution::class,
            \App\Listeners\RecordQueueJobExecution::class,
            \App\Listeners\RecordWorkerHeartbeat::class,
            \App\Services\Automation\WorkerHeartbeatService::class,
            \App\Services\Automation\WorkerContext::class,
            \App\Services\Automation\MonitoringGuard::class,
            \App\Services\Automation\AutomationOutcomeRecorder::class,
        ] as $automationSingleton) {
            $this->app->singleton($automationSingleton);
        }
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Lead::observe(LeadObserver::class);
        Client::observe(ClientObserver::class);
        LeadFollowup::observe(LeadFollowupObserver::class);
        LeadRide::observe(LeadRideObserver::class);
        LeadChatMessage::observe(
        LeadChatMessageObserver::class
        );

        // Schema can change inside one process (migrations, tests, a rolled-back
        // DDL transaction): forget the cached customer_payment_reversals check.
        $forgetPaymentTableCheck = function (): void {
            if ($this->app->resolved(\App\Services\EffectiveCustomerPayments::class)) {
                $this->app->make(\App\Services\EffectiveCustomerPayments::class)->forgetAvailability();
            }
        };
        $events = $this->app['events'];
        $events->listen(\Illuminate\Database\Events\QueryExecuted::class, function ($query) use ($forgetPaymentTableCheck): void {
            if (preg_match('/^\s*(create|drop|alter)\s+table\b/i', $query->sql)) {
                $forgetPaymentTableCheck();
            }
        });
        $events->listen([
            \Illuminate\Database\Events\TransactionRolledBack::class,
            \Illuminate\Database\Events\MigrationsEnded::class,
        ], $forgetPaymentTableCheck);
    }
}
