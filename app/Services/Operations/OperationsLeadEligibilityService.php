<?php

namespace App\Services\Operations;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;

/**
 * Operations BOOKING eligibility (Operations call dashboard, call matching,
 * Operations assignment). Separate from Sales lead assignment.
 * A booking is eligible when its business status is a payment/booking status,
 * including Approved (8) written when Accounts approves a payment. A later
 * rejected installment (9) does not remove a booking that already has an
 * approved payment. Cancelled and unpaid leads stay ineligible.
 */
class OperationsLeadEligibilityService
{
    public const ELIGIBLE_STATUSES = [
        LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
        LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
        LeadFollowup::STATUS_CONFIRMED,
        LeadFollowup::STATUS_RESCHEDULED,
        LeadFollowup::STATUS_APPROVED,
    ];

    public function isEligible(Lead $lead): bool
    {
        $business = $this->businessFollowup($lead);

        if (!$business) {
            return false;
        }

        $status = (int) $business->status;

        if (in_array($status, self::ELIGIBLE_STATUSES, true)) {
            return true;
        }

        return $status === LeadFollowup::STATUS_REJECTED
            && $this->hasApprovedPayment($lead);
    }

    public function hasApprovedPayment(Lead $lead): bool
    {
        if (!self::paymentTableExists()) {
            return false;
        }

        return PaymentAuditTrail::query()
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->where('paid_amount', '>', 0)
            ->whereHas('leadFollowup', fn ($query) => $query->where('lead_id', $lead->id))
            ->exists();
    }

    /**
     * SQL form of hasApprovedPayment() for a lead_followups row alias.
     */
    public static function approvedPaymentExistsSql(string $followupAlias): string
    {
        if (!preg_match('/^[a-z_]+$/', $followupAlias)) {
            throw new \InvalidArgumentException('Invalid follow-up alias.');
        }

        // Minimal schemas without payments (some legacy unit fixtures) have no approved payment.
        if (!self::paymentTableExists()) {
            return '1 = 0';
        }

        $approved = (int) PaymentAuditTrail::STATUS_APPROVED;
        // Same effective-payment rule as PaymentAuditTrail's global scope.
        $effective = app(\App\Services\EffectiveCustomerPayments::class)->predicate('approved_pat');

        return "exists (
            select 1
            from payment_audit_trail as approved_pat
            join lead_followups as approved_lf on approved_lf.id = approved_pat.lead_followup_id
            where approved_lf.lead_id = {$followupAlias}.lead_id
            and approved_pat.payment_status = {$approved}
            and approved_pat.paid_amount > 0
            and {$effective}
        )";
    }

    private static function paymentTableExists(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('payment_audit_trail');
    }

    /**
     * Latest follow-up that carries booking/business status. Sales Follow-up
     * and Close Follow-up (10/11) are activity entries and are skipped, the
     * same rule as LeadStatusTransitionService::displayedBusinessStatus().
     */
    public function businessFollowup(Lead $lead): ?LeadFollowup
    {
        if ($lead->relationLoaded('leadFollowups')) {
            return $lead->leadFollowups
                ->reject(fn ($f) => in_array((int) $f->status, LeadFollowup::FOLLOWUP_ONLY_STATUSES, true))
                ->sortBy([['created_at', 'desc'], ['id', 'desc']])
                ->first();
        }

        return $lead->leadFollowups()
            ->whereNotIn('status', LeadFollowup::FOLLOWUP_ONLY_STATUSES)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    public function latestFollowup(Lead $lead): ?LeadFollowup
    {
        if ($lead->relationLoaded('leadFollowups')) {
            return $lead->leadFollowups
                ->sortByDesc('created_at')
                ->first();
        }

        if ($lead->relationLoaded('latestFollowup')) {
            return $lead->latestFollowup;
        }

        return $lead->leadFollowups()
            ->orderByDesc('created_at')
            ->first();
    }

    public function applyEligibleLeadConstraint($query): void
    {
        $followupOnly = implode(',', array_map('intval', LeadFollowup::FOLLOWUP_ONLY_STATUSES));

        // Business status: newest follow-up ignoring Sales/Close Follow-up
        // (10/11); deterministic tie-break on id.
        $query->whereIn('leads.id', function ($subQuery) use ($followupOnly) {
            $subQuery
                ->select('lead_followups.lead_id')
                ->from('lead_followups')
                ->where(function ($status) {
                    $status->whereIn('lead_followups.status', self::ELIGIBLE_STATUSES)
                        ->orWhere(function ($rejected) {
                            $rejected->where('lead_followups.status', LeadFollowup::STATUS_REJECTED)
                                ->whereRaw(self::approvedPaymentExistsSql('lead_followups'));
                        });
                })
                ->whereRaw(
                    "not exists (
                        select 1
                        from lead_followups as latest_operations_followups
                        where latest_operations_followups.lead_id = lead_followups.lead_id
                        and latest_operations_followups.status not in ({$followupOnly})
                        and (
                            latest_operations_followups.created_at > lead_followups.created_at
                            or (
                                latest_operations_followups.created_at = lead_followups.created_at
                                and latest_operations_followups.id > lead_followups.id
                            )
                        )
                    )"
                );
        });
    }

    public function statuses(): array
    {
        return self::ELIGIBLE_STATUSES;
    }
}
