<?php

namespace App\Http\Controllers;

use App\Models\AutomationCircuitBreaker;
use App\Models\AutomationIncident;
use App\Models\AutomationScheduledTask;
use App\Models\AutomationWorkerHeartbeat;
use App\Models\QueueJobExecution;
use App\Models\ScheduledTaskRun;
use App\Services\Automation\AutomationFailureClassifier;
use App\Services\Automation\AutomationIncidentService;
use App\Services\Automation\AutomationReportingService;
use App\Services\Automation\ProviderCircuitBreaker;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Automation & Queue Health dashboard.
 *
 * Access (provisional, restrictive — pending business approval): Super Admin
 * and Owner only, enforced by the route middleware `role:SUPER_ADMIN`
 * (RoleMiddleware maps Owner to Super Admin). Every endpoint returns only
 * sanitized fields: no payloads, command secrets or raw exception text.
 */
class AutomationHealthController extends Controller
{
    private AutomationReportingService $reports;

    public function __construct(AutomationReportingService $reports)
    {
        $this->reports = $reports;
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);

        if (!$this->reports->available()) {
            return response()
                ->view('admin.pages.automation-health.index', ['unavailable' => true, 'filters' => $filters])
                ->header('Cache-Control', 'private, no-store');
        }

        [$start, $end] = $this->reports->periodBounds($filters['period'], $filters['date']);
        $perPage = (int) config('automation_monitoring.dashboard.per_page', 25);

        $incidents = AutomationIncident::query()
            ->when($filters['incident_status'], fn ($q, $v) => $q->where('status', $v))
            ->when($filters['component_type'], fn ($q, $v) => $q->where('component_type', $v))
            ->when($filters['error_type'], fn ($q, $v) => $q->where('error_type', $v))
            ->when($filters['automation'], fn ($q, $v) => $q->where('component_key', $v))
            ->where(fn ($q) => $q->where('status', AutomationIncident::STATUS_OPEN)
                ->orWhereBetween('last_failed_at', [$start, $end])
                ->orWhereBetween('recovered_at', [$start, $end])
                ->orWhereBetween('resolved_at', [$start, $end]))
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByDesc('last_failed_at')
            ->paginate($perPage, ['*'], 'incident_page')
            ->withQueryString();

        $executions = QueueJobExecution::query()
            ->whereBetween('started_at', [$start, $end])
            ->when($filters['queue'], fn ($q, $v) => $q->where('queue', $v))
            ->when($filters['worker'], fn ($q, $v) => $q->where('worker_key', $v))
            ->when($filters['automation'], fn ($q, $v) => $q->where('component_key', $v))
            ->when($filters['status'], fn ($q, $v) => $q->where('status', $v))
            ->when($filters['error_type'], fn ($q, $v) => $q->where('error_type', $v))
            ->orderByDesc('id')
            ->paginate($perPage, ['id', 'execution_uuid', 'job_uuid', 'job_class', 'connection', 'queue', 'attempt', 'max_attempts',
                'retry_cycle', 'is_manual_retry', 'status', 'business_status', 'started_at', 'finished_at', 'duration_ms', 'error_type', 'error_message'], 'execution_page')
            ->withQueryString();

        $runs = ScheduledTaskRun::query()
            ->where(fn ($q) => $q->whereBetween('scheduled_at', [$start, $end])->orWhereBetween('started_at', [$start, $end]))
            ->when($filters['automation'], fn ($q, $v) => $q->where('task_key', $v))
            ->when($filters['status'], fn ($q, $v) => $q->where('status', $v))
            ->when($filters['error_type'], fn ($q, $v) => $q->where('error_type', $v))
            ->when(!$filters['status'], fn ($q) => $q->where('status', '!=', ScheduledTaskRun::STATUS_SKIPPED))
            ->orderByDesc('id')
            ->paginate($perPage, ['id', 'run_uuid', 'task_key', 'command', 'task_summary', 'scheduled_at', 'started_at', 'finished_at',
                'status', 'exit_code', 'duration_ms', 'error_type', 'error_message', 'correlation'], 'run_page')
            ->withQueryString();

        $data = [
            'unavailable' => false,
            'filters' => $filters,
            'periodStart' => $start,
            'periodEnd' => $end,
            'live' => $this->reports->live(),
            'history' => $this->reports->history($start, $end, $filters),
            'backlog' => $this->reports->backlog($start, $end, $filters['queue']),
            'scheduledTasks' => $this->reports->scheduledTasks(),
            'incidents' => $incidents,
            'executions' => $executions,
            'runs' => $runs,
            'filterOptions' => $this->filterOptions(),
            'canAct' => true,
            'circuitEnforcementEnabled' => app(ProviderCircuitBreaker::class)->enabled(),
        ];

        return response()
            ->view('admin.pages.automation-health.index', $data)
            ->header('Cache-Control', 'private, no-store');
    }

    public function incident(int $incident)
    {
        $incident = AutomationIncident::query()->findOrFail($incident);
        $metadata = $incident->metadata ?? [];

        return response()->json([
            'id' => $incident->id,
            'component_type' => $incident->component_type,
            'component' => $incident->component_name ?: $incident->component_key,
            'error_type' => $incident->error_type,
            'severity' => $incident->severity,
            'status' => $incident->status,
            'first_failed_at' => optional($incident->first_failed_at)->toDateTimeString(),
            'last_failed_at' => optional($incident->last_failed_at)->toDateTimeString(),
            'failure_count' => $incident->failure_count,
            'last_error' => AutomationFailureClassifier::sanitize($incident->last_error, 2000),
            'recovered_at' => optional($incident->recovered_at)->toDateTimeString(),
            'resolved_at' => optional($incident->resolved_at)->toDateTimeString(),
            'recovery_type' => $incident->recovery_type,
            'resolution' => AutomationFailureClassifier::sanitize($incident->resolution_reason, 2000),
            'outstanding_references' => count($metadata['references'] ?? []),
            'recovered_references' => count($metadata['recovered_references'] ?? []),
            'untracked_failures' => (int) ($metadata['untracked_failures'] ?? 0),
            'recovery_evidence' => $metadata['recovery_evidence'] ?? null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function execution(int $execution)
    {
        $execution = QueueJobExecution::query()->findOrFail($execution);
        $attempts = $execution->job_uuid
            ? QueueJobExecution::query()->where('job_uuid', $execution->job_uuid)->orderBy('id')->limit(50)
                ->get(['attempt', 'retry_cycle', 'is_manual_retry', 'status', 'business_status', 'started_at', 'finished_at', 'error_type'])
            : collect([$execution]);

        return response()->json([
            'job' => class_basename($execution->job_class),
            'connection' => $execution->connection,
            'queue' => $execution->queue,
            'status' => $execution->status,
            'business_status' => $execution->business_status,
            'attempt' => $execution->attempt,
            'max_attempts' => $execution->max_attempts,
            'max_attempts_reached' => $execution->max_attempts ? $execution->attempt >= $execution->max_attempts : null,
            'error_type' => $execution->error_type,
            'error_message' => AutomationFailureClassifier::sanitize($execution->error_message),
            'detail' => AutomationFailureClassifier::sanitize(($execution->metadata ?? [])['detail'] ?? null, 300),
            'started_at' => optional($execution->started_at)->toDateTimeString(),
            'finished_at' => optional($execution->finished_at)->toDateTimeString(),
            'duration_ms' => $execution->duration_ms,
            'attempts' => $attempts->map(fn ($a) => [
                'attempt' => $a->attempt,
                'cycle' => $a->retry_cycle,
                'manual_retry' => (bool) $a->is_manual_retry,
                'status' => $a->status,
                'business_status' => $a->business_status,
                'started_at' => optional($a->started_at)->toDateTimeString(),
                'finished_at' => optional($a->finished_at)->toDateTimeString(),
                'error_type' => $a->error_type,
            ])->values(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function run(int $run)
    {
        $run = ScheduledTaskRun::query()->findOrFail($run);
        return response()->json([
            'command' => $run->task_summary ?: $run->command,
            'status' => $run->status,
            'scheduled_at' => optional($run->scheduled_at)->toDateTimeString(),
            'started_at' => optional($run->started_at)->toDateTimeString(),
            'finished_at' => optional($run->finished_at)->toDateTimeString(),
            'exit_code' => $run->exit_code,
            'duration_ms' => $run->duration_ms,
            'error_type' => $run->error_type,
            'error_message' => AutomationFailureClassifier::sanitize($run->error_message),
            'correlation' => $run->correlation,
            'skip_reason' => ($run->metadata ?? [])['skip_reason'] ?? null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function workers()
    {
        if (!$this->reports->available()) {
            return response()->json(['available' => false, 'workers' => []], 503);
        }

        $live = $this->reports->live();

        return response()->json([
            'available' => true,
            'generated_at' => now()->toDateTimeString(),
            'required_queues' => $live['required_queues'],
            'workers' => $live['workers']->map(fn ($w) => array_merge($w, [
                'last_seen_at' => optional($w['last_seen_at'])->toDateTimeString(),
                'started_at' => optional($w['started_at'])->toDateTimeString(),
            ]))->values(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function resolve(Request $request, int $incident, AutomationIncidentService $incidents)
    {
        $incident = AutomationIncident::query()->findOrFail($incident);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $resolved = $incidents->resolveManually($incident, (string) $request->user()->id, $validated['reason']);

        return back()->with($resolved ? 'success' : 'error', $resolved ? 'Incident marked as resolved.' : 'Only open incidents can be resolved.');
    }

    public function probe(Request $request, int $circuit, ProviderCircuitBreaker $breaker)
    {
        $circuit = AutomationCircuitBreaker::query()->findOrFail($circuit);

        // While enforcement is disabled provider calls are never blocked, so a
        // probe has nothing to unblock and must not change any circuit state.
        if (! $breaker->enabled()) {
            return back()->with('error', 'Circuit breaker enforcement is disabled. Provider calls are not blocked, so no probe is needed.');
        }

        $breaker->requestProbe($circuit, (string) $request->user()->id);

        return back()->with('success', 'The next provider call will be used as a single probe. The circuit closes only if it succeeds.');
    }

    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'period' => ['nullable', Rule::in(AutomationReportingService::PERIODS)],
            'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2020-01-01', 'before_or_equal:2100-12-31'],
            'queue' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'worker' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]+$/'],
            'automation' => ['nullable', 'string', 'max:191'],
            'status' => ['nullable', Rule::in(array_merge($this->executionStatuses(), $this->runStatuses()))],
            'incident_status' => ['nullable', Rule::in([AutomationIncident::STATUS_OPEN, AutomationIncident::STATUS_RECOVERED, AutomationIncident::STATUS_RESOLVED])],
            'component_type' => ['nullable', Rule::in(AutomationIncident::COMPONENT_TYPES)],
            'error_type' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_]+$/'],
            'incident_page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'execution_page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'run_page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        return [
            'period' => $validated['period'] ?? 'daily',
            'date' => $validated['date'] ?? now(config('automation_monitoring.timezone', 'Asia/Kolkata'))->toDateString(),
            'queue' => $validated['queue'] ?? null,
            'worker' => $validated['worker'] ?? null,
            'automation' => $validated['automation'] ?? null,
            'status' => $validated['status'] ?? null,
            'incident_status' => $validated['incident_status'] ?? null,
            'component_type' => $validated['component_type'] ?? null,
            'error_type' => $validated['error_type'] ?? null,
        ];
    }

    private function filterOptions(): array
    {
        return [
            'queues' => collect(config('automation_monitoring.queues', []))->flatten()->unique()->values()->all(),
            'automations' => AutomationScheduledTask::query()->where('last_seen_at', '>=', now()->subDays(7))->orderBy('summary')
                ->pluck('summary', 'task_key')
                ->union(QueueJobExecution::query()->where('created_at', '>=', now()->subDays(30))->whereNotNull('component_key')
                    ->distinct()->pluck('job_class', 'component_key')->map(fn ($c) => 'Queue: ' . class_basename($c)))
                ->all(),
            'workers' => AutomationWorkerHeartbeat::query()->where('updated_at', '>=', now()->subDays(7))->orderByDesc('last_seen_at')->limit(30)
                ->get(['worker_key', 'hostname', 'process_id', 'queue'])->mapWithKeys(fn ($w) => [$w->worker_key => $w->hostname . ' #' . $w->process_id . ' (' . $w->queue . ')'])->all(),
            'statuses' => array_values(array_unique(array_merge($this->executionStatuses(), $this->runStatuses()))),
            'error_types' => AutomationIncident::query()->distinct()->orderBy('error_type')->limit(100)->pluck('error_type')->all(),
        ];
    }

    private function executionStatuses(): array
    {
        return [QueueJobExecution::STATUS_PROCESSING, QueueJobExecution::STATUS_RETRYING, QueueJobExecution::STATUS_COMPLETED,
            QueueJobExecution::STATUS_FAILED, QueueJobExecution::STATUS_RELEASED, QueueJobExecution::STATUS_ABANDONED, QueueJobExecution::STATUS_UNKNOWN];
    }

    private function runStatuses(): array
    {
        return [ScheduledTaskRun::STATUS_RUNNING, ScheduledTaskRun::STATUS_SUCCESS, ScheduledTaskRun::STATUS_FAILED, ScheduledTaskRun::STATUS_MISSED,
            ScheduledTaskRun::STATUS_SKIPPED, ScheduledTaskRun::STATUS_UNKNOWN, ScheduledTaskRun::STATUS_POTENTIALLY_STUCK];
    }
}
