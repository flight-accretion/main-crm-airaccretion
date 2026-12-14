<?php

namespace App\Services\Automation;

use App\Models\AutomationIncident;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Incident lifecycle: open -> (repeated failures) -> recovered | resolved.
 *
 * - One open incident per (component_type, component_key, error_type),
 *   enforced by the unique `active_fingerprint` column (NULL once closed),
 *   so concurrent failures never create duplicates.
 * - Recovery requires evidence that STARTED after the latest recorded
 *   failure. Older successes, or successes of a different component, never
 *   clear a newer failure.
 * - A failure after recovery opens a new incident (recurrence); history of
 *   the earlier incident is preserved.
 */
class AutomationIncidentService
{
    public function __construct(private MonitoringGuard $guard)
    {
    }

    public function fingerprint(string $componentType, string $componentKey, string $errorType): string
    {
        return hash('sha256', json_encode([$componentType, $componentKey, $errorType], JSON_THROW_ON_ERROR));
    }

    public function recordFailure(
        string $componentType,
        string $componentKey,
        string $errorType,
        string $safeErrorMessage,
        string $severity = AutomationIncident::SEVERITY_WARNING,
        array $options = []
    ): ?AutomationIncident {
        return $this->guard->run(['automation_incidents'], function () use (
            $componentType, $componentKey, $errorType, $safeErrorMessage, $severity, $options
        ) {
            $fingerprint = $this->fingerprint($componentType, $componentKey, $errorType);
            $occurredAt = $options['occurred_at'] ?? now();

            return DB::transaction(function () use (
                $componentType, $componentKey, $errorType, $safeErrorMessage, $severity, $options, $fingerprint, $occurredAt
            ) {
                $now = now();

                DB::table('automation_incidents')->insertOrIgnore([
                    'incident_uuid' => (string) Str::uuid(),
                    'component_type' => $componentType,
                    'component_key' => Str::limit($componentKey, 191, ''),
                    'component_name' => isset($options['name']) ? Str::limit($options['name'], 255, '') : null,
                    'error_type' => Str::limit($errorType, 100, ''),
                    'fingerprint' => $fingerprint,
                    'active_fingerprint' => $fingerprint,
                    'status' => AutomationIncident::STATUS_OPEN,
                    'severity' => $severity,
                    'first_failed_at' => $occurredAt,
                    'last_failed_at' => $occurredAt,
                    'failure_count' => 0,
                    'last_error' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $incident = AutomationIncident::query()
                    ->where('active_fingerprint', $fingerprint)
                    ->lockForUpdate()
                    ->firstOrFail();

                $metadata = $incident->metadata ?? [];

                if (!empty($options['reference'])) {
                    $refs = array_values(array_unique(array_merge($metadata['references'] ?? [], [(string) $options['reference']])));
                    if (count($refs) > 50) {
                        $metadata['untracked_failures'] = ($metadata['untracked_failures'] ?? 0) + count($refs) - 50;
                        $refs = array_slice($refs, -50);
                    }
                    $metadata['references'] = $refs;
                } else {
                    $metadata['untracked_failures'] = ($metadata['untracked_failures'] ?? 0) + 1;
                }

                foreach (($options['metadata'] ?? []) as $key => $value) {
                    $metadata[$key] = $value;
                }

                $incident->forceFill([
                    'last_failed_at' => $incident->last_failed_at && $incident->last_failed_at->gt($occurredAt)
                        ? $incident->last_failed_at
                        : $occurredAt,
                    'failure_count' => $incident->failure_count + 1,
                    'last_error' => Str::limit((string) AutomationFailureClassifier::sanitize($safeErrorMessage, 2000), 2000, ''),
                    'severity' => $incident->severity === AutomationIncident::SEVERITY_CRITICAL
                        ? AutomationIncident::SEVERITY_CRITICAL
                        : $severity,
                    'component_name' => $incident->component_name
                        ?: (isset($options['name']) ? Str::limit($options['name'], 255, '') : null),
                    'metadata' => $metadata ?: null,
                ])->save();

                return $incident->fresh();
            }, 3);
        }, null, 'incident.failure');
    }

    /**
     * Recover open incidents of one component using evidence that started at
     * $evidenceStartedAt. Only incidents whose latest failure is strictly
     * older than the evidence are recovered.
     *
     * @param  string[]|null  $errorTypes  limit recovery to these categories
     */
    public function recoverComponent(
        string $componentType,
        string $componentKey,
        CarbonInterface $evidenceStartedAt,
        string $recoveryType,
        string $safeRecoveryReason,
        ?array $errorTypes = null,
        array $evidence = []
    ): int {
        return (int) $this->guard->run(['automation_incidents'], function () use (
            $componentType, $componentKey, $evidenceStartedAt, $recoveryType, $safeRecoveryReason, $errorTypes, $evidence
        ) {
            // Cheap pre-check keeps the hot success path to one indexed read.
            $candidates = AutomationIncident::query()
                ->where('component_type', $componentType)
                ->where('component_key', $componentKey)
                ->where('status', AutomationIncident::STATUS_OPEN)
                ->when($errorTypes !== null, fn ($q) => $q->whereIn('error_type', $errorTypes))
                ->pluck('id');

            if ($candidates->isEmpty()) {
                return 0;
            }

            return DB::transaction(function () use ($candidates, $evidenceStartedAt, $recoveryType, $safeRecoveryReason, $evidence) {
                $count = 0;

                $incidents = AutomationIncident::query()
                    ->whereIn('id', $candidates)
                    ->where('status', AutomationIncident::STATUS_OPEN)
                    ->lockForUpdate()
                    ->get();

                foreach ($incidents as $incident) {
                    if (!$incident->last_failed_at || !$incident->last_failed_at->lt($evidenceStartedAt)) {
                        continue;
                    }

                    $metadata = $incident->metadata ?? [];
                    $metadata['recovery_evidence'] = array_merge([
                        'evidence_started_at' => $evidenceStartedAt->toIso8601String(),
                    ], $evidence);

                    $incident->forceFill([
                        'status' => AutomationIncident::STATUS_RECOVERED,
                        'active_fingerprint' => null,
                        'recovered_at' => now(),
                        'recovery_type' => Str::limit($recoveryType, 50, ''),
                        'resolution_reason' => Str::limit($safeRecoveryReason, 2000, ''),
                        'metadata' => $metadata,
                    ])->save();

                    $count++;
                }

                return $count;
            }, 3);
        }, 0, 'incident.recover');
    }

    /**
     * Reference-scoped recovery: the incident records the identifiers of the
     * failed items (job uuid, score id). A success of one of those exact
     * items removes it from the outstanding list; the incident is recovered
     * only when every referenced failure has a later verified success and no
     * failures went untracked (more than 50 references).
     */
    public function recoverReference(
        string $componentType,
        string $componentKey,
        string $reference,
        CarbonInterface $evidenceStartedAt,
        string $recoveryType,
        string $safeRecoveryReason
    ): int {
        return (int) $this->guard->run(['automation_incidents'], function () use (
            $componentType, $componentKey, $reference, $evidenceStartedAt, $recoveryType, $safeRecoveryReason
        ) {
            $candidates = AutomationIncident::query()
                ->where('component_type', $componentType)
                ->where('component_key', $componentKey)
                ->where('status', AutomationIncident::STATUS_OPEN)
                ->pluck('id');

            if ($candidates->isEmpty()) {
                return 0;
            }

            return DB::transaction(function () use ($candidates, $reference, $evidenceStartedAt, $recoveryType, $safeRecoveryReason) {
                $count = 0;

                foreach (AutomationIncident::query()->whereIn('id', $candidates)->lockForUpdate()->get() as $incident) {
                    $metadata = $incident->metadata ?? [];
                    $outstanding = $metadata['references'] ?? [];

                    if (!in_array($reference, $outstanding, true) || !$incident->last_failed_at || !$incident->last_failed_at->lt($evidenceStartedAt)) {
                        continue;
                    }

                    $metadata['references'] = array_values(array_diff($outstanding, [$reference]));
                    $recovered = $metadata['recovered_references'] ?? [];
                    $recovered[] = $reference;
                    $metadata['recovered_references'] = array_slice($recovered, -50);

                    $complete = empty($metadata['references'])
                        && (int) ($metadata['untracked_failures'] ?? 0) === 0;

                    $attributes = ['metadata' => $metadata];

                    if ($complete) {
                        $metadata['recovery_evidence'] = [
                            'evidence_started_at' => $evidenceStartedAt->toIso8601String(),
                            'reference' => $reference,
                        ];
                        $attributes = [
                            'metadata' => $metadata,
                            'status' => AutomationIncident::STATUS_RECOVERED,
                            'active_fingerprint' => null,
                            'recovered_at' => now(),
                            'recovery_type' => Str::limit($recoveryType, 50, ''),
                            'resolution_reason' => Str::limit($safeRecoveryReason, 2000, ''),
                        ];
                        $count++;
                    }

                    $incident->forceFill($attributes)->save();
                }

                return $count;
            }, 3);
        }, 0, 'incident.recover_reference');
    }

    /** Authorized manual resolution; keeps full history and records who resolved it. */
    public function resolveManually(AutomationIncident $incident, string $userId, string $reason): bool
    {
        return DB::transaction(function () use ($incident, $userId, $reason) {
            $locked = AutomationIncident::query()->whereKey($incident->id)->lockForUpdate()->first();

            if (!$locked || $locked->status !== AutomationIncident::STATUS_OPEN) {
                return false;
            }

            $locked->forceFill([
                'status' => AutomationIncident::STATUS_RESOLVED,
                'active_fingerprint' => null,
                'resolved_at' => now(),
                'resolved_by' => $userId,
                'recovery_type' => 'manual_resolution',
                'resolution_reason' => Str::limit(AutomationFailureClassifier::sanitize($reason, 2000) ?? 'Resolved manually.', 2000, ''),
            ])->save();

            return true;
        }, 3);
    }
}
