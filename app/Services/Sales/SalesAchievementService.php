<?php

namespace App\Services\Sales;

use App\Models\LeadFollowup;
use App\Models\LeadRefund;
use App\Services\SalesAmountCalculator;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Authoritative SALES-TARGET achievement (owner-confirmed policy, Wave 4):
 *
 * - Cohort: month of the first approved positive customer payment
 *   (SalesBookingCohortService). Later installments never add sales.
 * - Value: the existing fee-deducted sales amount
 *   (SalesAmountCalculator::salesAmountForFollowup), the same basis as the
 *   incentive ledger. Fee rates and deduction rules are unchanged.
 * - Approved or effectively paid customer refunds reduce the value
 *   (LeadRefund::deductibleFromSalesAmount); pending, rejected and
 *   unapproved refunds do not. Once its refund is decided, a saved cancellation
 *   settlement replaces it with the fee-adjusted final cancellation charge
 *   (no double subtraction of the refund from that already-net charge).
 * - A cancelled booking without an assessed settlement keeps its value and
 *   is flagged pending_review; no charge is fabricated.
 *
 * - A booking whose every approved positive payment is reversed contributes
 *   zero (SalesBookingCohortService::effectiveLeadIdsForPeriod).
 *
 * This own-achievement value is the incentive eligibility (slab) gate
 * (IncentiveEligibilityService) and the value used for the incentive ledger. Booking Profit
 * (ProfitLossSummaryService) never applies this fee deduction.
 */
class SalesAchievementService
{
    public function __construct(
        private SalesBookingCohortService $cohort
    ) {
    }

    public function amountForUsers(array $representativeIds, int $year, int $month): float
    {
        $from = Carbon::create($year, $month, 1)->startOfMonth();

        return $this->amountForPeriod($from, $from->copy()->endOfMonth(), $representativeIds);
    }

    public function amountForPeriod(Carbon $from, Carbon $to, array $representativeIds): float
    {
        return round((float) $this->breakdownForPeriod($from, $to, $representativeIds)->sum('amount'), 2);
    }

    /**
     * Own achievement per representative in one pass: [user_id => amount].
     * Each value equals amountForUsers([user_id], ...) for the same period;
     * users without bookings map to 0.0. Used to prime the incentive
     * eligibility gate without one query set per employee.
     */
    public function amountsByUserForPeriod(Carbon $from, Carbon $to, array $representativeIds): Collection
    {
        $representativeIds = array_values(array_unique(array_filter(array_map('strval', $representativeIds))));
        $amounts = collect(array_fill_keys($representativeIds, 0.0));

        if (empty($representativeIds)) {
            return $amounts;
        }

        $leadIds = $this->cohort->effectiveLeadIdsForPeriod($from, $to, $representativeIds);

        if ($leadIds->isEmpty()) {
            return $amounts;
        }

        $allFollowups = LeadFollowup::query()
            ->whereIn('lead_id', $leadIds)
            ->whereHas('enquiry', function ($query) use ($representativeIds) {
                $query->whereIn('representative_user_id', $representativeIds);
            })
            ->get();

        $owners = \App\Models\Lead::query()->whereIn('id', $leadIds)->pluck('representative_user_id', 'id');

        $totals = $this->breakdownForFollowups($allFollowups)
            ->groupBy(fn ($row) => (string) $owners->get($row['lead_id']))
            ->map(fn ($rows) => round((float) $rows->sum('amount'), 2));

        return $amounts->map(fn ($zero, $userId) => (float) $totals->get((string) $userId, 0.0));
    }

    /**
     * Per-booking achievement rows: lead_id, amount, basis, pending_review.
     */
    public function breakdownForPeriod(Carbon $from, Carbon $to, array $representativeIds): Collection
    {
        $representativeIds = array_values(array_unique(array_filter(array_map('strval', $representativeIds))));

        if (empty($representativeIds)) {
            return collect();
        }

        // Rule 13: a fully reversed booking contributes zero to current
        // achievement; cohort month attribution is unchanged (rules 12, 14).
        $leadIds = $this->cohort->effectiveLeadIdsForPeriod($from, $to, $representativeIds);

        if ($leadIds->isEmpty()) {
            return collect();
        }

        $allFollowups = LeadFollowup::query()
            ->whereIn('lead_id', $leadIds)
            ->whereHas('enquiry', function ($query) use ($representativeIds) {
                $query->whereIn('representative_user_id', $representativeIds);
            })
            ->get();

        return $this->breakdownForFollowups($allFollowups);
    }

    /**
     * @param Collection $allFollowups every follow-up of the cohort bookings
     */
    public function breakdownForFollowups(Collection $allFollowups): Collection
    {
        if ($allFollowups->isEmpty()) {
            return collect();
        }

        $leadIds = $allFollowups->pluck('lead_id')->unique()->values();
        $followupIdsByLead = $allFollowups->groupBy('lead_id')->map(fn ($rows) => $rows->pluck('id'));

        $refundsByFollowup = Schema::hasTable('lead_refunds')
            ? LeadRefund::query()
                ->whereIn('lead_followup_id', $followupIdsByLead->flatten()->unique())
                ->deductibleFromSalesAmount()
                ->select('lead_followup_id')
                ->selectRaw('SUM(refund_amount) AS total_refund')
                ->groupBy('lead_followup_id')
                ->pluck('total_refund', 'lead_followup_id')
            : collect();

        $cancellationCharges = SalesAmountCalculator::cancellationChargesForLeads($leadIds);
        // Reported as assessed; the Owner Dashboard chargeable amount does not wait for approval.
        $assessedCharges = SalesAmountCalculator::cancellationChargesForLeads($leadIds, false);

        $pricingSnapshots = LeadFollowup::latestPricingSnapshotsForLeads($leadIds);

        return $allFollowups->groupBy('lead_id')->map(function ($group, $leadId) use (
            $pricingSnapshots, $followupIdsByLead, $refundsByFollowup, $cancellationCharges, $assessedCharges
        ) {
            $ordered = $group->sortBy([['created_at', 'desc'], ['id', 'desc']]);
            $qualifying = $ordered->filter(fn ($followup) => in_array(
                (int) $followup->status, LeadFollowup::salesAmountStatuses(), true
            ));

            // Preserve existing eligibility; resolve pricing separately.
            if ($qualifying->isEmpty()) {
                return null;
            }

            $pricing = $pricingSnapshots->get($leadId) ?? $qualifying->first();
            $refund = $followupIdsByLead->get($leadId, collect())
                ->sum(fn ($id) => (float) $refundsByFollowup->get($id, 0));
            $charge = $cancellationCharges->get($leadId);
            $assessedCharge = $assessedCharges->get($leadId);
            $isCancelled = (int) $ordered->first()->status === LeadFollowup::STATUS_CANCELLED;

            return [
                'lead_id' => (string) $leadId,
                'amount' => SalesAmountCalculator::targetAchievementAmount(
                    $pricing,
                    (float) $refund,
                    $charge === null ? null : (float) $charge
                ),
                'cancellation_charge' => $assessedCharge === null ? null : (float) $assessedCharge,
                'basis' => $charge !== null ? 'cancellation_settlement' : 'booking',
                'pending_review' => $isCancelled && $charge === null,
            ];
        })->filter()->values();
    }
}
