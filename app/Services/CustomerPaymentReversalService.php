<?php
namespace App\Services;

use App\Models\{CustomerPaymentReversal, Lead, LeadFollowup, PaymentAuditTrail, User, UserType};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerPaymentReversalService
{
    public function reverse(string $paymentId, User $actor, string $reason, string $reference): CustomerPaymentReversal
    {
        abort_unless(in_array($actor->userType?->user_type, [UserType::SUPER_ADMIN, UserType::OWNER], true), 403);
        abort_unless(app(EffectiveCustomerPayments::class)->available(), 503, 'Payment reversal migration is not available.');
        abort_unless(mb_strlen(trim($reason)) >= 10 && mb_strlen($reason) <= 2000, 422, 'A correction reason of 10 to 2000 characters is required.');
        return DB::transaction(function () use ($paymentId, $actor, $reason, $reference) {
            $payment = PaymentAuditTrail::withReversed()->findOrFail($paymentId);
            $followup = LeadFollowup::findOrFail($payment->lead_followup_id);
            // Same parent lock is taken by financial deletion and the database reversal trigger.
            Lead::whereKey($followup->lead_id)->lockForUpdate()->firstOrFail();
            $payment = PaymentAuditTrail::withReversed()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            abort_if(CustomerPaymentReversal::where('payment_audit_id', $paymentId)->exists(), 409, 'This installment is already reversed.');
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
}
