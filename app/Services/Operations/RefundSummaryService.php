<?php

namespace App\Services\Operations;

use App\Models\LeadRefund;
use App\Models\VendorRefund;
use App\Support\RefundApproval;
use App\Models\LeadVendorPayment;
use App\Models\CustomerRefundSettlement;
use App\Services\Rides\CustomerRefundWorkflowService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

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

    /** Open customer refunds with money still owed, excluding rejected ones. */
    public function actionableCustomerRefunds(?Collection $followupIds = null): Collection
    {
        return $this->openCustomerRefunds($followupIds)
            ->reject(fn (LeadRefund $refund) => $refund->approval_status === RefundApproval::REJECTED);
    }

    /** Rejected customer refunds that still need a decision or reassessment. */
    public function rejectedCustomerRefunds(?Collection $followupIds = null): Collection
    {
        return $this->openCustomerRefunds($followupIds)
            ->filter(fn (LeadRefund $refund) => $refund->approval_status === RefundApproval::REJECTED);
    }

    /**
     * Count, outstanding amount and oldest date of the same rows the Refund
     * Queue lists as pending.
     */
    public function pendingCustomerRefundTotals(): array
    {
        $refunds = $this->actionableCustomerRefunds();

        return [
            'count' => $refunds->count(),
            'amount' => round((float) $refunds->sum('outstanding_amount'), 2),
            'oldest' => $refunds->min('created_at'),
        ];
    }

    private function openCustomerRefunds(?Collection $followupIds): Collection
    {
        $visible = $this->visibleCustomerRefunds()->whereHas('leadFollowup')
            ->when($followupIds !== null, fn ($query) => $query->whereIn('lead_followup_id', $followupIds))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $settlements = Schema::hasTable('customer_refund_settlements')
            ? CustomerRefundSettlement::with('transactions')
                ->whereIn('lead_followup_id', $visible->pluck('lead_followup_id')->unique())
                ->get()->keyBy('lead_followup_id')
            : collect();
        $workflow = app(CustomerRefundWorkflowService::class);

        return $visible->groupBy('lead_followup_id')
            ->map(function (Collection $refunds, $followupId) use ($settlements, $workflow) {
                $settlement = $settlements->get($followupId);
                $refund = $settlement
                    ? $refunds->firstWhere('id', $settlement->lead_refund_id)
                    : $refunds->first();

                if (!$refund) {
                    return null;
                }

                $position = $workflow->position($refund, $settlement);

                if (!in_array($position['numeric_status'], [0, 1], true) || $position['outstanding'] <= 0) {
                    return null;
                }

                // Read-only display value; the model is never saved from here.
                return $refund->setAttribute('outstanding_amount', $position['outstanding']);
            })->filter();
    }

    public function pendingCustomerRefundCount(): int
    {
        return $this->actionableCustomerRefunds()->count();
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
            $customerWaiting = $this->actionableCustomerRefunds()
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

            'customer_rejected' => $this->rejectedCustomerRefunds()->count(),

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
