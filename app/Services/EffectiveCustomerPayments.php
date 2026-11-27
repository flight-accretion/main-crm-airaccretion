<?php
namespace App\Services;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Collection;
use App\Models\PaymentAuditTrail;

class EffectiveCustomerPayments
{
    public function available(): bool
    {
        return Schema::hasTable('customer_payment_reversals');
    }

    public function predicate(string $paymentAlias = 'payment_audit_trail'): string
    {
        if (!preg_match('/^[a-z_]+$/', $paymentAlias)) throw new \InvalidArgumentException('Invalid payment alias.');
        return $this->available()
            ? "NOT EXISTS (SELECT 1 FROM customer_payment_reversals AS cpr WHERE cpr.payment_audit_id = {$paymentAlias}.id)"
            : '1 = 1';
    }

    public function approvedForLead(string $leadId): float
    {
        return round((float) \App\Models\PaymentAuditTrail::whereHas('leadFollowup',
            fn ($q) => $q->where('lead_id', $leadId))->where('payment_status', 1)->sum('paid_amount'), 2);
    }

    public function approvedTotalsByLead(Collection $leadIds): Collection
{
    return PaymentAuditTrail::query()
        ->join(
            'lead_followups as paid_followup',
            'paid_followup.id',
            '=',
            'payment_audit_trail.lead_followup_id'
        )
        ->whereIn('paid_followup.lead_id', $leadIds)
        ->where('payment_audit_trail.payment_status', PaymentAuditTrail::STATUS_APPROVED)
        ->groupBy('paid_followup.lead_id')
        ->selectRaw('paid_followup.lead_id, SUM(payment_audit_trail.paid_amount) AS approved_amount')
        ->pluck('approved_amount', 'paid_followup.lead_id');
}

    public function cashForPeriod($from, $to, ?array $representatives = null): float
    {
        $original = \App\Models\PaymentAuditTrail::withReversed()->where('payment_status', 1)
            ->where('paid_date', '>=', $from)->where('paid_date', '<', $to);
        if ($representatives !== null) $original->whereHas('leadFollowup.enquiry', fn ($q) => $q->whereIn('representative_user_id', $representatives));
        $amount = (float) $original->sum('paid_amount');
        if ($this->available()) {
            $reversed = \App\Models\CustomerPaymentReversal::where('created_at', '>=', $from)->where('created_at', '<', $to);
            if ($representatives !== null) $reversed->whereIn('lead_id', \App\Models\Lead::whereIn('representative_user_id', $representatives)->select('id'));
            $amount -= (float) $reversed->sum('amount');
        }
        return round($amount, 2);
    }
}
