<?php

namespace App\Services\Payments;

use App\Models\LeadFollowup;
use App\Services\EffectiveCustomerPayments;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * T-064 effective payment status, approved scope: ONLY leads that have at
 * least one reversed or deleted approved installment (a customer_payment_reversals
 * ledger row). Every other lead keeps its stored status behaviour exactly.
 *
 * For an affected lead whose stored status is a payment status (Full 3,
 * Partial 4, Approved 8) the current payment status is derived from the
 * remaining effective receipts, with the existing CRM rule (Invoice, Payment
 * Review, Reports): receipts >= a positive Total Customer Amount -> Full,
 * receipts > 0 -> Partial, otherwise "Payment Voided". Cancelled, Ride
 * Completed and every non-payment status are never changed. Nothing is
 * written: stored follow-ups stay as recorded and no follow-up is created.
 */
class EffectivePaymentStatusResolver
{
    public const PAYMENT_VOIDED_LABEL = 'Payment Voided';

    /** Internal code for "no effective approved payment remains" (never stored). */
    public const PAYMENT_VOIDED = 0;

    public const PAYMENT_STATUSES = [
        LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
        LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
        LeadFollowup::STATUS_APPROVED,
    ];

    private EffectiveCustomerPayments $payments;

    public function __construct(EffectiveCustomerPayments $payments)
    {
        $this->payments = $payments;
    }

    public function isAffected(string $leadId): bool
    {
        return $this->payments->available()
            && DB::table('customer_payment_reversals')->where('lead_id', $leadId)->exists();
    }

    /**
     * Effective payment code for an affected lead: 3, 4 or PAYMENT_VOIDED.
     * Same formula as the existing payment-status displays.
     */
    public function effectivePaymentCode(string $leadId): int
    {
        $received = (int) round($this->payments->approvedForLead($leadId) * 100);
        $total = (int) round((float) (LeadFollowup::latestPricingSnapshot($leadId)?->total_amount ?? 0) * 100);

        if ($total > 0 && $received >= $total) {
            return LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED;
        }

        return $received > 0 ? LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED : self::PAYMENT_VOIDED;
    }

    /**
     * Current status code after the effective rule (PAYMENT_VOIDED when no
     * effective payment remains). Unaffected leads and non-payment statuses
     * return $storedStatus unchanged.
     */
    public function effectiveStatus(string $leadId, ?int $storedStatus): ?int
    {
        if (!in_array($storedStatus, self::PAYMENT_STATUSES, true) || !$this->isAffected($leadId)) {
            return $storedStatus;
        }

        return $this->effectivePaymentCode($leadId);
    }

    /**
     * Batch helper for lists: the affected subset of $leadIds in ONE query.
     *
     * @return array<string, true>
     */
    public function affectedAmong(iterable $leadIds): array
    {
        $ids = collect($leadIds)->filter()->map(fn ($id) => (string) $id)->unique()->values();
        if ($ids->isEmpty() || !$this->payments->available()) {
            return [];
        }

        return DB::table('customer_payment_reversals')->whereIn('lead_id', $ids->all())
            ->distinct()->pluck('lead_id')->mapWithKeys(fn ($id) => [(string) $id => true])->all();
    }

    /**
     * Status label. Pass $affected from affectedAmong() in a list to avoid a
     * per-row query; null probes this lead only.
     *
     * @param array<string, true>|null $affected
     */
    public function label(string $leadId, ?int $storedStatus, string $fallback, ?array $affected = null): string
    {
        if ($storedStatus === null) {
            return $fallback;
        }
        if ($affected !== null && !isset($affected[$leadId])) {
            return LeadFollowup::statusLabels()[$storedStatus] ?? $fallback;
        }
        $status = $this->effectiveStatus($leadId, $storedStatus);
        if ($status === self::PAYMENT_VOIDED) {
            return self::PAYMENT_VOIDED_LABEL;
        }

        return LeadFollowup::statusLabels()[$status] ?? $fallback;
    }

    /**
     * Corrections for a filter on the latest follow-up ACTIVITY status (View
     * Leads, leads export, Ride Status). Only affected leads whose latest
     * activity is a payment status are considered:
     *  - exclude: they match $status by stored code but their effective code differs;
     *  - include: their effective code equals $status although the stored code differs.
     * Returns empty lists for non-payment filters or when no lead is affected,
     * so unaffected leads keep the existing SQL filter exactly.
     *
     * @return array{exclude: string[], include: string[]}
     */
    public function activityFilterAdjustments(array $statuses): array
    {
        $statuses = array_map('intval', $statuses);
        $result = ['exclude' => [], 'include' => []];
        if (!array_intersect($statuses, self::PAYMENT_STATUSES) || !$this->payments->available()) {
            return $result;
        }

        foreach ($this->affectedLatestStatuses(false) as $leadId => $stored) {
            $effective = $this->effectivePaymentCode($leadId);
            $storedMatches = in_array($stored, $statuses, true);
            $effectiveMatches = in_array($effective, $statuses, true);
            if ($storedMatches && !$effectiveMatches) {
                $result['exclude'][] = $leadId;
            } elseif (!$storedMatches && $effectiveMatches) {
                $result['include'][] = $leadId;
            }
        }

        return $result;
    }

    /**
     * Owner dashboard funnel: move affected leads (limited to $leadIds) from
     * their stored business-status bucket to their effective one. A lead with
     * no effective payment leaves the payment buckets. Other counts unchanged.
     *
     * @param Collection<int|string, int> $countsByStatus
     */
    public function adjustBusinessStatusCounts(Collection $countsByStatus, $leadIds): Collection
    {
        if (!$this->payments->available()) {
            return $countsByStatus;
        }
        $counts = $countsByStatus->map(fn ($total) => (int) $total);
        foreach ($this->affectedLatestStatuses(true, $leadIds) as $leadId => $stored) {
            $effective = $this->effectivePaymentCode($leadId);
            if ($effective === $stored) {
                continue;
            }
            $counts->put($stored, max(0, (int) $counts->get($stored, 0) - 1));
            if ($effective !== self::PAYMENT_VOIDED) {
                $counts->put($effective, (int) $counts->get($effective, 0) + 1);
            }
        }

        return $counts;
    }

    /**
     * Affected leads whose latest status (business status when $business,
     * otherwise latest activity incl. follow-up-only actions) is a payment status.
     *
     * @return array<string, int> lead id => stored status
     */
    private function affectedLatestStatuses(bool $business, $leadIds = null): array
    {
        $affected = DB::table('customer_payment_reversals')->select('lead_id')->distinct();
        if ($leadIds !== null) {
            $affected->whereIn('lead_id', $leadIds);
        }
        $exclude = $business ? 'AND lf.status NOT IN ('.implode(',', LeadFollowup::FOLLOWUP_ONLY_STATUSES).')' : '';

        return DB::table('leads')
            ->whereIn('leads.id', $affected)
            ->selectRaw("leads.id as lead_id, (SELECT lf.status FROM lead_followups lf WHERE lf.lead_id = leads.id {$exclude} ORDER BY lf.created_at DESC, lf.id DESC LIMIT 1) as latest_status")
            ->get()
            ->filter(fn ($row) => $row->latest_status !== null && in_array((int) $row->latest_status, self::PAYMENT_STATUSES, true))
            ->mapWithKeys(fn ($row) => [(string) $row->lead_id => (int) $row->latest_status])
            ->all();
    }
}
