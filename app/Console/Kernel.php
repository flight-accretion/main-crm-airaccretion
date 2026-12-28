<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        if (config('operations.reschedule_window_automation', false)) {
            $schedule->command('operations:process-reschedule-windows')->hourly()
            ->timezone('Asia/Kolkata')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/reschedule-windows.log'));
        }
    $schedule->command('crm:scheduler-heartbeat')
        ->everyFiveMinutes()
        ->withoutOverlapping();

    if (config('services.msg91_campaigns.template_auto_sync_enabled', true)) {
        $schedule->command('msg91:sync-templates')
            ->everyFiveMinutes()
            ->withoutOverlapping();
    }

    if (config('services.msg91_campaigns.enabled', false)
    && filled(config('services.msg91_campaigns.numbers_url'))) {
    $schedule->command('msg91:sync-senders')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/msg91-sender-sync.log'));
}

    // Run ride reminders every 5 minutes to catch upcoming rides 5h and 1h ahead.
    $schedule->command(
        'reminders:send-ride-reminders --limit='
        . max(1, (int) config('crm.ride_reminder_batch_size', 50))
    )->everyFiveMinutes()->withoutOverlapping();

    // Resume unfinished invoice, review, vendor follow-up and Airpoints work after a first-time
    // ride completion. Retries are bounded; uncertain Airpoints submissions are never resubmitted.
    $schedule->command('rides:recover-completions --limit=25')
        ->everyFiveMinutes()
        ->withoutOverlapping(30);
    // Run product sync to Airpoints every 15 days at midnight
    $schedule->command('airpoints:sync-products')->cron('0 0 */15 * *')->withoutOverlapping();
    //$schedule->command('reminders:extra-services')->dailyAt('10:00');

     // Sales Executive Daily Update — Morning 9:00 AM IST (3:30 AM UTC)
    if (filter_var(config('cron.sales_update_enabled', true), FILTER_VALIDATE_BOOLEAN)) {
        $schedule->command('sales:send-update --session=Morning')
                 ->dailyAt('03:30')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/sales-update-cron.log'));
 
        // Sales Executive Daily Update — Evening 7:00 PM IST (13:30 UTC)
        $schedule->command('sales:send-update --session=Evening')
                 ->dailyAt('13:30')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/sales-update-cron.log'));
    }

        // Booking reminders are queued in batches to avoid one large cron send spike.
        $schedule->command(
                'booking:send-update --limit='
                . max(1, (int) config('crm.booking_reminder_batch_size', 100))
            )
            ->everyFiveMinutes()
            ->between('10:20', '11:55')
            ->timezone('Asia/Kolkata')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/booking-reminders.log'));

        $schedule->command(
                'reviews:send-reminders --limit='
                . max(1, (int) config('crm.review_reminder_batch_size', 100))
            )
            ->everyFiveMinutes()
            ->between('11:00', '12:00')
            ->timezone('Asia/Kolkata')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/review-reminders.log'));

        $schedule->command('lead:cancel-aged-dnp')->dailyAt('00:45')
            ->when(fn () => filter_var(env('CRM_DNP_AUTO_CANCEL_ENABLED', false), FILTER_VALIDATE_BOOLEAN))
            ->timezone('Asia/Kolkata')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/dnp-auto-cancel.log'));

        $schedule->command('lead:auto-cancel-expired-active-rides')
            ->dailyAt('00:30')
            ->timezone('Asia/Kolkata')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/lead-auto-cancel.log'));

        // Auto allocate queued leads every 5 minutes during office hours
        $schedule->command('lead:process-allocation')
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/lead-allocation.log'));

        $schedule->command('kpi:sync-outreach-pool')
            ->dailyAt('00:15')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/kpi-outreach-pool.log'));

        $schedule->command('kpi:purge-outreach-remarks')
            ->dailyAt('00:45')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/kpi-outreach-remarks.log'));

        $schedule->command('ivr:fetch-vi-leads')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/vi-ivr-sync.log'));

        $schedule
            ->command('lead-ai:process-pending --limit=2')
            ->everyMinute()
            ->withoutOverlapping(30)
            ->appendOutputTo(
                storage_path(
                    'logs/lead-ai-scoring.log'
                )
            );

         $schedule->command('email:fetch-leads')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->appendOutputTo(
            storage_path(
                'logs/email-leads.log'
            )
        );
        $schedule
        ->command(
            'call-summary:process-pending --limit=10'
        )
        ->everyFiveMinutes()
        ->withoutOverlapping(30)
        ->appendOutputTo(
            storage_path(
                'logs/call-summary-processing.log'
            )
        );

        $schedule
        ->command(
            'call-summary:replay-rejected --days=1 --limit=10'
        )
        ->everyFiveMinutes()
        ->withoutOverlapping(30)
        ->appendOutputTo(
            storage_path(
                'logs/call-summary-replay.log'
            )
        );

        $schedule
        ->command(
            'whatsapp:process-ai-replies'
            . ' --limit=' . max(
                1,
                (int) config('whatcrm.ai_process_limit', 10)
            )
            . ' --watch=' . max(
                0,
                (float) config('whatcrm.ai_scheduler_watch_seconds', 20)
            )
            . ' --sleep=' . max(
                0.5,
                (float) config('whatcrm.ai_scheduler_sleep_seconds', 1)
            )
        )
        ->everyMinute()
        ->withoutOverlapping(30)
        ->runInBackground()
        ->appendOutputTo(
            storage_path(
                'logs/whatsapp-ai-replies.log'
            )
        );

        $schedule
        ->command(
            'whatsapp:handoff-inactive-ai-conversations'
        )
        ->everyMinute()
        ->withoutOverlapping()
        ->appendOutputTo(
            storage_path(
                'logs/whatsapp-ai-handoff.log'
            )
        );

        // Weekly incremental sales-technique learning (disabled by default).
        if (filter_var(config('whatcrm.ai_sales_learning_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            $schedule
            ->command('ai:learn-sales-techniques')
            ->weeklyOn(0, '03:30')
            ->timezone('Asia/Kolkata')
            ->withoutOverlapping(240)
            ->when(fn () => \Illuminate\Support\Facades\Schema::hasTable('ai_knowledge_items'))
            ->appendOutputTo(
                storage_path(
                    'logs/ai-sales-learning.log'
                )
            );
        }

        // Website knowledge synchronization for the WhatsApp AI. Runs hourly but
        // only products that are due (refreshed about once a day) are processed,
        // so large catalogues are not starved and failures retry within the hour.
        // Only new/changed content is published; failures keep the last valid
        // knowledge. A PostgreSQL advisory lock in the command prevents parallel
        // runs across containers. Skipped until the ai_knowledge_* migration runs.
        if (filter_var(config('whatcrm.ai_knowledge_sync_enabled', true), FILTER_VALIDATE_BOOLEAN)) {
            $schedule
            ->command('ai:sync-website-knowledge --limit=100')
            ->hourlyAt(30)
            ->timezone('Asia/Kolkata')
            ->withoutOverlapping(120)
            ->when(fn () => \Illuminate\Support\Facades\Schema::hasTable('ai_knowledge_items'))
            ->appendOutputTo(
                storage_path(
                    'logs/ai-knowledge-sync.log'
                )
            );
        }

        // n8n website knowledge from the Google Drive staging folder (read-only,
        // incremental). Disabled by default (AI_KNOWLEDGE_DRIVE_SYNC_ENABLED).
        // The command also holds a PostgreSQL advisory lock across containers.
        if (filter_var(config('ai_knowledge.drive.sync_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            $schedule
            ->command('ai:sync-drive-knowledge')
            ->cron('*/'.max(5, min(59, (int) config('ai_knowledge.drive.poll_minutes', 15))).' * * * *')
            ->withoutOverlapping(60)
            ->when(fn () => \Illuminate\Support\Facades\Schema::hasTable('ai_knowledge_sync_runs'))
            ->appendOutputTo(storage_path('logs/ai-drive-knowledge-sync.log'));
        }

        // Read-only Meta Catalog reference index. Disabled by default
        // (META_CATALOG_SYNC_ENABLED).
        if (filter_var(config('meta_catalog.sync_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            $schedule
            ->command('meta:sync-catalog')
            ->cron('7 */'.max(1, min(23, intdiv(max(60, (int) config('meta_catalog.sync_interval_minutes', 60)), 60))).' * * *')
            ->withoutOverlapping(60)
            ->when(fn () => \Illuminate\Support\Facades\Schema::hasTable('meta_catalog_products'))
            ->appendOutputTo(storage_path('logs/meta-catalog-sync.log'));
        }

        $schedule
        ->command(
            'skyrack:sync-leads'
        )
        ->everyMinute()
        ->withoutOverlapping(30)
        ->appendOutputTo(
            storage_path(
                'logs/skyrack-lead-sync.log'
            )
        );

        $schedule
            ->command('operations:process-ride-alerts')
            ->hourly()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/operations-ride-alerts.log'));

        $schedule->command('google-chat:ensure-subscription')->hourly()->withoutOverlapping();
        $schedule->command('google-chat:retry-pending --limit=25')
            ->everyFiveMinutes()
            ->withoutOverlapping();
      $schedule
        ->command('google-chat:reconcile --limit=10')
        ->everyMinute()
        // Runs are budgeted to ~50s; a 10-minute mutex (default 24h) lets reconciliation resume after a killed run.
        ->withoutOverlapping(10)
        ->appendOutputTo(
            storage_path(
                'logs/google-chat-reconcile.log'
            )
        );

        $schedule->command('whatsapp:cleanup-ai-queue --limit=500')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/whatsapp-ai-queue-cleanup.log'));

        $schedule->command('queue:health')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/queue-health.log'));

        $schedule->command('queue:prune-failed --hours=72')
            ->dailyAt('01:15')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/queue-prune-failed.log'));

        $schedule->command('google-chat:prune-technical-logs --months=2')
            ->dailyAt('02:15')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/google-chat-prune.log'));

        $schedule->command('crm:prune-technical-data')
            ->dailyAt('02:35')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/crm-prune-technical-data.log'));

        $schedule->command('crm:prune-files')
            ->dailyAt('02:45')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/crm-prune-files.log'));

        $schedule->command('crm:prune-whatsapp-history')
            ->dailyAt('02:40')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/crm-prune-whatsapp-history.log'));

        $schedule->command('crm:storage-health')
            ->dailyAt('03:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/crm-storage-health.log'));

        $schedule->command('crm:scheduler-health')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/crm-scheduler-health.log'));

        $schedule->command('crm:production-safety-check')
            ->dailyAt('03:15')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/crm-production-safety.log'));

            if (
        config(
                'crm_backup.enabled',
                false
            )
        ) {

            $schedule
                ->command(
                    'crm:backup-daily'
                )
                ->dailyAt(
                    config(
                        'crm_backup.time',
                        '02:30'
                    )
                )
                ->timezone(
                    config(
                        'crm_backup.timezone',
                        'Asia/Kolkata'
                    )
                )
                ->withoutOverlapping(
                    180
                )
                ->appendOutputTo(
                    storage_path(
                        'logs/crm-backup.log'
                    )
                );
        }

        /*
        |--------------------------------------------------------------------------
        | Global Automation Monitoring
        |--------------------------------------------------------------------------
        |
        | Attach monitoring to every registered scheduled task.
        | Existing schedules, mutexes, command arguments and
        | business logic remain unchanged.
        |
        */

        $schedule->command('crm:capture-queue-health')
    ->everyFiveMinutes()
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(10)
    ->appendOutputTo(
        storage_path(
            'logs/queue-health-snapshots.log'
        )
    );

    $schedule->command(
    'crm:reconcile-automation-health'
)
    ->everyFiveMinutes()
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(10)
    ->appendOutputTo(
        storage_path(
            'logs/automation-reconciliation.log'
        )
    );

        $schedule->command('crm:aggregate-automation-metrics')
            ->dailyAt('00:20')
            ->timezone('Asia/Kolkata')
            ->withoutOverlapping(60)
            ->appendOutputTo(storage_path('logs/automation-aggregates.log'));

        // Destructive cleanup stays disabled unless
        // automation_monitoring.retention.cleanup_enabled is approved.
        $schedule->command('crm:prune-automation-monitoring')
            ->dailyAt('03:40')
            ->timezone('Asia/Kolkata')
            ->withoutOverlapping(60)
            ->appendOutputTo(storage_path('logs/automation-retention.log'));

        // Must stay last: attaches monitoring to every task registered above.
        $this->attachAutomationMonitoring($schedule);
    }

    /**
     * Attach execution monitoring to every registered scheduled task.
     * Callbacks are appended after existing before()/after() callbacks,
     * never alter schedules, mutexes or arguments, and swallow every
     * monitoring error so a task is never blocked by monitoring.
     */
    private function attachAutomationMonitoring(Schedule $schedule): void
    {
        \App\Listeners\RecordScheduledTaskExecution::attachTo($schedule);
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
