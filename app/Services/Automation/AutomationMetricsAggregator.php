<?php

namespace App\Services\Automation;

use App\Models\QueueJobExecution;
use App\Models\ScheduledTaskRun;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Per-day, per-component counts computed from the detailed tables, using
 * Asia/Kolkata business days (the application timezone; timestamps are
 * stored in it). The same definitions are used by AutomationReportingService
 * for live (non-aggregated) days, so aggregated and raw periods agree.
 */
class AutomationMetricsAggregator
{
    public function aggregateDay(Carbon $day): int
    {
        $start = $day->copy()->timezone(config('app.timezone'))->startOfDay();
        $end = $start->copy()->endOfDay();
        $now = now();
        $rows = [];

        foreach ($this->queueMetrics($start, $end)->groupBy('component_key') as $key => $items) {
            $rows[] = $this->row($start, 'queue', $key, $items->first()['component_name'], $items->first(), $now);
        }

        foreach ($this->schedulerMetrics($start, $end) as $item) {
            $rows[] = $this->row($start, 'scheduler', $item['component_key'], $item['component_name'], $item, $now);
        }

        if ($rows) {
            DB::table('automation_daily_aggregates')->upsert(
                $rows,
                ['metric_date', 'component_type', 'component_key'],
                ['component_name', 'attempts', 'unique_completed', 'retry_attempts', 'terminal_failures', 'business_failures',
                    'succeeded', 'failed', 'missed', 'skipped', 'aggregated_at', 'updated_at']
            );
        }

        return count($rows);
    }

    /** @return \Illuminate\Support\Collection<int, array> */
    public function queueMetrics(Carbon $start, Carbon $end, array $filters = [])
    {
        $query = DB::table('queue_job_executions')
            ->where(function ($q) use ($start, $end) {
                $q->whereBetween('started_at', [$start, $end])->orWhereBetween('finished_at', [$start, $end]);
            });

        $this->applyQueueFilters($query, $filters);

        return $query
            ->groupBy('component_key', 'job_class')
            ->select('component_key', 'job_class')
            ->selectRaw('SUM(CASE WHEN started_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS attempts', [$start, $end])
            ->selectRaw('COUNT(DISTINCT CASE WHEN status = ? AND finished_at BETWEEN ? AND ? THEN COALESCE(CAST(job_uuid AS VARCHAR), CAST(execution_uuid AS VARCHAR)) END) AS unique_completed', [QueueJobExecution::STATUS_COMPLETED, $start, $end])
            ->selectRaw('SUM(CASE WHEN started_at BETWEEN ? AND ? AND (attempt > 1 OR is_manual_retry = ?) THEN 1 ELSE 0 END) AS retry_attempts', [$start, $end, true])
            ->selectRaw('SUM(CASE WHEN status = ? AND finished_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS terminal_failures', [QueueJobExecution::STATUS_FAILED, $start, $end])
            ->selectRaw('SUM(CASE WHEN business_status = ? AND finished_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS business_failures', [QueueJobExecution::BUSINESS_FAILED, $start, $end])
            ->get()
            ->map(fn ($r) => [
                'component_key' => $r->component_key ?: 'queue:' . $r->job_class,
                'component_name' => class_basename($r->job_class),
                'attempts' => (int) $r->attempts,
                'unique_completed' => (int) $r->unique_completed,
                'retry_attempts' => (int) $r->retry_attempts,
                'terminal_failures' => (int) $r->terminal_failures,
                'business_failures' => (int) $r->business_failures,
            ]);
    }

    /** @return \Illuminate\Support\Collection<int, array> */
    public function schedulerMetrics(Carbon $start, Carbon $end, array $filters = [])
    {
        $query = DB::table('scheduled_task_runs')
            ->where(function ($q) use ($start, $end) {
                $q->whereBetween('scheduled_at', [$start, $end])
                    ->orWhere(fn ($q2) => $q2->whereNull('scheduled_at')->whereBetween('started_at', [$start, $end]));
            });

        if (!empty($filters['automation'])) {
            $query->where('task_key', $filters['automation']);
        }

        if (!empty($filters['error_type'])) {
            $query->where('error_type', $filters['error_type']);
        }

        return $query
            ->groupBy('task_key')
            ->select('task_key')
            ->selectRaw('MAX(task_summary) AS summary, MAX(command) AS command')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS succeeded', [ScheduledTaskRun::STATUS_SUCCESS])
            ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) AS failed', [ScheduledTaskRun::STATUS_FAILED, ScheduledTaskRun::STATUS_UNKNOWN])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS missed', [ScheduledTaskRun::STATUS_MISSED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS skipped', [ScheduledTaskRun::STATUS_SKIPPED])
            ->get()
            ->map(fn ($r) => [
                'component_key' => $r->task_key,
                'component_name' => $r->summary ?: $r->command,
                'succeeded' => (int) $r->succeeded,
                'failed' => (int) $r->failed,
                'missed' => (int) $r->missed,
                'skipped' => (int) $r->skipped,
            ]);
    }

    public function applyQueueFilters($query, array $filters): void
    {
        if (!empty($filters['queue'])) {
            $query->where('queue', $filters['queue']);
        }

        if (!empty($filters['automation'])) {
            $query->where('component_key', $filters['automation']);
        }

        if (!empty($filters['error_type'])) {
            $query->where('error_type', $filters['error_type']);
        }

        if (!empty($filters['worker'])) {
            $query->where('worker_key', $filters['worker']);
        }
    }

    private function row(Carbon $day, string $type, string $key, ?string $name, array $metrics, $now): array
    {
        return [
            'metric_date' => $day->toDateString(),
            'component_type' => $type,
            'component_key' => $key,
            'component_name' => $name ? mb_substr($name, 0, 255) : null,
            'attempts' => $metrics['attempts'] ?? 0,
            'unique_completed' => $metrics['unique_completed'] ?? 0,
            'retry_attempts' => $metrics['retry_attempts'] ?? 0,
            'terminal_failures' => $metrics['terminal_failures'] ?? 0,
            'business_failures' => $metrics['business_failures'] ?? 0,
            'succeeded' => $metrics['succeeded'] ?? 0,
            'failed' => $metrics['failed'] ?? 0,
            'missed' => $metrics['missed'] ?? 0,
            'skipped' => $metrics['skipped'] ?? 0,
            'aggregated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
