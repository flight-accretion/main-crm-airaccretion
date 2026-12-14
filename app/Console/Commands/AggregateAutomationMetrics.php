<?php

namespace App\Console\Commands;

use App\Services\Automation\AutomationMetricsAggregator;
use App\Services\Automation\MonitoringGuard;
use Carbon\Carbon;
use Illuminate\Console\Command;

class AggregateAutomationMetrics extends Command
{
    protected $signature = 'crm:aggregate-automation-metrics
        {--date= : Aggregate this business date only (Y-m-d)}
        {--days=3 : Re-aggregate the last N completed business days (idempotent)}';

    protected $description = 'Store per-day automation metrics so historical reports survive detailed retention cleanup';

    public function handle(AutomationMetricsAggregator $aggregator, MonitoringGuard $guard): int
    {
        if (!$guard->tableAvailable('automation_daily_aggregates')) {
            $this->error('Monitoring tables are not migrated yet.');

            return self::FAILURE;
        }

        $days = $this->option('date')
            ? [Carbon::createFromFormat('Y-m-d', (string) $this->option('date'), config('app.timezone'))]
            : collect(range(1, max(1, min(31, (int) $this->option('days')))))->map(fn ($i) => now()->subDays($i))->all();

        foreach ($days as $day) {
            $count = $aggregator->aggregateDay($day);
            $this->line($day->toDateString() . ': ' . $count . ' component rows');
        }

        return self::SUCCESS;
    }
}
