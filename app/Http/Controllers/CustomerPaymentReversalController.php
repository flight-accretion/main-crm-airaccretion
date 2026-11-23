<?php
namespace App\Http\Controllers;

use App\Models\{PaymentAuditTrail, LeadFollowup, UserType};
use App\Services\{CustomerPaymentReversalService, EffectiveCustomerPayments};
use Illuminate\Http\Request;

class CustomerPaymentReversalController extends Controller
{
    public function store(Request $request, string $payment, CustomerPaymentReversalService $service)
    {
        abort_unless(in_array($request->user()?->userType?->user_type, [UserType::SUPER_ADMIN, UserType::OWNER], true), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000'],
            'reference' => ['required', 'uuid'], 'amount' => ['prohibited']]);
        try {
            $reversal = $service->reverse($payment, $request->user(), $data['reason'], $data['reference']);
        } catch (\Illuminate\Database\QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505') abort(409, 'Payment or reference has already been reversed.');
            throw $exception;
        }
        $cash = app(EffectiveCustomerPayments::class)->approvedForLead($reversal->lead_id);
        $price = (float) (LeadFollowup::latestPricingSnapshot($reversal->lead_id)?->total_amount ?? 0);
        return response()->json(['success' => true, 'reversal_id' => $reversal->id,
            'payment_audit_id' => $payment, 'effective_approved' => $cash,
            'booking_amount' => $price, 'pending' => max(0, $price - $cash), 'excess' => max(0, $cash - $price)]);
    }
}
