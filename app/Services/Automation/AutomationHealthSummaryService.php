<?php

namespace App\Services\Automation;

use App\Models\AutomationIncident;
use App\Models\AutomationWorkerHeartbeat;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Current Automation & Queue Health summary for the Owner Dashboard card.
 *
 * Adds no calculation of its own: every number comes from
 * AutomationReportingService (the read model behind the Automation Health
 * dashboard). Live values use live(); "today" values use history() for the
 * same daily period the Automation Health dashboard opens with, so both
 * screens show identical figures.
 *
 * The summary is always current health. It never takes the Owner
 * Dashboard's financial period. Missing data is null (shown as unavailable),
 * never zero. Any failure degrades to an "error" state instead of a 500, and
 * nothing here calls an external provider.
 */
class AutomationHealthSummaryService
{
    public const ISSUE_LIMIT = 5;

    /**
     * Suggested first check per stored failure category. Keys are the
     * AutomationFailureClassifier categories and the reconciliation error
     * types; categories without an entry show no suggestion.
     */
    private const SUGGESTED_CHECKS = [
        AutomationFailureClassifier::BILLING => 'Check the AI provider account billing or credit balance.',
        AutomationFailureClassifier::AUTHENTICATION => 'Check the provider API key configured for this automation.',
        AutomationFailureClassifier::PERMISSION => 'Check the provider account permissions for the configured model.',
        AutomationFailureClassifier::RESOURCE_NOT_FOUND => 'Check the configured model or resource name.',
        AutomationFailureClassifier::RATE_LIMIT => 'Provider rate limit reached. Check usage limits if it persists.',
        AutomationFailureClassifier::PROVIDER_UNAVAILABLE => 'Provider outage. Check the provider status if it persists.',
        AutomationFailureClassifier::CONNECTION => 'Network connection to the provider failed. Check connectivity if it persists.',
        AutomationFailureClassifier::TIMEOUT => 'The call timed out. Check the provider status or job duration.',
        AutomationFailureClassifier::CIRCUIT_OPEN => 'Provider calls are paused by the circuit breaker. Review the provider incident.',
        AutomationFailureClassifier::CONFIGURATION => 'Check the configuration of this automation.',
        AutomationFailureClassifier::INVALID_INPUT => 'Review the affected records in Automation Health.',
        AutomationFailureClassifier::INVALID_RESPONSE => 'Review the affected records in Automation Health.',
        AutomationFailureClassifier::MAX_ATTEMPTS => 'Review the failed job in Automation Health before any manual retry.',
        'worker_unavailable' => 'Check that the queue worker process for this queue is running.',
        'worker_terminated' => 'A worker stopped during a job. Check the worker process and the job outcome.',
        'missed_execution' => 'Check that the Laravel scheduler (schedule:run) is running.',
        'potentially_stuck' => 'Check whether the scheduled command is still running.',
        'snapshot_stale' => 'Check that the queue snapshot task is running.',
    ];

    private AutomationReportingService $reports;

    public function __construct(AutomationReportingService $reports)
    {
        $this->reports = $reports;
    }

    public function current(): array
    {
        try {
            if (!$this->reports->available()) {
                return self::unavailable('not_migrated');
            }

            return $this->build();
        } catch (Throwable $e) {
            Log::warning('crm.owner_dashboard.automation_health_unavailable', ['exception_type' => get_class($e)]);

            return self::unavailable('error');
        }
    }

    public static function suggestedCheck(?string $errorType): ?string
    {
        return self::SUGGESTED_CHECKS[$errorType] ?? null;
    }

    private function build(): array
    {
        $live = $this->reports->live();
        [$start, $end] = $this->reports->periodBounds('daily', null);
        $history = $this->reports->history($start, $end);
        $workersMonitored = AutomationWorkerHeartbeat::query()->exists();

        $openIncidents = $live['open_incidents']['critical'] + $live['open_incidents']['warning'];
        $initialized = $live['overall'] !== 'unknown';
        // Before monitoring has produced data, "no incident" is not evidence of
        // health: zero counts are reported as unavailable. Real incidents show.
        $incidentCount = fn (int $value) => ($initialized || $openIncidents > 0) ? $value : null;

        return [
            'state' => $initialized ? 'available' : 'not_initialized',
            'overall' => $live['overall'],
            'queues' => [
                'pending' => $live['totals']['pending'],
                'running' => $live['totals']['processing'],
                'retrying' => $live['totals']['retrying'],
                'failed' => $live['totals']['failed_retained'],
            ],
            'queues_stale' => $live['snapshot_stale'],
            'workers' => [
                'default' => $this->workerStatus($live['required_queues'], 'default', $workersMonitored),
                'google_chat' => $this->workerStatus($live['required_queues'], 'google-chat', $workersMonitored),
            ],
            'scheduler' => [
                'status' => $live['scheduler']['heartbeat_at'] === null
                    ? 'unavailable'
                    : ($live['scheduler']['stale'] ? 'stale' : 'running'),
                'heartbeat_at' => $live['scheduler']['heartbeat_at'],
            ],
            'incidents' => [
                'open' => $incidentCount($openIncidents),
                'critical' => $incidentCount($live['open_incidents']['critical']),
                'warning' => $incidentCount($live['open_incidents']['warning']),
                'business_open' => $incidentCount(AutomationIncident::query()->open()
                    ->where('component_type', AutomationIncident::TYPE_APPLICATION)->count()),
                'business_failures_today' => $history['queue']['business_failures'],
                'recovered_today' => $history['has_data'] ? $history['incidents_recovered'] : null,
            ],
            'issues' => $openIncidents > 0 ? $this->activeIssues() : [],
            'latest_update_at' => $live['latest_snapshot_at'],
            'generated_at' => $live['generated_at'],
        ];
    }

    /**
     * Worker coverage for one required queue, read from the same
     * required_queues rows the Automation Health dashboard shows.
     */
    private function workerStatus(array $requiredQueues, string $queue, bool $workersMonitored): array
    {
        $row = collect($requiredQueues)->firstWhere('queue', $queue);

        if ($row === null || !$workersMonitored) {
            return ['status' => 'unavailable', 'workers' => null];
        }

        return ['status' => $row['available'] ? 'running' : 'no_worker', 'workers' => (int) $row['workers']];
    }

    private function activeIssues(): array
    {
        return AutomationIncident::query()
            ->open()
            ->orderByRaw("CASE WHEN severity = 'critical' THEN 0 ELSE 1 END")
            ->orderByDesc('last_failed_at')
            ->limit(self::ISSUE_LIMIT)
            ->get(['id', 'component_type', 'component_key', 'component_name', 'error_type', 'severity', 'failure_count', 'last_failed_at'])
            ->map(fn (AutomationIncident $incident) => [
                'id' => $incident->id,
                'component_type' => $incident->component_type,
                'component' => $incident->component_name ?: $incident->component_key,
                'error_type' => $incident->error_type,
                'severity' => $incident->severity,
                'failure_count' => $incident->failure_count,
                'last_failed_at' => $incident->last_failed_at,
                'suggested_check' => self::suggestedCheck($incident->error_type),
            ])
            ->all();
    }

    public static function unavailable(string $state): array
    {
        return [
            'state' => $state,
            'overall' => 'unknown',
            'queues' => ['pending' => null, 'running' => null, 'retrying' => null, 'failed' => null],
            'queues_stale' => true,
            'workers' => [
                'default' => ['status' => 'unavailable', 'workers' => null],
                'google_chat' => ['status' => 'unavailable', 'workers' => null],
            ],
            'scheduler' => ['status' => 'unavailable', 'heartbeat_at' => null],
            'incidents' => [
                'open' => null, 'critical' => null, 'warning' => null,
                'business_open' => null, 'business_failures_today' => null, 'recovered_today' => null,
            ],
            'issues' => [],
            'latest_update_at' => null,
            'generated_at' => now(),
        ];
    }
}
