<?php
namespace App\Services;

use App\Models\{CustomerPaymentReversal, Lead, LeadFollowup, PaymentAuditTrail, User, UserType};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CustomerPaymentReversalService
{
    public function reverse(string $paymentId, User $actor, string $reason, string $reference): CustomerPaymentReversal
    {
        abort_unless(\App\Support\PaymentApprovalAccess::allows($actor), 403);
        abort_unless(app(EffectiveCustomerPayments::class)->available(), 503, 'Payment reversal migration is not available.');
        abort_unless(mb_strlen(trim($reason)) >= 10 && mb_strlen($reason) <= 2000, 422, 'A correction reason of 10 to 2000 characters is required.');
        return DB::transaction(function () use ($paymentId, $actor, $reason, $reference) {
            $payment = PaymentAuditTrail::withReversed()->findOrFail($paymentId);
            $followup = LeadFollowup::findOrFail($payment->lead_followup_id);
            // Same parent lock is taken by financial deletion and the database reversal trigger.
            Lead::whereKey($followup->lead_id)->lockForUpdate()->firstOrFail();
            $payment = PaymentAuditTrail::withReversed()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            $existing = CustomerPaymentReversal::where('payment_audit_id', $paymentId)->first();
            // T-064: a deleted payment cannot be reversed (same 409; clearer message).
            abort_if($existing?->isDeletion(), 409, 'This payment has been deleted and cannot be reversed.');
            abort_if($existing !== null, 409, 'This installment is already reversed.');
            abort_if(CustomerPaymentReversal::where('reference', $reference)->exists(), 409, 'This reference has already been used.');
            abort_unless((int) $payment->payment_status === PaymentAuditTrail::STATUS_APPROVED && (float) $payment->paid_amount > 0, 422, 'Only a positive approved installment can be reversed.');
            return CustomerPaymentReversal::create([
                'id' => (string) Str::uuid(), 'payment_audit_id' => $paymentId,
                'lead_id' => $followup->lead_id, 'amount' => $payment->paid_amount,
                'reason' => $reason, 'actor_id' => $actor->id, 'reference' => $reference,
                'created_at' => now(), 'context' => ['actor_role' => $actor->userType->user_type,
                    'original_paid_date' => $payment->paid_date?->toIso8601String(),
                    'original_payment_status' => $payment->payment_status],
            ]);
        });
    }

    /**
     * T-064 Delete Payment (View Lead -> Payment History), actual Super Admin only.
     *
     * Logical deletion: the original approved audit row is kept untouched and a
     * row with context.action = deletion is written to the same immutable
     * ledger. The ledger's unique payment_audit_id makes delete and reverse
     * mutually exclusive (no double deduction), and every effective-payment
     * reader already excludes ledgered installments. Like a reversal, the
     * correction is dated now, so it lands in the month it is performed.
     */
    public function delete(string $paymentId, User $actor, string $reason, string $reference): CustomerPaymentReversal
    {
        abort_unless(\App\Support\PaymentDeletionAccess::allows($actor), 403);
        abort_unless(app(EffectiveCustomerPayments::class)->available(), 503, 'Payment reversal migration is not available.');
        abort_unless(mb_strlen(trim($reason)) >= 10 && mb_strlen($reason) <= 2000, 422, 'A deletion reason of 10 to 2000 characters is required.');
        return DB::transaction(function () use ($paymentId, $actor, $reason, $reference) {
            $payment = PaymentAuditTrail::withReversed()->findOrFail($paymentId);
            $followup = LeadFollowup::findOrFail($payment->lead_followup_id);
            // Lead lock first, then payment: the order used by approval, refund and reversal.
            Lead::whereKey($followup->lead_id)->lockForUpdate()->firstOrFail();
            $payment = PaymentAuditTrail::withReversed()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            $existing = CustomerPaymentReversal::where('payment_audit_id', $paymentId)->first();
            abort_if($existing?->isDeletion(), 409, 'This payment has already been deleted.');
            abort_if($existing !== null, 409, 'This payment has already been reversed and cannot be deleted.');
            abort_if(CustomerPaymentReversal::where('reference', $reference)->exists(), 409, 'This reference has already been used.');
            abort_unless((int) $payment->payment_status === PaymentAuditTrail::STATUS_APPROVED && (float) $payment->paid_amount > 0, 422, 'Only a positive approved payment can be deleted.');
            // A customer refund (settlement from its assessment onward, or a processed /
            // approved legacy refund) was computed on the current receipts: resolve it first.
            abort_if($this->customerRefundRecorded($followup->lead_id), 409,
                'A customer refund (processed, approved or still pending approval) is recorded for this booking. Resolve the customer refund before deleting a payment.');
            return CustomerPaymentReversal::create([
                'id' => (string) Str::uuid(), 'payment_audit_id' => $paymentId,
                'lead_id' => $followup->lead_id, 'amount' => $payment->paid_amount,
                'reason' => $reason, 'actor_id' => $actor->id, 'reference' => $reference,
                'created_at' => now(), 'context' => ['action' => CustomerPaymentReversal::ACTION_DELETION,
                    'actor_role' => $actor->userType->user_type,
                    'original_paid_date' => $payment->paid_date?->toIso8601String(),
                    'original_payment_status' => $payment->payment_status,
                    'original_payment_reference' => $payment->payment_reference ?? null],
            ]);
        });
    }

    /**
     * Delete Payment refund guard: a two-step refund settlement exists (created
     * at assessment), or a legacy refund exists that is not a rejected request
     * without payment evidence: processed (partly or fully), approved, still
     * pending / awaiting approval, or rejected but with a proof, refund date or
     * refund invoice (confirmed 2026-12-11). Refund rows are only read.
     */
    private function customerRefundRecorded(string $leadId): bool
    {
        if (Schema::hasTable('customer_refund_settlements')
            && DB::table('customer_refund_settlements')->where('lead_id', $leadId)->exists()) {
            return true;
        }

        if (!Schema::hasTable('lead_refunds')) {
            return false;
        }

        $refunds = DB::table('lead_refunds')
            ->whereIn('lead_followup_id', DB::table('lead_followups')->select('id')->where('lead_id', $leadId));

        if (!Schema::hasColumn('lead_refunds', 'approval_status')) {
            return $refunds->exists();
        }

        // Only a rejected request with no payment evidence is exempt. Approval
        // never blocks "Mark as done", so a rejected row can still carry a
        // proof, a refund date or a refund invoice: those keep blocking.
        $hasInvoiceColumn = Schema::hasColumn('lead_refunds', 'refund_invoice_id');

        return $refunds->where(function ($query) use ($hasInvoiceColumn) {
            $query->whereNull('status')
                ->orWhere('status', '<>', 0)
                ->orWhereNull('approval_status')
                ->orWhere('approval_status', '<>', \App\Support\RefundApproval::REJECTED)
                ->orWhere(fn ($q) => $q->whereNotNull('refund_proof')->where('refund_proof', '<>', ''))
                ->orWhereNotNull('refund_date');
            if ($hasInvoiceColumn) {
                $query->orWhere(fn ($q) => $q->whereNotNull('refund_invoice_id')->where('refund_invoice_id', '<>', ''));
            }
        })->exists();
    }
}
