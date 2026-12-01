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

    private function amountError(string $leadId, ?LeadRefund $refund, int $amount, int $current): ?string
    {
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
