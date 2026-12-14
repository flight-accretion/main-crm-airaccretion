<?php

namespace App\Services\Automation;

use App\Exceptions\AiProviderCircuitOpenException;
use App\Exceptions\AiProviderException;
use App\Models\AutomationCircuitBreaker;
use App\Models\AutomationIncident;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Persistent circuit breaker (automation_circuit_breakers), shared by every
 * web, scheduler and worker process and surviving restarts.
 *
 * closed    - calls pass; provider-scoped failures are counted.
 * open      - calls fail fast with AiProviderCircuitOpenException; NO request
 *             is sent. Opens after N consecutive provider-scoped failures
 *             (permanent categories: 2, transient: 5).
 * half_open - exactly one process holds the probe (atomic conditional
 *             UPDATE); the real next call is the probe. Success closes the
 *             circuit and records recovery; failure re-opens it.
 *
 * A probe is allowed when the open window expired, when the provider
 * configuration fingerprint changed (verified configuration change), or
 * after an authorized operator requests a probe. Item-level failures
 * (invalid input/response) never open a circuit.
 */
class ProviderCircuitBreaker
{
    public function __construct(
        private MonitoringGuard $guard,
        private AutomationFailureClassifier $classifier,
        private AutomationIncidentService $incidents
    ) {
    }

    public function scope(string $provider, string $operation, string $resourceId, string $label, ?string $configFingerprint): array
    {
        return [
            'key' => hash('sha256', implode('|', [$provider, $operation, $resourceId])),
            'provider' => Str::limit($provider, 50, ''),
            'operation' => Str::limit($operation, 100, ''),
            'label' => Str::limit($label, 255, ''),
            'fingerprint' => $configFingerprint,
        ];
    }

    /**
     * Whether circuit ENFORCEMENT is on (calls may be blocked). Off by
     * default; only an explicit true config value turns it on. Observation
     * of provider failures (observeFailure/observeSuccess) does not depend
     * on this.
     */
    public function enabled(): bool
    {
        return config('automation_monitoring.circuit_breaker.enabled', false) === true
            && $this->guard->enabled()
            && $this->guard->tableAvailable('automation_circuit_breakers');
    }

    /**
     * Observational only: record a provider-scoped failure as a monitoring
     * incident. Never blocks, retries or changes the call's outcome.
     */
    public function observeFailure(array $scope, Throwable $exception): void
    {
        if ($exception instanceof AiProviderCircuitOpenException || !$this->guard->enabled()) {
            return;
        }

        $this->guard->run(['automation_incidents'], function () use ($scope, $exception) {
            $classification = $this->classifier->classify($exception);
            $category = $classification['error_type'];

            if (!in_array($category, AutomationFailureClassifier::PROVIDER_SCOPED, true)) {
                return; // item-level problem: not a provider health signal
            }

            $this->incidents->recordFailure(
                AutomationIncident::TYPE_PROVIDER,
                'provider:' . $scope['key'],
                $category,
                'Provider call failed: ' . $classification['safe_message'],
                in_array($category, AutomationFailureClassifier::PERMANENT, true) ? AutomationIncident::SEVERITY_CRITICAL : AutomationIncident::SEVERITY_WARNING,
                ['name' => 'Provider ' . $scope['label'], 'occurred_at' => now()]
            );
        }, null, 'provider.observe.failure');
    }

    /**
     * Observational only: a call that STARTED after a recorded failure and
     * succeeded is evidence of recovery for that provider scope.
     */
    public function observeSuccess(array $scope, CarbonInterface $callStartedAt): void
    {
        if (!$this->guard->enabled()) {
            return;
        }

        $this->incidents->recoverComponent(
            AutomationIncident::TYPE_PROVIDER,
            'provider:' . $scope['key'],
            $callStartedAt,
            'provider_call_success',
            'A provider call made after the failure completed successfully.'
        );
    }

    /**
     * Returns a probe token when this call is the half-open probe, null for
     * a normal call, and throws when the provider must not be called.
     */
    public function beforeCall(array $scope): ?string
    {
        if (!$this->enabled()) {
            return null;
        }

        try {
            $row = AutomationCircuitBreaker::query()->where('scope_key', $scope['key'])->first();
        } catch (Throwable $e) {
            $this->guard->report('circuit.read', $e);

            return null;
        }

        if (!$row || $row->state === AutomationCircuitBreaker::STATE_CLOSED) {
            return null;
        }

        $now = now();
        $configChanged = $scope['fingerprint'] && $row->config_fingerprint && $scope['fingerprint'] !== $row->config_fingerprint;
        $probeTimeout = (int) config('automation_monitoring.circuit_breaker.probe_timeout_seconds', 180);

        $mayProbe = $row->state === AutomationCircuitBreaker::STATE_OPEN
            ? ($configChanged || !$row->open_until || $row->open_until->lte($now))
            : (!$row->probe_started_at || $row->probe_started_at->lte($now->copy()->subSeconds($probeTimeout)) || $configChanged);

        if ($mayProbe && ($token = $this->claimProbe($row, $probeTimeout))) {
            return $token;
        }

        throw new AiProviderCircuitOpenException(
            (string) $row->failure_category,
            !in_array($row->failure_category, AutomationFailureClassifier::PERMANENT, true),
            optional($row->open_until)->toIso8601String()
        );
    }

    public function afterSuccess(array $scope, CarbonInterface $callStartedAt, ?string $probeToken): void
    {
        if (!$this->enabled()) {
            return;
        }

        $this->guard->run(['automation_circuit_breakers'], function () use ($scope, $callStartedAt, $probeToken) {
            $row = AutomationCircuitBreaker::query()->where('scope_key', $scope['key'])->first();

            if (!$row) {
                return;
            }

            if ($row->state === AutomationCircuitBreaker::STATE_CLOSED && $row->consecutive_failures === 0) {
                // Hot path: nothing to change; avoid a write per call.
                if (!$row->last_success_at || $row->last_success_at->lt(now()->subMinutes(5))) {
                    $row->forceFill(['last_success_at' => now()])->save();
                }

                return;
            }

            $wasOpen = $row->state !== AutomationCircuitBreaker::STATE_CLOSED;

            DB::transaction(function () use ($row, $scope, $probeToken, $wasOpen) {
                $locked = AutomationCircuitBreaker::query()->whereKey($row->id)->lockForUpdate()->first();

                // A success of a normal call while another process holds the
                // probe still proves recovery for this scope.
                $locked->forceFill([
                    'state' => AutomationCircuitBreaker::STATE_CLOSED,
                    'consecutive_failures' => 0,
                    'last_success_at' => now(),
                    'probe_token' => null,
                    'probe_started_at' => null,
                    'open_until' => null,
                    'config_fingerprint' => $scope['fingerprint'] ?? $locked->config_fingerprint,
                    'metadata' => array_merge($locked->metadata ?? [], ['reopen_count' => 0], [
                        'last_recovery' => ['at' => now()->toIso8601String(), 'via' => $probeToken ? 'probe' : 'call', 'was_open' => $wasOpen],
                    ]),
                ])->save();
            }, 3);

            $this->incidents->recoverComponent(
                AutomationIncident::TYPE_PROVIDER,
                'circuit:' . $scope['key'],
                $callStartedAt,
                $probeToken ? 'provider_probe_success' : 'provider_call_success',
                'A provider call made after the failure completed successfully.'
            );
        }, null, 'circuit.success');
    }

    public function afterFailure(array $scope, Throwable $exception, ?string $probeToken): void
    {
        if (!$this->enabled() || $exception instanceof AiProviderCircuitOpenException) {
            return;
        }

        $classification = $this->classifier->classify($exception);
        $category = $classification['error_type'];

        if (!in_array($category, AutomationFailureClassifier::PROVIDER_SCOPED, true)) {
            // Item-level problem: say nothing about provider health, but
            // release a held probe so another call can verify the provider.
            if ($probeToken) {
                $this->releaseProbe($scope['key'], $probeToken);
            }

            return;
        }

        $this->guard->run(['automation_circuit_breakers'], function () use ($scope, $exception, $probeToken, $category, $classification) {
            $now = now();

            DB::table('automation_circuit_breakers')->insertOrIgnore([
                'scope_key' => $scope['key'],
                'provider' => $scope['provider'],
                'operation' => $scope['operation'],
                'scope_label' => $scope['label'],
                'state' => AutomationCircuitBreaker::STATE_CLOSED,
                'consecutive_failures' => 0,
                'config_fingerprint' => $scope['fingerprint'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $opened = DB::transaction(function () use ($scope, $exception, $probeToken, $category, $now) {
                $row = AutomationCircuitBreaker::query()->where('scope_key', $scope['key'])->lockForUpdate()->firstOrFail();
                $permanent = in_array($category, AutomationFailureClassifier::PERMANENT, true);
                $failures = $row->consecutive_failures + 1;
                $threshold = $permanent
                    ? (int) config('automation_monitoring.circuit_breaker.permanent_failure_threshold', 2)
                    : (int) config('automation_monitoring.circuit_breaker.transient_failure_threshold', 5);

                $isProbe = $probeToken && $row->probe_token === $probeToken;
                $shouldOpen = $isProbe
                    || $row->state === AutomationCircuitBreaker::STATE_OPEN
                    || $failures >= max(1, $threshold);

                $row->forceFill([
                    'consecutive_failures' => $failures,
                    'failure_category' => $category,
                    'last_failure_at' => $now,
                    'last_error' => AutomationFailureClassifier::sanitize($exception->getMessage(), 500),
                    'config_fingerprint' => $scope['fingerprint'] ?? $row->config_fingerprint,
                    'probe_token' => $isProbe ? null : $row->probe_token,
                    'probe_started_at' => $isProbe ? null : $row->probe_started_at,
                    'metadata' => array_merge($row->metadata ?? [], $isProbe
                        ? ['reopen_count' => (int) (($row->metadata ?? [])['reopen_count'] ?? 0) + 1]
                        : []),
                ]);

                // Computed after the reopen count is updated, so a failed probe backs off.
                $openSeconds = $this->openSeconds($category, $exception, $row);
                $newlyOpened = false;

                if ($shouldOpen &&$row->state !== AutomationCircuitBreaker::STATE_OPEN) {
                    $newlyOpened = true;
                }

                if ($shouldOpen) {
                    $row->forceFill([
                        'state' => AutomationCircuitBreaker::STATE_OPEN,
                        'opened_at' => $row->state === AutomationCircuitBreaker::STATE_OPEN ? $row->opened_at : $now,
                        'open_until' => $now->copy()->addSeconds($openSeconds),
                    ]);
                }

                $row->save();

                return $newlyOpened || $shouldOpen;
            }, 3);

            if ($opened) {
                $this->incidents->recordFailure(
                    AutomationIncident::TYPE_PROVIDER,
                    'circuit:' . $scope['key'],
                    $category,
                    'Circuit open: ' . $classification['safe_message'] . ' Calls are blocked until a probe or verified configuration change succeeds.',
                    in_array($category, AutomationFailureClassifier::PERMANENT, true) ? AutomationIncident::SEVERITY_CRITICAL : AutomationIncident::SEVERITY_WARNING,
                    ['name' => 'Provider ' . $scope['label'], 'occurred_at' => $now]
                );
            }
        }, null, 'circuit.failure');
    }

    /** Authorized operator action: allow one probe now. Never closes the circuit by itself. */
    public function requestProbe(AutomationCircuitBreaker $row, string $userId): void
    {
        DB::transaction(function () use ($row, $userId) {
            $locked = AutomationCircuitBreaker::query()->whereKey($row->id)->lockForUpdate()->first();

            if (!$locked || $locked->state === AutomationCircuitBreaker::STATE_CLOSED) {
                return;
            }

            $locked->forceFill([
                'state' => AutomationCircuitBreaker::STATE_OPEN,
                'open_until' => now(),
                'probe_token' => null,
                'probe_started_at' => null,
                'metadata' => array_merge($locked->metadata ?? [], [
                    'probe_requested' => ['by' => $userId, 'at' => now()->toIso8601String()],
                ]),
            ])->save();
        }, 3);
    }

    private function claimProbe(AutomationCircuitBreaker $row, int $probeTimeout): ?string
    {
        try {
            $token = (string) Str::uuid();
            $now = now();

            $claimed = DB::table('automation_circuit_breakers')
                ->where('id', $row->id)
                ->where(function ($query) use ($now, $probeTimeout) {
                    $query->where('state', AutomationCircuitBreaker::STATE_OPEN)
                        ->orWhere(function ($q) use ($now, $probeTimeout) {
                            $q->where('state', AutomationCircuitBreaker::STATE_HALF_OPEN)
                                ->where(function ($q2) use ($now, $probeTimeout) {
                                    $q2->whereNull('probe_started_at')
                                        ->orWhere('probe_started_at', '<=', $now->copy()->subSeconds($probeTimeout));
                                });
                        });
                })
                ->update([
                    'state' => AutomationCircuitBreaker::STATE_HALF_OPEN,
                    'probe_token' => $token,
                    'probe_started_at' => $now,
                    'updated_at' => $now,
                ]);

            return $claimed === 1 ? $token : null;
        } catch (Throwable $e) {
            $this->guard->report('circuit.claim', $e);

            return null;
        }
    }

    private function releaseProbe(string $scopeKey, string $token): void
    {
        $this->guard->run(['automation_circuit_breakers'], function () use ($scopeKey, $token) {
            DB::table('automation_circuit_breakers')
                ->where('scope_key', $scopeKey)
                ->where('probe_token', $token)
                ->update(['state' => AutomationCircuitBreaker::STATE_OPEN, 'probe_token' => null, 'probe_started_at' => null, 'open_until' => now(), 'updated_at' => now()]);
        }, null, 'circuit.release');
    }

    private function openSeconds(string $category, Throwable $exception, AutomationCircuitBreaker $row): int
    {
        $configured = (int) (config('automation_monitoring.circuit_breaker.open_seconds.' . $category) ?? 120);

        // Honour provider retry hints ("Please retry in 32.5s", Retry-After).
        if ($category === AutomationFailureClassifier::RATE_LIMIT && $exception instanceof AiProviderException) {
            if (preg_match('/retry (?:in|after) (\d+(?:\.\d+)?)\s*s/i', $exception->getMessage(), $m)) {
                return max(1, min(3600, (int) ceil((float) $m[1])));
            }
        }

        // Re-opening after failed probes backs off up to 4x.
        $reopenings = (int) (($row->metadata ?? [])['reopen_count'] ?? 0);

        return $configured * min(4, 1 + $reopenings);
    }
}
