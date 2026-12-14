<?php

namespace App\Services\Reports;

use App\Models\LeadFollowup;
use App\Models\LeadRefund;
use App\Models\PaymentAuditTrail;
use App\Services\Sales\SalesBookingCohortService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * One accounting definition of booking profitability.
 * Cash received can be greater than a booking's agreed value; that excess is
 * tracked separately and must never inflate earned revenue or profit.
 */
class ProfitLossSummaryService
{
    public function __construct(private SalesBookingCohortService $cohort)
    {
    }

    public function forFollowup(LeadFollowup $latest): array
    {
        return $this->calculateFollowup($latest, static fn (string $table) => Schema::hasTable($table));
    }

    /**
     * Run a synchronous reporting loop that keeps the schema and search path
     * stable. Callers that manipulate connections, DDL or transaction context
     * must start a new operation or use forFollowup().
     */
    public function withinStableReport(callable $report)
    {
        $availability = [];
        $context = null;
        $hasTable = static function (string $table) use (&$availability): bool {
            return $availability[$table] ??= Schema::hasTable($table);
        };

        return $report(function (LeadFollowup $latest) use (&$availability, &$context, $hasTable): array {
            $connection = Schema::getConnection();
            // PDO identity binds the cache to the actual metadata server and
            // database, even after a reconnect under the same connection name.
            $current = [
                $connection,
                $connection->getName(),
                $connection->getDatabaseName(),
                $connection->getConfig('schema'),
                $connection->getConfig('search_path'),
                $connection->getReadPdo(),
                $connection->transactionLevel(),
            ];
            if ($context !== $current) {
                $availability = [];
                $context = $current;
            }

            return $this->calculateFollowup($latest, $hasTable);
        });
    }

    private function calculateFollowup(LeadFollowup $latest, callable $hasTable): array
    {
        $followupIds = LeadFollowup::query()
            ->where('lead_id', $latest->lead_id)
            ->pluck('id');

        $cashReceived = (float) PaymentAuditTrail::query()
            ->whereIn('lead_followup_id', $followupIds)
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->sum('paid_amount');

        // Some lightweight installations and tests do not include the optional
        // refund module yet. In that case there is no approved refund to apply.
        $customerRefunded = $hasTable('lead_refunds')
        ? (float) LeadRefund::query()
            ->whereIn('lead_followup_id', $followupIds)
            ->whereIn('status', [1, 2])
            ->sum('refund_amount')
        : 0.0;

            // For two-step customer refunds, actual paid transactions
            // must be used instead of the total assessed refund.
            if (
                $hasTable('customer_refund_settlements')
                && $hasTable('customer_refund_transactions')
            ) {

                $customerSettlement =
                    \App\Models\CustomerRefundSettlement::query()
                        ->where('lead_id', $latest->lead_id)
                        ->first();

                if ($customerSettlement) {

                    // Keep historical refunds outside this settlement
                    // under their existing accounting treatment.
                    $otherLegacyRefunded = (float) LeadRefund::query()
                        ->whereIn('lead_followup_id', $followupIds)
                        ->where(
                            'id',
                            '!=',
                            $customerSettlement->lead_refund_id
                        )
                        ->whereIn('status', [1, 2])
                        ->sum('refund_amount');

                    // Count actual payments only.
                    // Corrected/reversed transactions are excluded.
                    $actualTwoStepPaid = (float)
                        \App\Models\CustomerRefundTransaction::query()
                            ->where(
                                'settlement_id',
                                $customerSettlement->id
                            )
                            ->whereNull('reversed_at')
                            ->sum('amount');

                    $customerRefunded =
                        $otherLegacyRefunded + $actualTwoStepPaid;
                }
            }

            $bookingAmount = max(
                0.0,
                (float) ($latest->total_amount ?? 0)
            );

            if (
                $latest->pricing_revision === null &&
                $bookingAmount === 0.0 &&
                empty($latest->service_details_array)
            ) {
                $pricingSnapshot = LeadFollowup::latestPricingSnapshot(
                    (string) $latest->lead_id,
                    $latest
                );

                if ($pricingSnapshot !== null) {
                    $bookingAmount = max(
                        0,
                        (float) $pricingSnapshot->total_amount
                    );
                }
            }

            $chargeableRevenue = max(
                0,
                round($bookingAmount - $customerRefunded, 2)
            );

            // A cancelled booking with an assessed two-step settlement keeps
            // only the assessed cancellation charge as its final chargeable
            // amount. Without this, a partially paid cancellation kept the
            // unpaid booking balance as revenue (28,000 - 7,000 refund instead
            // of the 3,000 charge). Refunds stay a separate cash metric.
            $cancellationCharge = null;
            if ($hasTable('customer_refund_settlements')) {
                $cancellationCharge = \App\Models\CustomerRefundSettlement::query()
                    ->where('lead_id', $latest->lead_id)
                    ->value('cancellation_amount');

                if ($cancellationCharge !== null) {
                    $chargeableRevenue = max(0, round((float) $cancellationCharge, 2));
                }
            }

            // Cancelled without an assessed settlement: keep the value and
            // flag it for review instead of fabricating a charge.
            $cancellationReviewPending = $cancellationCharge === null
                && (int) LeadFollowup::query()
                    ->where('lead_id', $latest->lead_id)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->value('status') === LeadFollowup::STATUS_CANCELLED;

        $earnedRevenue = min($cashReceived, $chargeableRevenue);
        $overpayment = max(0, $cashReceived - $earnedRevenue);

        [$vendorCost, $vendorNames] = $this->vendorFinancials($latest->enquiry?->leadVendorPayments ?? []);

        $profit = $earnedRevenue - $vendorCost;
        $margin = $earnedRevenue > 0 ? ($profit / $earnedRevenue) * 100 : 0.0;
        $bookingProfit = $chargeableRevenue - $vendorCost;
        $bookingMargin = $chargeableRevenue > 0 ? ($bookingProfit / $chargeableRevenue) * 100 : 0.0;

        return [
            'has_approved_payment' => $cashReceived > 0,
            'cancellation_review_pending' => $cancellationReviewPending,
            'cash_received' => round($cashReceived, 2),
            'customer_refunded' => round($customerRefunded, 2),
            'earned_revenue' => round($earnedRevenue, 2),
            'chargeable_revenue' => round($chargeableRevenue, 2),
            'overpayment' => round($overpayment, 2),
            'vendor_cost' => round($vendorCost, 2),
            'profit' => round($profit, 2),
            'margin' => round($margin, 2),
            'booking_profit' => round($bookingProfit, 2),
            'booking_margin' => round($bookingMargin, 2),
            'vendor_names' => array_values(array_unique(array_filter($vendorNames))),
        ];
    }

    public function vendorFinancials(iterable $vendorPayments): array
    {
        $vendorCost = 0.0;
        $vendorNames = [];
        foreach ($vendorPayments as $vendorPayment) {
            $vendorCost += round((float) $vendorPayment->adjusted_vendor_payable, 2);
            if ($vendorPayment->vendor?->name) {
                $vendorNames[] = $vendorPayment->vendor->name;
            }
        }

        return [$vendorCost, $vendorNames];
    }

    public function forPeriod(Carbon $from, Carbon $to, ?array $representativeIds = null): array
    {
        $leadIds = $this->cohort->leadIdsForPeriod($from, $to, $representativeIds);
        if ($leadIds->isEmpty()) {
            return $this->emptyResult();
        }
        $latestFollowups = LeadFollowup::query()
            ->with(['enquiry.leadVendorPayments.vendor'])
            ->whereIn('lead_id', $leadIds)
            ->whereIn(
                'status',
                LeadFollowup::FINANCIAL_REPORT_STATUSES
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('lead_id')
            ->map(fn ($rows) => $rows->first())
            ->filter();

        $rows = $this->withinStableReport(static fn (callable $calculate) => $latestFollowups
            ->map(static function ($followup) use ($calculate) {
                $pricing = LeadFollowup::latestPricingSnapshot(
                    (string) $followup->lead_id
                );

                return $calculate($pricing ?? $followup);
            })
            ->filter(fn ($row) => $row['has_approved_payment']));

        $revenue = (float) $rows->sum('earned_revenue');
        $bookingRevenue = (float) $rows->sum('chargeable_revenue');
        $vendorCost = (float) $rows->sum('vendor_cost');
        $profit = $revenue - $vendorCost;
        $bookingProfit = $bookingRevenue - $vendorCost;

        return [
            'revenue' => round($revenue, 2),
            'vendor_cost' => round($vendorCost, 2),
            'commission' => round($profit, 2),
            'margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.0,
            'booking_revenue' => round($bookingRevenue, 2),
            'booking_profit' => round($bookingProfit, 2),
            'booking_margin' => $bookingRevenue > 0 ? round(($bookingProfit / $bookingRevenue) * 100, 2) : 0.0,
            'lead_count' => $rows->count(),
            'cancellation_review_pending' => $rows->where('cancellation_review_pending', true)->count(),
        ];
    }

    private function emptyResult(): array
    {
        return [
            'revenue' => 0.0,
            'vendor_cost' => 0.0,
            'commission' => 0.0,
            'margin' => 0.0,
            'booking_revenue' => 0.0,
            'booking_profit' => 0.0,
            'booking_margin' => 0.0,
            'lead_count' => 0,
            'cancellation_review_pending' => 0,
        ];
    }
}
