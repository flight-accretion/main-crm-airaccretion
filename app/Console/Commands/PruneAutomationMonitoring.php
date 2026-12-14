<?php

namespace App\Console\Commands;

use App\Models\AutomationIncident;
use App\Models\AutomationWorkerHeartbeat;
use App\Models\QueueJobExecution;
use App\Models\ScheduledTaskRun;
use App\Services\Automation\AutomationMetricsAggregator;
use App\Services\Automation\MonitoringGuard;
use App\Services\Automation\MonitoringState;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention for monitoring tables only.
 *
 * - Disabled unless automation_monitoring.retention.cleanup_enabled is true
 *   (proposed defaults are not yet approved); --dry-run always allowed.
 * - Days are aggregated BEFORE detailed rows are deleted, and the prune
 *   boundary is recorded so reports switch to aggregates for those days.
 * - Never deletes open incidents, running/processing executions, live
 *   workers, or anything outside the monitoring tables (failed_jobs keeps
 *   its existing queue:prune-failed policy).
 * - Bounded batches by primary key.
 */
class PruneAutomationMonitoring extends Command
{
    protected $signature = 'crm:prune-automation-monitoring {--dry-run : Report what would be deleted without deleting}';

    protected $description = 'Apply the automation monitoring retention policy (disabled until approved)';

    public function handle(MonitoringGuard $guard, AutomationMetricsAggregator $aggregator, MonitoringState $state): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (!$dryRun && !config('automation_monitoring.retention.cleanup_enabled', false)) {
            $this->info('Retention cleanup is disabled (automation_monitoring.retention.cleanup_enabled=false). Use --dry-run to preview.');

            return self::SUCCESS;
        }

        foreach (['scheduled_task_runs', 'queue_job_executions', 'queue_health_snapshots', 'automation_incidents', 'automation_worker_heartbeats', 'automation_daily_aggregates'] as $table) {
            if (!$guard->tableAvailable($table)) {
                $this->error('Monitoring tables are not migrated yet.');

                return self::FAILURE;
            }
        }

        $retention = config('automation_monitoring.retention');
        $executionCutoff = now()->subDays((int) $retention['execution_days'])->startOfDay();

        $plans = [
            'scheduled_task_runs' => ScheduledTaskRun::query()
                ->whereNotIn('status', [ScheduledTaskRun::STATUS_RUNNING, ScheduledTaskRun::STATUS_POTENTIALLY_STUCK])
                ->where('created_at', '<', $executionCutoff),
            'queue_job_executions' => QueueJobExecution::query()
                ->where('status', '!=', QueueJobExecution::STATUS_PROCESSING)
                ->where('created_at', '<', $executionCutoff),
            'queue_health_snapshots' => DB::table('queue_health_snapshots')
                ->where('captured_at', '<', now()->subDays((int) $retention['snapshot_days'])->startOfDay()),
            'automation_incidents' => AutomationIncident::query()
                ->whereIn('status', [AutomationIncident::STATUS_RECOVERED, AutomationIncident::STATUS_RESOLVED])
                ->where(fn ($q) => $q->where('recovered_at', '<', now()->subDays((int) $retention['incident_days']))
                    ->orWhere('resolved_at', '<', now()->subDays((int) $retention['incident_days']))),
            'automation_worker_heartbeats' => AutomationWorkerHeartbeat::query()
                ->whereIn('status', [AutomationWorkerHeartbeat::STATUS_STOPPED, AutomationWorkerHeartbeat::STATUS_UNRESPONSIVE])
                ->where('updated_at', '<', now()->subDays((int) $retention['stopped_worker_days'])),
        ];

        foreach ($plans as $table => $query) {
            $this->line(($dryRun ? '[dry-run] ' : '') . $table . ': ' . (clone $query)->count() . ' rows eligible');
        }

        if ($dryRun) {
            return self::SUCCESS;
        }

        // Aggregate every day that is about to lose detailed rows.
        $oldest = collect([
            DB::table('scheduled_task_runs')->where('created_at', '<', $executionCutoff)->min('created_at'),
            DB::table('queue_job_executions')->where('created_at', '<', $executionCutoff)->min('created_at'),
        ])->filter()->min();

        if ($oldest) {
            foreach (CarbonPeriod::create(Carbon::parse($oldest)->startOfDay(), $executionCutoff->copy()->subDay()) as $day) {
                $aggregator->aggregateDay(Carbon::instance($day));
            }
        }

        $previous = $state->get('execution_pruned_before');
        if (!$previous || Carbon::parse($previous)->lt($executionCutoff)) {
            $state->put('execution_pruned_before', $executionCutoff->toDateString());
        }

        $batch = max(100, (int) $retention['batch_size']);

        foreach ($plans as $table => $query) {
            $deleted = 0;

            do {
                $ids = (clone $query)->orderBy('id')->limit($batch)->pluck('id');
                $chunk = $ids->isEmpty() ? 0 : DB::table($table)->whereIn('id', $ids)->delete();
                $deleted += $chunk;
            } while ($chunk === $batch);

            $this->info($table . ': deleted ' . $deleted);
        }

        return self::SUCCESS;
    }
}
