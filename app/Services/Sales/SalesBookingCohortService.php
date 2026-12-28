<?php

namespace App\Services\Sales;

use App\Models\PaymentAuditTrail;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the month in which a sale first became a booking.
 *
 * A lead belongs to the period of its first approved customer payment. Later
 * partial or repeat payments must not make the same booking appear again.
 */
class SalesBookingCohortService
{
    public function leadIdsForPeriod(
        Carbon $from,
        Carbon $to,
        ?array $representativeIds = null
    ): Collection {
        return $this->firstApprovedDatesForPeriod($from, $to, $representativeIds)->keys();
    }

    private function firstApprovedDatesForPeriod(
        Carbon $from,
        Carbon $to,
        ?array $representativeIds = null
    ): Collection {
        $from = $from->copy()->startOfDay();

        // Exclusive upper bound prevents missing payments
        // recorded during the final fractional second of a day.
        $toExclusive = $to->copy()->startOfDay()->addDay();

        if ($representativeIds !== null && empty($representativeIds)) {
            return collect();
        }
    // Retain original first-approval attribution; reversal is a separately dated adjustment.
    $query = DB::table('payment_audit_trail as pat')
        ->join('lead_followups as lf', 'lf.id', '=', 'pat.lead_followup_id')
        ->join('leads as l', 'l.id', '=', 'lf.lead_id')
        ->where(
            'pat.payment_status',
            PaymentAuditTrail::STATUS_APPROVED
        )
        ->where('pat.paid_amount', '>', 0)
        ->whereNotNull('pat.paid_date');

        if ($representativeIds !== null) {
            $query->whereIn('l.representative_user_id', $representativeIds);
        }

        return $query
            ->groupBy('lf.lead_id')
            ->havingRaw('MIN(pat.paid_date) >= ?', [$from])
            ->havingRaw('MIN(pat.paid_date) < ?', [$toExclusive])
            ->select('lf.lead_id')
            ->selectRaw('MIN(pat.paid_date) AS first_paid_date')
            ->pluck('first_paid_date', 'lead_id');
    }

    /**
     * Current (effective) paid bookings of the period, for achievement,
     * incentive and current paid-booking counts (approved rules 12-14).
     *
     * - Cohort month is unchanged: the first historically approved positive
     *   payment, reversed or not (leadIdsForPeriod), so a booking never moves
     *   month and later installments never create a second booking.
     * - A booking counts only while at least one approved positive payment
     *   survives (has no customer_payment_reversals row). A fully reversed
     *   booking contributes nothing; a surviving later installment keeps the
     *   original month even when the first installment was reversed.
     *
     * P&L and Sales Report retain their existing historical cohort selection.
     */
    public function effectiveLeadIdsForPeriod(
        Carbon $from,
        Carbon $to,
        ?array $representativeIds = null
    ): Collection {
        return $this->effectiveFirstApprovedDatesForPeriod($from, $to, $representativeIds)->keys();
    }

    /** Original first-approved payment date for each currently eligible booking. */
    public function effectiveFirstApprovedDatesForPeriod(
        Carbon $from,
        Carbon $to,
        ?array $representativeIds = null
    ): Collection {
        $dates = $this->firstApprovedDatesForPeriod($from, $to, $representativeIds);
        $cohort = $dates->keys();

        if ($cohort->isEmpty()) {
            return $cohort;
        }

        $surviving = app(\App\Services\EffectiveCustomerPayments::class)->predicate('pat');

        $effective = collect();
        foreach ($cohort->chunk(500) as $chunk) {
            $effective = $effective->merge(
                DB::table('payment_audit_trail as pat')
                    ->join('lead_followups as lf', 'lf.id', '=', 'pat.lead_followup_id')
                    ->whereIn('lf.lead_id', $chunk->all())
                    ->where('pat.payment_status', PaymentAuditTrail::STATUS_APPROVED)
                    ->where('pat.paid_amount', '>', 0)
                    // No paid_date requirement here: a legacy undated approval that
                    // survives still proves current paid eligibility. Only the
                    // historical cohort month (leadIdsForPeriod) needs a dated approval.
                    ->whereRaw($surviving)
                    ->distinct()
                    ->pluck('lf.lead_id')
            );
        }

        $effective = $effective->map(fn ($id) => (string) $id)->flip();

        // Preserve the cohort's own ordering and id values.
        return $dates->filter(fn ($date, $id) => $effective->has((string) $id));
    }
}
