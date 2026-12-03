<?php

namespace App\Services\Operations;

use App\Models\LeadRefund;
use App\Models\VendorRefund;
use App\Support\RefundApproval;
use App\Models\LeadVendorPayment;

class RefundSummaryService
{
    
    /**
     * Customer refunds eligible to appear in Refund Notes.
     * Includes legacy notified refunds and two-step settlements.
     */
    public function visibleCustomerRefunds()
{
    return LeadRefund::query()
        ->where(function ($query) {

            // Existing working refund workflow.
            $query->where('status', '>=', 1);

            // Include a status-0 refund only when
            // a meaningful cancellation assessment
            // has already been saved.
            $query->orWhere(function ($pending) {
                $pending
                    ->where('status', 0)
                    ->whereNotNull('original_amount')
                    ->whereNotNull('refund_amount')
                    ->whereNotNull('refund_reason')
                    ->where('refund_reason', '!=', '');
            });

            // Existing two-step settlements
            // must remain visible.
            if (
                \Illuminate\Support\Facades\Schema::hasTable(
                    'customer_refund_settlements'
                )
            ) {
                $query->orWhereIn(
                    'id',
                    \App\Models\CustomerRefundSettlement::query()
                        ->select('lead_refund_id')
                );
            }
        });
}

    /**
     * Pending customer refunds from the same eligible set
     * used by the Customer Refunds listing.
     */
    public function pendingCustomerRefunds()
    {
        return $this->visibleCustomerRefunds()
            ->whereIn('status', [0, 1]);
    }

    public function pendingCustomerRefundCount(): int
{
    $refunds = $this->visibleCustomerRefunds()
        ->whereHas('leadFollowup')
        ->get();

    $settlements = collect();

    if (
        \Illuminate\Support\Facades\Schema::hasTable(
            'customer_refund_settlements'
        )
    ) {
        $settlements = \App\Models\CustomerRefundSettlement::with(
            'transactions'
        )
            ->whereIn('lead_refund_id', $refunds->pluck('id'))
            ->get()
            ->keyBy('lead_refund_id');
    }

    $workflow = app(
        \App\Services\Rides\CustomerRefundWorkflowService::class
    );

    return $refunds
        ->filter(function ($refund) use (
            $settlements,
            $workflow
        ) {
            $settlement = $settlements->get($refund->id);

            if ($settlement) {
                $snapshot = $workflow->snapshot($settlement);

                return (float) $snapshot['remaining'] > 0;
            }

            return in_array(
                (int) $refund->status,
                [0, 1],
                true
            );
        })
        ->unique('lead_followup_id')
        ->count();
}

    /**
     * Open vendor refund payment groups.
     * One payment group is one vendor-table row.
     */
    public function pendingVendorPayments()
    {
        return LeadVendorPayment::query()
            ->whereHas('vendorRefunds', function ($query) {
                $query->where(function ($statusQuery) {
                    $statusQuery
                        ->whereNull('status')
                        ->orWhere(
                            'status',
                            '!=',
                            VendorRefund::STATUS_COMPLETED
                        );
                });
            });
    }
    public function summary(): array
    {
        $vendor = VendorRefund::query()->where(function ($query) {
            $query->whereNull('status')
                ->orWhere(
                    'status',
                    '!=',
                    VendorRefund::STATUS_COMPLETED
                );
        });

        $completed = VendorRefund::query()
            ->where('status', VendorRefund::STATUS_COMPLETED)
            ->whereNotNull('completed_at')
            ->whereColumn('completed_at', '>=', 'created_at');

        $driver = $completed->getConnection()->getDriverName();

        $duration = $driver === 'pgsql'
            ? 'EXTRACT(EPOCH FROM (completed_at - created_at)) / 86400.0'
            : (
                $driver === 'sqlite'
                    ? '(julianday(completed_at) - julianday(created_at))'
                    : 'TIMESTAMPDIFF(SECOND, created_at, completed_at) / 86400.0'
            );

        $average = $completed
            ->selectRaw("AVG($duration) AS average_days")
            ->value('average_days');

        $waiting = null;

        if (
            RefundApproval::available('lead_refunds')
            && RefundApproval::available('vendor_refunds')
        ) {
            // Count customer refunds awaiting approval.
          $customerWaiting = $this->pendingCustomerRefunds()
        ->where('approval_status', RefundApproval::PENDING)
        ->count();

            // Count vendor-payment groups awaiting approval,
            // not individual refund transactions.
            $vendorWaiting = (clone $vendor)
                ->where(
                    'approval_status',
                    RefundApproval::PENDING
                )
                ->distinct()
                ->count('lead_vendor_payment_id');

            $waiting = $customerWaiting + $vendorWaiting;
        }

        return [
            // Existing customer refund calculation.
            'customer_pending' => $this->pendingCustomerRefundCount(),

            // One row per vendor payment with an open refund.
            // Matches OperationsVendorRefundController::index().
           'vendor_pending' => $this->pendingVendorPayments()->count(),

            // Combined customer + vendor approval count.
            'waiting_approval' => $waiting,

            // Existing average refund processing duration.
            'average_days' => $average === null
                ? null
                : round((float) $average, 1),
        ];
    }
}
