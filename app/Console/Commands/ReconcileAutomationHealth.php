<?php

namespace App\Console\Commands;

use App\Services\Automation\AutomationReconciliationService;
use App\Services\Automation\MonitoringGuard;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;

class ReconcileAutomationHealth extends Command
{
    protected $signature = 'crm:reconcile-automation-health';

    protected $description = 'Sync the schedule registry and detect missed/stuck scheduled runs, stale workers, unavailable queues and abandoned queue attempts (monitoring records only)';

    public function handle(AutomationReconciliationService $service, MonitoringGuard $guard, Schedule $schedule): int
    {
        if (!$guard->enabled()) {
            $this->warn('Automation monitoring is disabled.');

            return self::SUCCESS;
        }

        $result = $service->reconcile($schedule);

        foreach ($result as $key => $count) {
            $this->line($key . ': ' . ($count === null ? 'detector failed' : $count));
        }

        // Detections are findings, not command failures; a detector that
        // could not run is a monitoring failure and is reported as such.
        return in_array(null, $result, true) ? self::FAILURE : self::SUCCESS;
    }
}
