<?php

namespace App\Services\Automation;

use App\Models\AutomationIncident;
use App\Models\QueueJobExecution;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Application-level (business) outcomes.
 *
 * A queue job or command can finish technically successfully while the
 * business operation failed (for example Lead AI scoring marks the score
 * failed and returns). Business code reports outcomes here:
 *
 * - provider-scoped failures (auth, billing, rate limit, outage...) open an
 *   incident on "<operation>.provider" which recovers on the next verified
 *   successful business operation that started after the failure;
 * - item-scoped failures (invalid input/response, unknown) open an incident
 *   on "<operation>.items" referencing the affected record, which recovers
 *   only when those same records later succeed (or by manual resolution).
 *
 * When called inside a monitored queue attempt, the attempt row is also
 * tagged with the business status.
 */
class AutomationOutcomeRecorder
{
    private ?string $currentExecution = null;

    private ?array $business = null;

    public function __construct(
        private AutomationIncidentService $incidents,
        private AutomationFailureClassifier $classifier
    ) {
    }

    public function beginExecution(?string $executionUuid): void
    {
        $this->currentExecution = $executionUuid;
        $this->business = null;
    }

    /** Business outcome of the current queue attempt, then reset. */
    public function pullBusinessOutcome(): array
    {
        $business = $this->business ?? [];
        $this->currentExecution = null;
        $this->business = null;

        return $business;
    }

    public function failure(
        string $operation,
        string $name,
        Throwable $exception,
        ?string $reference = null
    ): array {
        // Monitoring must never replace the caller's exception: even the
        // classification runs inside the guard.
        $classification = ['error_type' => 'unknown', 'retryable' => null, 'severity' => 'warning', 'safe_message' => ''];

        try {
            $classification = $this->classifier->classify($exception);
            $providerScoped = in_array($classification['error_type'], AutomationFailureClassifier::PROVIDER_SCOPED, true);
            $message = $classification['safe_message'];

            if ($detail = $this->classifier->safeDetail($exception)) {
                $message .= ' ' . $detail;
            }

            $this->incidents->recordFailure(
                AutomationIncident::TYPE_APPLICATION,
                $operation . ($providerScoped ? '.provider' : '.items'),
                $classification['error_type'],
                $message,
                $classification['severity'],
                ['name' => $name . ($providerScoped ? ' — provider' : ' — records'), 'reference' => $reference]
            );

            $this->business = [
                'status' => QueueJobExecution::BUSINESS_FAILED,
                'error_type' => $classification['error_type'],
            ];
        } catch (Throwable $e) {
            app(MonitoringGuard::class)->report('outcome.failure', $e);
        }

        return $classification;
    }

    public function success(string $operation, CarbonInterface $startedAt, ?string $reference = null): void
    {
        try {
            $this->incidents->recoverComponent(
                AutomationIncident::TYPE_APPLICATION,
                $operation . '.provider',
                $startedAt,
                'business_success',
                'A later business operation completed successfully against the provider.'
            );

            if ($reference !== null) {
                $this->incidents->recoverReference(
                    AutomationIncident::TYPE_APPLICATION,
                    $operation . '.items',
                    $reference,
                    $startedAt,
                    'business_item_success',
                    'Every affected record was later processed successfully.'
                );
            }

            $this->business = ['status' => QueueJobExecution::BUSINESS_SUCCEEDED, 'error_type' => null];
        } catch (Throwable $e) {
            app(MonitoringGuard::class)->report('outcome.success', $e);
        }
    }
}
