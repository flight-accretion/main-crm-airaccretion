<?php

namespace App\Services\Automation;

use App\Models\AutomationCircuitBreaker;
use App\Models\AutomationIncident;
use App\Models\AutomationScheduledTask;
use App\Models\AutomationWorkerHeartbeat;
use App\Models\QueueHealthSnapshot;
use App\Models\QueueJobExecution;
use App\Models\ScheduledTaskRun;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Read model for the Automation & Queue Health dashboard.
 *
 * Definitions (shared with AutomationMetricsAggregator):
 * - Periods use Asia/Kolkata business days; weeks run Monday to Sunday.
 * - "attempts" counts every execution attempt; "unique completed" counts
 *   distinct jobs (job uuid) that completed; retries are attempts > 1 or
 *   manual-retry attempts. Terminal failures are failures that happened in
 *   the period; "retained failed" is the current failed_jobs count.
 * - Pending is point-in-time: history reports opening, closing, peak,
 *   average of observed snapshots and time-weighted average. Snapshots are
 *   never summed. Missing data is null, never zero.
 */
class AutomationReportingService
{
    public const PERIODS = ['daily', 'weekly', 'monthly'];

    public function __construct(
        private MonitoringGuard $guard,
        private QueueHealthSnapshotService $snapshots,
        private AutomationReconciliationService $reconciliation,
        private AutomationMetricsAggregator $aggregator,
        private MonitoringState $state
    ) {
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function periodBounds(string $period, ?string $date): array
    {
        $tz = config('automation_monitoring.timezone', 'Asia/Kolkata');
        $anchor = $date ? Carbon::createFromFormat('Y-m-d', $date, $tz) : now($tz);

        switch ($period) {
            case 'weekly':
                $start = $anchor->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
                $end = $anchor->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
                break;
            case 'monthly':
                $start = $anchor->copy()->startOfMonth()->startOfDay();
                $end = $anchor->copy()->endOfMonth()->endOfDay();
                break;
            default:
                $start = $anchor->copy()->startOfDay();
                $end = $anchor->copy()->endOfDay();
        }

        $appTz = config('app.timezone');

        return [$start->setTimezone($appTz), $end->setTimezone($appTz)];
    }

    public function available(): bool
    {
        foreach (['scheduled_task_runs', 'queue_job_executions', 'queue_health_snapshots', 'automation_incidents', 'automation_worker_heartbeats'] as $table) {
            if (!$this->guard->tableAvailable($table)) {
                return false;
            }
        }

        return true;
    }

    /* ------------------------------------------------------------------
     | Live state
     * ------------------------------------------------------------------ */

    public function live(): array
    {
        $staleMinutes = (int) config('automation_monitoring.snapshot_stale_after_minutes', 15);
        $queues = [];

        foreach ($this->snapshots->monitoredQueues() as $definition) {
            $snapshot = QueueHealthSnapshot::query()
                ->forQueue($definition['connection'], $definition['queue'])
                ->orderByDesc('captured_at')
                ->first();

            $usable = $snapshot && $snapshot->available;
            $queues[] = [
                'connection' => $definition['connection'],
                'queue' => $definition['queue'],
                'captured_at' => $snapshot?->captured_at,
                'stale' => !$snapshot || $snapshot->captured_at->lt(now()->subMinutes($staleMinutes)),
                'available' => $usable,
                'pending' => $usable ? $snapshot->pending_count : null,
                'processing' => $usable ? $snapshot->processing_count : null,
                'expired_reservations' => $usable ? $snapshot->expired_reservation_count : null,
                'delayed' => $usable ? $snapshot->delayed_count : null,
                'retrying' => $usable ? $snapshot->retrying_count : null,
                'failed_retained' => $usable ? $snapshot->failed_count : null,
                'oldest_pending_seconds' => $usable ? $snapshot->oldest_pending_seconds : null,
            ];
        }

        $workers = AutomationWorkerHeartbeat::query()
            ->where(fn ($q) => $q->whereIn('status', AutomationWorkerHeartbeat::LIVE_STATUSES)
                ->orWhere('updated_at', '>=', now()->subDay()))
            ->orderByDesc('last_seen_at')
            ->limit(50)
            ->get()
            ->map(fn (AutomationWorkerHeartbeat $w) => $this->workerRow($w));

        $latestSnapshot = QueueHealthSnapshot::query()->where('available', true)->max('captured_at');
        $latestSchedulerRecord = ScheduledTaskRun::query()->max('created_at');
        $heartbeat = $this->schedulerHeartbeat();
        $openIncidents = AutomationIncident::query()->open()
            ->selectRaw('severity, COUNT(*) AS total')->groupBy('severity')->pluck('total', 'severity');

        $requiredMissing = $this->requiredQueueStatus($workers);
        $schedulerStale = $heartbeat === null || $heartbeat->lt(now()->subMinutes((int) config('automation_monitoring.scheduler_heartbeat_stale_minutes', 10)));
        $criticalOpen = (int) ($openIncidents[AutomationIncident::SEVERITY_CRITICAL] ?? 0);

        return [
            'queues' => $queues,
            'totals' => [
                'pending' => $this->sumNullable($queues, 'pending'),
                'processing' => $this->sumNullable($queues, 'processing'),
                'delayed' => $this->sumNullable($queues, 'delayed'),
                'retrying' => $this->sumNullable($queues, 'retrying'),
                'failed_retained' => $this->sumNullable($queues, 'failed_retained'),
                'live_retrying_attempts' => QueueJobExecution::query()->retrying()->whereNotNull('job_uuid')->distinct()->count('job_uuid'),
            ],
            'workers' => $workers,
            'active_workers' => $workers->where('health', 'healthy')->count(),
            'unhealthy_workers' => $workers->whereIn('health', ['unresponsive', 'stale'])->count(),
            'required_queues' => $requiredMissing,
            'open_incidents' => ['critical' => $criticalOpen, 'warning' => (int) ($openIncidents[AutomationIncident::SEVERITY_WARNING] ?? 0)],
            'scheduler' => [
                'heartbeat_at' => $heartbeat,
                'last_record_at' => $latestSchedulerRecord ? Carbon::parse($latestSchedulerRecord) : null,
                'stale' => $schedulerStale,
            ],
            'latest_snapshot_at' => $latestSnapshot ? Carbon::parse($latestSnapshot) : null,
            'snapshot_stale' => !$latestSnapshot || Carbon::parse($latestSnapshot)->lt(now()->subMinutes($staleMinutes)),
            'last_reconciliation' => $this->state->get('last_reconciliation'),
            'overall' => $this->overallHealth($schedulerStale, $criticalOpen, collect($requiredMissing)->where('available', false)->count(), $latestSnapshot === null),
            'circuits' => AutomationCircuitBreaker::query()->where('state', '!=', AutomationCircuitBreaker::STATE_CLOSED)
                ->orWhere('consecutive_failures', '>', 0)->orderByDesc('updated_at')->limit(20)->get(),
            'generated_at' => now(),
        ];
    }

    public function workerRow(AutomationWorkerHeartbeat $worker): array
    {
        $reason = in_array($worker->status, AutomationWorkerHeartbeat::LIVE_STATUSES, true)
            ? $this->reconciliation->workerStaleReason($worker, now())
            : null;

        $health = match (true) {
            $worker->status === AutomationWorkerHeartbeat::STATUS_STOPPED => 'stopped',
            $worker->status === AutomationWorkerHeartbeat::STATUS_UNRESPONSIVE => 'unresponsive',
            $reason !== null => 'stale',
            default => 'healthy',
        };

        return [
            'id' => $worker->id,
            'identity' => $worker->hostname . ' #' . $worker->process_id,
            'connection' => $worker->connection,
            'queues' => $worker->queueNames(),
            'status' => $worker->status,
            'health' => $health,
            'stale_reason' => $reason ?? (($worker->metadata ?? [])['stale_reason'] ?? null),
            'last_seen_at' => $worker->last_seen_at,
            'started_at' => $worker->started_at,
            'current_job' => $worker->current_job_class ? class_basename($worker->current_job_class) : null,
            'current_job_seconds' => $worker->current_job_started_at ? $worker->current_job_started_at->diffInSeconds(now()) : null,
            'timeout_seconds' => $worker->timeout_seconds,
        ];
    }

    private function requiredQueueStatus($workers): array
    {
        $result = [];

        foreach ((array) config('automation_monitoring.required_worker_queues', []) as $connection => $queues) {
            $storage = $this->snapshots->storageKey((string) $connection) ?? 'connection:' . $connection;

            foreach ((array) $queues as $queue) {
                $count = collect($workers)->filter(fn ($w) => $w['health'] === 'healthy'
                    && (($this->snapshots->storageKey($w['connection']) ?? 'connection:' . $w['connection']) === $storage)
                    && in_array($queue, $w['queues'], true))->count();

                $result[] = ['connection' => $connection, 'queue' => $queue, 'workers' => $count, 'available' => $count > 0];
            }
        }

        return $result;
    }

    private function overallHealth(bool $schedulerStale, int $criticalOpen, int $queuesWithoutWorkers, bool $noData): string
    {
        if ($noData) {
            return 'unknown';
        }

        if ($schedulerStale || $criticalOpen > 0 || $queuesWithoutWorkers > 0) {
            return 'critical';
        }

        return AutomationIncident::query()->open()->exists() ? 'degraded' : 'healthy';
    }

    public function schedulerHeartbeat(): ?Carbon
    {
        try {
            $path = storage_path('framework/scheduler-heartbeat.txt');

            if (File::exists($path)) {
                return Carbon::parse(trim((string) File::get($path)));
            }
        } catch (Throwable $e) {
            // Fall through to database evidence.
        }

        $latest = ScheduledTaskRun::query()->whereNotNull('started_at')->max('started_at');

        return $latest ? Carbon::parse($latest) : null;
    }

    private function sumNullable(array $rows, string $key): ?int
    {
        $values = collect($rows)->pluck($key);

        // Strict check: contains(null) compares loosely and treats a 0 count as missing.
        return $values->contains(fn ($value) => $value === null) || $values->isEmpty() ? null : (int) $values->sum();
    }

    /* ------------------------------------------------------------------
     | History
     * ------------------------------------------------------------------ */

    public function history(Carbon $start, Carbon $end, array $filters = []): array
    {
        $prunedBefore = $this->state->get('execution_pruned_before');
        $boundary = $prunedBefore ? Carbon::parse($prunedBefore, config('app.timezone'))->startOfDay() : null;
        $rawStart = $boundary && $boundary->gt($start) ? $boundary->copy() : $start->copy();

        $queue = collect();
        $scheduler = collect();
        $source = 'detailed';

        if ($rawStart->lte($end)) {
            $queue = $this->aggregator->queueMetrics($rawStart, $end, $filters);
            $scheduler = $this->aggregator->schedulerMetrics($rawStart, $end, $filters);
        }

        if ($boundary && $boundary->gt($start)) {
            $source = $rawStart->lte($end) ? 'aggregated+detailed' : 'aggregated';
            $aggregateEnd = $boundary->copy()->subDay()->min($end)->toDateString();
            $aggregates = DB::table('automation_daily_aggregates')
                ->whereBetween('metric_date', [$start->toDateString(), $aggregateEnd])
                ->when(!empty($filters['automation']), fn ($q) => $q->where('component_key', $filters['automation']))
                ->get();
            $queue = $queue->concat($aggregates->where('component_type', 'queue')->map(fn ($r) => (array) $r));
            $scheduler = $scheduler->concat($aggregates->where('component_type', 'scheduler')->map(fn ($r) => (array) $r));
        }

        $queueTotals = [];
        foreach (['attempts', 'unique_completed', 'retry_attempts', 'terminal_failures', 'business_failures'] as $metric) {
            $queueTotals[$metric] = (int) $queue->sum($metric);
        }

        $schedulerTotals = [];
        foreach (['succeeded', 'failed', 'missed', 'skipped'] as $metric) {
            $schedulerTotals[$metric] = (int) $scheduler->sum($metric);
        }

        $hasData = $this->hasDataFor($start, $end);

        return [
            'source' => $source,
            'has_data' => $hasData,
            'queue' => $hasData ? $queueTotals : array_map(fn () => null, $queueTotals),
            'scheduler' => $hasData ? $schedulerTotals : array_map(fn () => null, $schedulerTotals),
            'queue_by_component' => $queue->groupBy('component_key')->map(fn ($rows, $key) => [
                'component_key' => $key,
                'name' => $rows->first()['component_name'] ?? $key,
                'attempts' => (int) $rows->sum('attempts'),
                'unique_completed' => (int) $rows->sum('unique_completed'),
                'retry_attempts' => (int) $rows->sum('retry_attempts'),
                'terminal_failures' => (int) $rows->sum('terminal_failures'),
                'business_failures' => (int) $rows->sum('business_failures'),
            ])->values(),
            'incidents_opened' => AutomationIncident::query()->whereBetween('first_failed_at', [$start, $end])
                ->when(!empty($filters['error_type']), fn ($q) => $q->where('error_type', $filters['error_type']))->count(),
            'incidents_recovered' => AutomationIncident::query()->whereBetween('recovered_at', [$start, $end])
                ->when(!empty($filters['error_type']), fn ($q) => $q->where('error_type', $filters['error_type']))->count(),
            'incidents_resolved' => AutomationIncident::query()->whereBetween('resolved_at', [$start, $end])->count(),
        ];
    }

    /**
     * Monitoring coverage: whether any monitoring record exists on or before
     * the period end (a period before monitoring started has no data).
     */
    public function hasDataFor(Carbon $start, Carbon $end): bool
    {
        $first = collect([
            ScheduledTaskRun::query()->min('created_at'),
            ScheduledTaskRun::query()->min('started_at'),
            ScheduledTaskRun::query()->min('scheduled_at'),
            QueueJobExecution::query()->min('created_at'),
            QueueJobExecution::query()->min('started_at'),
            QueueHealthSnapshot::query()->min('captured_at'),
            DB::table('automation_daily_aggregates')->min('metric_date'),
        ])->filter()->map(fn ($v) => Carbon::parse($v))->min();

        return $first !== null && $first->lte($end);
    }

    /**
     * Backlog statistics from point-in-time snapshots. Pending counts are
     * never summed: opening/closing/peak are observed values; the observed
     * average is the mean of snapshots; the time-weighted average weights
     * each snapshot by how long it stayed current (gaps longer than 3x the
     * capture interval are excluded and reduce coverage).
     */
    public function backlog(Carbon $start, Carbon $end, ?string $queue = null): array
    {
        $rows = QueueHealthSnapshot::query()
            ->where('available', true)
            ->whereBetween('captured_at', [$start, $end])
            ->when($queue, fn ($q) => $q->where('queue', $queue))
            ->orderBy('captured_at')
            ->get(['queue', 'captured_at', 'pending_count']);

        if ($rows->isEmpty()) {
            return ['samples' => 0, 'opening' => null, 'closing' => null, 'peak' => null, 'observed_average' => null,
                'time_weighted_average' => null, 'coverage_percent' => null, 'series' => []];
        }

        // Combine queues per capture minute (sum of DIFFERENT queues at the
        // same instant is a valid total backlog).
        $points = $rows->groupBy(fn ($r) => $r->captured_at->format('Y-m-d H:i'))
            ->map(fn ($g) => ['at' => $g->first()->captured_at, 'pending' => (int) $g->sum('pending_count')])
            ->values();

        $interval = max(1, (int) config('automation_monitoring.snapshot_interval_minutes', 5)) * 60;
        $periodEnd = $end->copy()->min(now());
        $weighted = 0;
        $covered = 0;

        foreach ($points as $i => $point) {
            $next = $points[$i + 1]['at'] ?? $periodEnd;
            $duration = max(0, $next->getTimestamp() - $point['at']->getTimestamp());
            $duration = min($duration, $interval * 3);
            $weighted += $point['pending'] * $duration;
            $covered += $duration;
        }

        $periodSeconds = max(1, $periodEnd->getTimestamp() - $start->getTimestamp());

        $series = $points->groupBy(fn ($p) => $p['at']->format('Y-m-d'))->map(fn ($g, $day) => [
            'date' => $day,
            'average' => round($g->avg('pending'), 1),
            'peak' => (int) $g->max('pending'),
            'samples' => $g->count(),
        ])->values()->all();

        return [
            'samples' => $points->count(),
            'opening' => $points->first()['pending'],
            'opening_at' => $points->first()['at'],
            'closing' => $points->last()['pending'],
            'closing_at' => $points->last()['at'],
            'peak' => (int) $points->max('pending'),
            'observed_average' => round($points->avg('pending'), 2),
            'time_weighted_average' => $covered > 0 ? round($weighted / $covered, 2) : null,
            'coverage_percent' => round(min(100, $covered / $periodSeconds * 100), 1),
            'series' => $series,
        ];
    }

    /** One row per registered scheduled task with its latest outcomes. */
    public function scheduledTasks(): array
    {
        $tasks = AutomationScheduledTask::query()
            ->where('last_seen_at', '>=', now()->subDay())
            ->orderBy('command')
            ->get();

        if ($tasks->isEmpty()) {
            return [];
        }

        $keys = $tasks->pluck('task_key');
        $latestIds = ScheduledTaskRun::query()->whereIn('task_key', $keys)->where('status', '!=', ScheduledTaskRun::STATUS_SKIPPED)
            ->groupBy('task_key')->selectRaw('task_key, MAX(id) AS id')->pluck('id', 'task_key');
        $successIds = ScheduledTaskRun::query()->whereIn('task_key', $keys)->where('status', ScheduledTaskRun::STATUS_SUCCESS)
            ->groupBy('task_key')->selectRaw('task_key, MAX(id) AS id')->pluck('id', 'task_key');
        $failureIds = ScheduledTaskRun::query()->whereIn('task_key', $keys)
            ->whereIn('status', [ScheduledTaskRun::STATUS_FAILED, ScheduledTaskRun::STATUS_UNKNOWN, ScheduledTaskRun::STATUS_MISSED, ScheduledTaskRun::STATUS_POTENTIALLY_STUCK])
            ->groupBy('task_key')->selectRaw('task_key, MAX(id) AS id')->pluck('id', 'task_key');
        $runs = ScheduledTaskRun::query()->whereIn('id', $latestIds->values()->merge($successIds->values())->merge($failureIds->values())->unique())->get()->keyBy('id');
        $openIncidents = AutomationIncident::query()->open()->where('component_type', AutomationIncident::TYPE_SCHEDULER)
            ->whereIn('component_key', $keys)->get()->groupBy('component_key');

        return $tasks->map(function (AutomationScheduledTask $task) use ($latestIds, $successIds, $failureIds, $runs, $openIncidents) {
            $latest = $runs[$latestIds[$task->task_key] ?? 0] ?? null;
            $failure = $runs[$failureIds[$task->task_key] ?? 0] ?? null;
            $incident = optional($openIncidents[$task->task_key] ?? null)->first();

            return [
                'task_key' => $task->task_key,
                'summary' => $task->summary,
                'expression' => $task->expression,
                'timezone' => $task->timezone,
                'background' => $task->run_in_background,
                'conditional' => $task->has_filters,
                'last_run' => $latest,
                'last_success' => $runs[$successIds[$task->task_key] ?? 0] ?? null,
                'last_failure' => $failure,
                'status' => $latest ? $latest->status : 'no_record',
                'open_incident' => $incident,
                'recovery' => $incident ? 'open' : ($failure ? 'recovered' : null),
                'next_due_at' => $task->next_due_at,
            ];
        })->all();
    }
}
