<?php

namespace App\Services\Rides;

use App\Models\LeadFollowup;
use App\Models\LeadRide;
use App\Models\PaymentAuditTrail;
use App\Services\Operations\OperationsLeadEligibilityService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RideStatusQuery
{
    public function build(array $filters): Builder
    {
        $fromDate = $filters['from_date'] ?? null;
        $toDate = $filters['to_date'] ?? null;
        $statusFilter = $filters['status'] ?? null;
        $searchFilter = $filters['search'] ?? null;
        $nameFilter = $filters['name'] ?? null;
        $phoneFilter = $filters['phone'] ?? null;
        $productFilter = $filters['product_id'] ?? null;
        $serviceFilter = $filters['service_id'] ?? null;

        // Build base query: bookings with a voucher, plus cancelled bookings that
        // hold effective approved customer cash (a refund needs no voucher).
        $ridesQuery = LeadRide::with([
            'enquiry.client',
            'enquiry.representative',
            'enquiry.vouchers.invoice',
            'enquiry.leadVendorPayments.vendor',
            'enquiry.leadFollowups' => function ($query) {
                $query->with('paymentAuditTrail')->orderByDesc('created_at')->orderByDesc('id');
            }
        ])->where(fn ($rides) => $rides->whereHas('enquiry.vouchers')
            ->orWhere(fn ($refundable) => $this->whereRefundableWithoutVoucher($refundable)));

        // One booking, used by the refund queue links.
        $leadId = $filters['lead_id'] ?? null;
        if (is_string($leadId) && $leadId !== '') {
            \Illuminate\Support\Str::isUuid($leadId)
                ? $ridesQuery->where('lead_rides.lead_id', $leadId)
                : $ridesQuery->whereRaw('1 = 0');
        }

        // Apply date range filter when provided (filter by ride from_date)
        if ($fromDate && $toDate) {
            $ridesQuery->whereBetween(DB::raw('DATE(from_date)'), [
                Carbon::parse($fromDate)->toDateString(),
                Carbon::parse($toDate)->toDateString(),
            ]);
        }

        // Apply status filter if provided, otherwise include common statuses

        $statusArray = $statusFilter !== null && $statusFilter !== ''
            ? array_values(array_unique(array_map(
                'intval',
                is_array($statusFilter)
                    ? $statusFilter
                    : [$statusFilter]
            )))
            : [];

        // Financial state is determined from all approved
        // payments belonging to the lead.
        $effectivePaymentSql = app(\App\Services\EffectiveCustomerPayments::class)->predicate('pat');
        $approvedPaymentsSql = "(
            SELECT COALESCE(SUM(pat.paid_amount), 0)
            FROM payment_audit_trail AS pat
            INNER JOIN lead_followups AS paid_lf
                ON paid_lf.id = pat.lead_followup_id
            WHERE paid_lf.lead_id = leads.id
            AND pat.payment_status = ? AND {$effectivePaymentSql}
        )";

        // Same latest-positive-total rule used by the
        // existing calculatePendingAmount() method.
       $rejectedStatus = (int) LeadFollowup::STATUS_REJECTED;

        $billableAmountSql = "(
            SELECT billable.total_amount
            FROM lead_followups AS billable
            WHERE billable.lead_id = leads.id
            AND billable.total_amount IS NOT NULL
            AND billable.total_amount >= 0
            AND billable.status != {$rejectedStatus}
            AND (
                billable.pricing_revision IS NOT NULL
                OR billable.total_amount > 0
            )
            ORDER BY billable.created_at DESC, billable.id DESC
            LIMIT 1
        )";

        $applyPartialPayment = function ($query) use (
            $approvedPaymentsSql,
            $billableAmountSql
        ) {
            $query->whereRaw(
                "{$approvedPaymentsSql} > 0
                AND {$approvedPaymentsSql} <
                    COALESCE({$billableAmountSql}, 0)",
                [
                    PaymentAuditTrail::STATUS_APPROVED,
                    PaymentAuditTrail::STATUS_APPROVED,
                ]
            );
        };

        if (!empty($statusArray)) {
            $otherStatuses = array_values(
                array_diff($statusArray, [
                    LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                ])
            );

            $ridesQuery->where(function ($query) use (
                $statusArray,
                $otherStatuses,
                $applyPartialPayment
            ) {
                if (in_array(
                    LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                    $statusArray,
                    true
                )) {
                    $query->whereHas(
                        'enquiry',
                        $applyPartialPayment
                    );
                }

                if (!empty($otherStatuses)) {
                    $terminal = [LeadFollowup::STATUS_CANCELLED, LeadFollowup::STATUS_RIDE_COMPLETED];
                    $business = array_values(array_intersect($otherStatuses, $terminal));
                    $activity = array_values(array_diff($otherStatuses, $terminal));
                    if ($business) {
                        $query->orWhere(fn ($rideQuery) => $rideQuery->whereLeadBusinessStatusIn($business));
                    }
                    if ($activity) {
                        // T-064: leads with a reversed/deleted installment match Full/Approved
                        // on their effective payment status; other leads use the stored filter.
                        $adjust = app(\App\Services\Payments\EffectivePaymentStatusResolver::class)
                            ->activityFilterAdjustments($activity);
                        $query->orWhereHas('enquiry', function ($lead) use ($activity, $adjust) {
                            $latest = DB::table('lead_followups as activity')->select('activity.status')
                                ->whereColumn('activity.lead_id', 'leads.id')
                                ->orderByDesc('activity.created_at')->orderByDesc('activity.id')->limit(1);
                            $lead->whereRaw('('.$latest->toSql().') in ('.implode(',', array_fill(0, count($activity), '?')).')', $activity);
                            if ($adjust['exclude'] !== []) {
                                $lead->whereNotIn('leads.id', $adjust['exclude']);
                            }
                        });
                        if ($adjust['include'] !== []) {
                            $query->orWhereHas('enquiry', fn ($lead) => $lead->whereIn('leads.id', $adjust['include']));
                        }
                    }
                }
            });
        } else {
            // Default listing includes the existing statuses
            // and Approved (8), without using payment criteria.
            // It uses the booking's BUSINESS status (same rule as
            // LeadStatusTransitionService::displayedBusinessStatus):
            // Sales/Close Follow-up (10/11) are activity entries and
            // must not hide a paid, cancelled or completed booking.
            $followupOnly = LeadFollowup::FOLLOWUP_ONLY_STATUSES;

            $ridesQuery->whereHas(
                'enquiry.leadFollowups',
                function ($followup) use ($followupOnly) {
                    $followup
                        ->whereNotIn('lead_followups.status', $followupOnly)
                        ->whereNotExists(function ($newer) use ($followupOnly) {
                            $newer->selectRaw('1')
                                ->from('lead_followups as newer_business')
                                ->whereColumn('newer_business.lead_id', 'lead_followups.lead_id')
                                ->whereNotIn('newer_business.status', $followupOnly)
                                ->where(function ($newerDate) {
                                    $newerDate
                                        ->whereColumn('newer_business.created_at', '>', 'lead_followups.created_at')
                                        ->orWhere(function ($tie) {
                                            $tie->whereColumn('newer_business.created_at', '=', 'lead_followups.created_at')
                                                ->whereColumn('newer_business.id', '>', 'lead_followups.id');
                                        });
                                });
                        })
                        ->where(function ($status) {
                            $status->whereIn('lead_followups.status', [1, 2, 3, 4, 5, 6, 7, 8])
                                // A rejected later installment (9) does not hide
                                // a booking that already has an approved payment.
                                ->orWhere(function ($rejected) {
                                    $rejected->where('lead_followups.status', LeadFollowup::STATUS_REJECTED)
                                        ->whereRaw(\App\Services\Operations\OperationsLeadEligibilityService::approvedPaymentExistsSql('lead_followups'));
                                });
                        });
                }
            );
        }

        if ($searchFilter) {
            $ridesQuery->where(function ($q) use ($searchFilter) {
                $q->whereHas('enquiry.client', function ($q2) use ($searchFilter) {
                    $q2->where('name', 'ilike', '%' . $searchFilter . '%')
                       ->orWhere('company_name', 'ilike', '%' . $searchFilter . '%')
                       ->orWhere('gst_number', 'ilike', '%' . $searchFilter . '%')
                       ->orWhere('contact_number', 'ilike', '%' . $searchFilter . '%')
                       ->orWhere('alternate_number', 'ilike', '%' . $searchFilter . '%');
                })
                ->orWhereHas('enquiry.representative', function ($q2) use ($searchFilter) {
                    $q2->where('name', 'ilike', '%' . $searchFilter . '%');
                })
                ->orWhereHas('enquiry.vouchers.invoice', function ($q2) use ($searchFilter) {
                    $q2->where('invoice_id', 'ilike', '%' . $searchFilter . '%');
                })
                ->orWhereHas('enquiry.leadVendorPayments.vendor', function ($q2) use ($searchFilter) {
                    $q2->where('name', 'ilike', '%' . $searchFilter . '%')
                       ->orWhere('email', 'ilike', '%' . $searchFilter . '%')
                       ->orWhere('contact_number', 'ilike', '%' . $searchFilter . '%');
                })
                ->orWhereHas('enquiry.leadFollowups', function ($q2) use ($searchFilter) {
                    $q2->where('service_ids', 'like', '%' . $searchFilter . '%')
                       ->orWhere('extra_service_ids', 'like', '%' . $searchFilter . '%')
                       ->orWhere('followup_note', 'ilike', '%' . $searchFilter . '%');
                });
            });
        }

        if ($nameFilter) {
            $ridesQuery->whereHas('enquiry.client', function ($q) use ($nameFilter) {
                $q->where('name', 'ilike', '%' . $nameFilter . '%');
            });
        }

        if ($phoneFilter) {
            $ridesQuery->whereHas('enquiry.client', function ($q) use ($phoneFilter) {
                $q->where('contact_number', 'ilike', '%' . $phoneFilter . '%')
                    ->orWhere('alternate_number', 'ilike', '%' . $phoneFilter . '%');
            });
        }

        if ($productFilter) {
            $ridesQuery->whereHas('enquiry', function ($q) use ($productFilter) {
                $q->where('product_ids', 'like', '%' . $productFilter . '%');
            });
        }

        if ($serviceFilter) {
            $ridesQuery->whereHas('enquiry.leadFollowups', function ($q) use ($serviceFilter) {
                $q->where('service_ids', 'like', '%' . $serviceFilter . '%');
            });
        }

        return $ridesQuery;
    }

    /**
     * Cancelled with effective approved cash, or already assessed for a customer
     * refund (which must stay payable after the ride is completed).
     */
    private function whereRefundableWithoutVoucher(Builder $rides): void
    {
        $rides->where(function ($booking) {
            $booking->whereLeadBusinessStatusIn([LeadFollowup::STATUS_CANCELLED]);
            if (Schema::hasTable('customer_refund_settlements')) {
                $booking->orWhereExists(fn ($settlement) => $settlement->selectRaw('1')
                    ->from('customer_refund_settlements')
                    ->whereColumn('customer_refund_settlements.lead_id', 'lead_rides.lead_id'));
            }
        })->whereRaw(OperationsLeadEligibilityService::approvedPaymentExistsSql('lead_rides'));
    }
}
