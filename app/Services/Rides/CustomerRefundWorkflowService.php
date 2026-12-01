<?php

namespace App\Services\Rides;

use App\Models\CustomerRefundSettlement;
use App\Models\PaymentAuditTrail;
use Illuminate\Support\Collection;

class CustomerRefundWorkflowService
{
    public static function cents($number): int
    {
        return (int) round(((float) $number) * 100);
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    public function approvedPaidForFollowups(Collection $followupIds): int
    {
        if ($followupIds->isEmpty()) {
            return 0;
        }

        return self::cents(
            PaymentAuditTrail::whereIn('lead_followup_id', $followupIds->all())
                ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                ->sum('paid_amount')
        );
    }

    public function snapshot(CustomerRefundSettlement $settlement): array
    {
        $settlement->loadMissing('transactions');
        $due = self::cents($settlement->refund_due);
        $paid = $settlement->transactions
            ->whereNull('reversed_at')
            ->sum(fn ($t) => self::cents($t->amount));
        $balance = max(0, $due - $paid);

        $label = $due === 0 ? 'No Refund Required'
            : ($balance === 0 ? 'Refunded'
                : ($paid > 0 ? 'Partially Refunded' : 'Refund Pending'));

        return [
            'id' => $settlement->id,
            'label' => $label,
            'tone' => $due === 0 ? 'neutral' : ($balance === 0 ? 'success' : 'warning'),
            'approved_paid' => $settlement->approved_paid,
            'cancellation_amount' => $settlement->cancellation_amount,
            'refund_due' => $settlement->refund_due,
            'already_refunded' => self::money($paid),
            'remaining' => self::money($balance),
            'reason' => $settlement->reason,
            'transactions' => $settlement->transactions->sortBy('created_at')->values()->map(fn ($t) => [
                'id' => $t->id,
                'amount' => $t->amount,
                'date' => $t->refund_date ? $t->refund_date->format('Y-m-d') : null,
                'method' => $t->refund_type,
                'remarks' => $t->remarks,
                'proof_present' => !empty($t->refund_proof),
                'reversed' => $t->reversed_at !== null,
                'reversal_reason' => $t->reversal_reason,
            ])->all(),
        ];
    }

    public function statusesForLeadIds(Collection $leadIds): array
    {
        $ids = $leadIds->filter()->unique()->values()->all();
        if (!$ids) return [];

        $settlements = CustomerRefundSettlement::with('transactions')
            ->whereIn('lead_id', $ids)->get();

        $result = [];
        foreach ($settlements as $settlement) {
            $snapshot = $this->snapshot($settlement);
            $result[(string) $settlement->lead_id] = [
                'label' => $snapshot['label'],
                'tone' => $snapshot['tone'],
                'due' => (float) $snapshot['remaining'],
            ];
        }
        return $result;
    }

    /**
     * One customer refund's distinct reporting figures, used by every refund
     * display (Refund Queue, Ride Status, refund invoice) so they agree:
     *
     * - assessed:    the authorized refund (settlement refund_due, or the
     *                legacy refund_amount). Never treated as cash by itself.
     * - paid:        actual refund cash. Two-step: effective transactions only
     *                (corrected/reversed excluded). Legacy: the amount only once
     *                the refund is completed (status 2); "processed" (1) is not
     *                proof of disbursement.
     * - outstanding: assessed - paid (0 for completed/cancelled).
     * - status:      Refunded / Partially Refunded / Refund Pending /
     *                Refund Processing / Refund Cancelled / No Refund Required,
     *                or "Reassessment Required" when an open refund's
     *                assessment is stale because current effective approved
     *                customer cash ($currentPaidCents) changed after it.
     *
     * Display only: Sales Amount, Sales Achievement, incentive and P&L
     * valuation rules are NOT derived from this.
     *
     * @return array{assessed: float, paid: float, outstanding: float, status: string, numeric_status: int, stale: bool, source: string}
     */
    public function position(?\App\Models\LeadRefund $refund, ?CustomerRefundSettlement $settlement = null, ?int $currentPaidCents = null): array
    {
        if (!$settlement && !$refund) {
            throw new \InvalidArgumentException('A refund or settlement is required.');
        }
        if ($settlement) {
            $snapshot = $this->snapshot($settlement);
            $assessed = self::cents($snapshot['refund_due']);
            $paid = self::cents($snapshot['already_refunded']);
            $outstanding = self::cents($snapshot['remaining']);
            $stale = $outstanding > 0 && $currentPaidCents !== null
                && $currentPaidCents !== self::cents($settlement->approved_paid);

            return [
                'assessed' => $assessed / 100,
                'paid' => $paid / 100,
                'outstanding' => $outstanding / 100,
                'status' => $stale ? 'Reassessment Required' : $snapshot['label'],
                'numeric_status' => $outstanding === 0 ? 2 : ($paid > 0 ? 1 : 0),
                'stale' => $stale,
                'source' => 'settlement',
            ];
        }

        $assessed = self::cents($refund->refund_amount);
        $status = (int) $refund->status;
        $paid = $status === 2 ? $assessed : 0;
        $outstanding = in_array($status, [2, 3], true) ? 0 : $assessed;
        $stale = $outstanding > 0 && $currentPaidCents !== null && $refund->original_amount !== null
            && self::cents($refund->original_amount) > $currentPaidCents;

        $label = $assessed === 0 ? 'No Refund Required' : ([
            0 => 'Refund Pending',
            1 => 'Refund Processing',
            2 => 'Refunded',
            3 => 'Refund Cancelled',
        ][$status] ?? 'Refund Pending');

        return [
            'assessed' => $assessed / 100,
            'paid' => $paid / 100,
            'outstanding' => $outstanding / 100,
            'status' => $stale ? 'Reassessment Required' : $label,
            'numeric_status' => $status,
            'stale' => $stale,
            'source' => 'legacy',
        ];
    }

    /**
     * position() for one refund, loading its settlement (if any) and the
     * booking's current effective approved cash.
     */
    public function positionFor(\App\Models\LeadRefund $refund): array
    {
        $settlement = \Illuminate\Support\Facades\Schema::hasTable('customer_refund_settlements')
            ? CustomerRefundSettlement::with('transactions')->where('lead_refund_id', $refund->id)->first()
            : null;
        $leadId = $refund->leadFollowup?->lead_id;
        $currentPaid = $leadId
            ? $this->approvedPaidForFollowups(\App\Models\LeadFollowup::where('lead_id', $leadId)->pluck('id'))
            : null;

        return $this->position($refund, $settlement, $currentPaid);
    }
}
