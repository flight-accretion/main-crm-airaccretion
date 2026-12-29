<?php

namespace App\Services\Rides;

use App\Models\CustomerRefundSettlement;
use App\Models\LeadFollowup;
use App\Models\LeadRefund;
use Illuminate\Support\Facades\Schema;

/**
 * Financial guard for LEGACY customer refunds (lead_refunds rows that are not
 * linked to a two-step CustomerRefundSettlement): Refund Queue store /
 * mark-as-done and Ride Status save-refund. Callers hold the lead row lock.
 *
 * A legacy refund is a single amount (one payment by construction). It may
 * never exceed the CURRENT authorized refundable cash:
 * - current effective approved customer cash (reversed payments excluded,
 *   CustomerRefundWorkflowService::approvedPaidForFollowups);
 * - minus other COMPLETED legacy refunds of the same booking.
 * The stored Original Amount must not exceed current cash: when it does, cash
 * fell after the assessment (e.g. a customer payment reversal), so the
 * assessment is stale and must be re-saved by Operations before payment.
 *
 * It never treats a legacy refund_amount as proof of disbursement; only
 * completed (status 2) legacy refunds count as already refunded cash, the
 * same basis the Accounts cash view uses.
 */
class LegacyCustomerRefundGuard
{
    private CustomerRefundWorkflowService $workflow;

    public function __construct(CustomerRefundWorkflowService $workflow)
    {
        $this->workflow = $workflow;
    }

    /** Current effective approved customer cash of the booking, in cents. */
    public function currentPaidCents(string $leadId): int
    {
        return $this->workflow->approvedPaidForFollowups(
            LeadFollowup::where('lead_id', $leadId)->pluck('id')
        );
    }

    /** Completed legacy refunds of the booking other than $exceptRefundId, in cents. */
    public function otherCompletedCents(string $leadId, ?string $exceptRefundId): int
    {
        $query = LeadRefund::query()
            ->whereIn('lead_followup_id', LeadFollowup::where('lead_id', $leadId)->select('id'))
            ->where('status', 2);
        if ($exceptRefundId) {
            $query->where('id', '!=', $exceptRefundId);
        }
        if (Schema::hasTable('customer_refund_settlements')) {
            $query->whereNotIn('id', CustomerRefundSettlement::query()->select('lead_refund_id'));
        }

        return $query->get(['refund_amount'])->sum(fn ($refund) => CustomerRefundWorkflowService::cents($refund->refund_amount));
    }

    /**
     * An Exceptional Dashboard refund returns an OVERPAYMENT on a booking that
     * was not cancelled, so its follow-up is not a cancelled one
     * (ExceptionalController::createRefundNote is the only path that does this).
     */
    public function isExceptional(LeadRefund $refund): bool
    {
        $status = $refund->leadFollowup?->status;

        return $status !== null && (int) $status !== LeadFollowup::STATUS_CANCELLED;
    }

    /**
     * Highest amount an exceptional refund may carry now, in cents. Same rule
     * as ExceptionalController::createRefundNote (approved cash of the booking
     * minus the booking value), less refunds already completed.
     */
    public function exceptionalCapCents(string $leadId, LeadRefund $refund): int
    {
        return max(0, $this->currentPaidCents($leadId)
            - CustomerRefundWorkflowService::cents($refund->leadFollowup?->total_amount)
            - $this->otherCompletedCents($leadId, $refund->id));
    }

    private function exceptionalError(string $leadId, LeadRefund $refund, int $amount): ?string
    {
        $cap = $this->exceptionalCapCents($leadId, $refund);

        return $amount > $cap
            ? sprintf('Refund amount (Rs.%s) exceeds the approved excess payment (Rs.%s).', $this->money($amount), $this->money($cap))
            : null;
    }

    /**
     * Everything that prevents a legacy refund from being marked done, or null
     * when it is ready. Used by both the Refund Queue button and the
     * mark-as-done endpoint so they always agree.
     *
     * @return array{message: string, code: int}|null
     */
    public function completionBlock(string $leadId, LeadRefund $refund, bool $rideCompleted): ?array
    {
        if ((int) $refund->status === 2) {
            return ['message' => 'This customer refund is already completed.', 'code' => 409];
        }
        if ((int) $refund->status === 3) {
            return ['message' => 'This customer refund was cancelled.', 'code' => 409];
        }

        $exceptional = $this->isExceptional($refund);
        if ($exceptional && Schema::hasTable('customer_refund_settlements')
            && CustomerRefundSettlement::where('lead_id', $leadId)->exists()) {
            return ['message' => 'This booking now has a cancellation refund in Ride Status. The excess payment refund cannot also be paid.', 'code' => 409];
        }

        // After the ride is completed only an explicitly approved refund can close.
        if ($rideCompleted && !\App\Support\RefundApproval::available('lead_refunds')) {
            return ['message' => 'The ride is completed and refund approval tracking is not available.', 'code' => 409];
        }
        if ($reason = \App\Support\RefundApproval::blockReason($refund, $rideCompleted)) {
            return ['message' => $reason, 'code' => $rideCompleted ? 409 : 422];
        }

        $error = $this->completionError($leadId, $refund);
        if ($error) {
            return ['message' => $error, 'code' => 422];
        }

        $missing = [];
        foreach (['refund_amount' => 'amount', 'refund_reason' => 'reason', 'refund_type' => 'type', 'refund_date' => 'date'] as $field => $label) {
            if ($refund->{$field} === null || $refund->{$field} === '') {
                $missing[] = $label;
            }
        }
        if ((float) $refund->refund_amount > 0 && empty($refund->refund_proof)) {
            $missing[] = 'proof';
        }

        return $missing
            ? ['message' => 'Refund '.implode(', ', $missing).' required before marking done.', 'code' => 422]
            : null;
    }

    /**
     * Validate a legacy save. Returns an error message, or null when allowed.
     */
    public function saveError(string $leadId, ?LeadRefund $refund, $originalAmount, $refundAmount): ?string
    {
        $current = $this->currentPaidCents($leadId);
        $original = CustomerRefundWorkflowService::cents($originalAmount);
        $amount = CustomerRefundWorkflowService::cents($refundAmount);

        if ($original > $current) {
            return sprintf(
                'Original amount (Rs.%s) cannot exceed current approved customer payments (Rs.%s).',
                $this->money($original), $this->money($current)
            );
        }

        return $this->amountError($leadId, $refund, $amount, $current);
    }

    /**
     * Validate legacy completion (mark as done). Returns an error message, or null.
     */
    public function completionError(string $leadId, LeadRefund $refund): ?string
    {
        if ((int) $refund->status === 2) {
            return 'This customer refund is already completed.';
        }

        $current = $this->currentPaidCents($leadId);
        if ($refund->original_amount !== null
            && CustomerRefundWorkflowService::cents($refund->original_amount) > $current) {
            return sprintf(
                'Approved customer payments changed after this refund was assessed (assessed on Rs.%s, now Rs.%s). Operations must reassess the refund before it is completed.',
                $this->money(CustomerRefundWorkflowService::cents($refund->original_amount)), $this->money($current)
            );
        }

        return $this->amountError($leadId, $refund, CustomerRefundWorkflowService::cents($refund->refund_amount), $current);
    }

    /** Whether a save changes the assessed amounts or reason. */
    public function assessmentChanged(LeadRefund $refund, array $attributes): bool
    {
        foreach (array_intersect(['original_amount', 'refund_amount', 'refund_reason'], array_keys($attributes)) as $field) {
            if ($field === 'refund_reason'
                ? trim((string) $refund->{$field}) !== trim((string) $attributes[$field])
                : CustomerRefundWorkflowService::cents($refund->{$field}) !== CustomerRefundWorkflowService::cents($attributes[$field])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Save a legacy refund under the lead lock. A changed amount or reason is a
     * new assessment: any earlier decision is reset to pending and audited. A
     * save that changes only payment details keeps the decision.
     */
    public function updateAssessment(string $leadId, LeadRefund $refund, array $attributes): void
    {
        $fields = array_intersect(['original_amount', 'refund_amount', 'refund_reason'], array_keys($attributes));
        $old = $refund->only($fields);

        if (!$this->assessmentChanged($refund, $attributes)) {
            $refund->update($attributes);
            return;
        }

        $reset = \App\Support\RefundApproval::resetAttributes($refund);
        if ($reset) {
            $old += $refund->only(['approval_status', 'approval_note']);
        }
        $refund->update($attributes + $reset);

        app(\App\Services\ActivityAuditService::class)->record(
            'customer_refund',
            'assessment_updated',
            $refund,
            $old,
            $refund->only(array_keys($old)),
            ['lead_id' => $leadId, 'lead_followup_id' => $refund->lead_followup_id]
        );
    }

    private function amountError(string $leadId, ?LeadRefund $refund, int $amount, int $current): ?string
    {
        if ($refund && $this->isExceptional($refund)) {
            return $this->exceptionalError($leadId, $refund, $amount);
        }

        $refundable = max(0, $current - $this->otherCompletedCents($leadId, $refund?->id));
        if ($amount > $refundable) {
            return sprintf(
                'Refund amount (Rs.%s) exceeds the current refundable balance (Rs.%s).',
                $this->money($amount), $this->money($refundable)
            );
        }

        return null;
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
