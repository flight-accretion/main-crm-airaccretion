<?php

namespace App\Services\Operations;

use App\Models\CustomerRefundSettlement;
use App\Models\LeadRefund;
use App\Models\LeadVendorPayment;
use App\Models\OperationCase;
use App\Models\User;
use App\Models\VendorRefund;
use App\Services\Rides\CustomerRefundWorkflowService;
use Illuminate\Support\Facades\Schema;

/**
 * A lead has ONE shared open Operations refund case for its customer and
 * vendor refunds. It may only complete when neither side is outstanding,
 * whichever side finishes last.
 */
class RefundCaseCompletionService
{
    private CustomerRefundWorkflowService $workflow;
    private OperationCaseService $cases;

    public function __construct(CustomerRefundWorkflowService $workflow, OperationCaseService $cases)
    {
        $this->workflow = $workflow;
        $this->cases = $cases;
    }

    public function customerOutstanding(string $leadId): bool
    {
        $refunds = LeadRefund::query()
            ->whereHas('leadFollowup', fn ($query) => $query->where('lead_id', $leadId));

        if (Schema::hasTable('customer_refund_settlements')) {
            $settlement = CustomerRefundSettlement::with('transactions')->where('lead_id', $leadId)->first();
            if ($settlement) {
                if ((float) $this->workflow->snapshot($settlement)['remaining'] > 0) {
                    return true;
                }
                $refunds->where('id', '!=', $settlement->lead_refund_id);
            }
        }

        // Pending and rejected refunds both stay unresolved until completed or
        // cancelled. A zero refund owes the customer nothing.
        return $refunds->whereIn('status', [0, 1])->where('refund_amount', '>', 0)->exists();
    }

    /** Vendor refunds are settled only by the manual Mark Done. */
    public function vendorOutstanding(string $leadId): bool
    {
        if (!Schema::hasTable('vendor_refunds') || !Schema::hasTable('lead_vendor_payments')) {
            return false;
        }

        return LeadVendorPayment::query()
            ->where('lead_id', $leadId)
            ->whereHas('vendorRefunds', fn ($query) => $query->where(function ($open) {
                $open->whereNull('status')->orWhere('status', '!=', VendorRefund::STATUS_COMPLETED);
            }))
            ->exists();
    }

    public function settled(string $leadId): bool
    {
        return !$this->customerOutstanding($leadId) && !$this->vendorOutstanding($leadId);
    }

    public function completeIfSettled(string $leadId, ?User $actor, string $note): bool
    {
        if (!$actor || !Schema::hasTable('operation_cases') || !$this->settled($leadId)) {
            return false;
        }

        $case = OperationCase::query()
            ->where('lead_id', $leadId)
            ->where('type', OperationCase::TYPE_REFUND)
            ->whereNull('completed_at')
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->first();

        if (!$case) {
            return false;
        }

        $this->cases->complete($case, $actor, $note);

        return true;
    }
}
