<?php

namespace App\Http\Controllers;

use App\Models\LeadFollowup;
use App\Services\CustomerPaymentReversalService;
use App\Services\EffectiveCustomerPayments;
use App\Support\PaymentDeletionAccess;
use Illuminate\Http\Request;

/**
 * T-064 Delete Payment (View Lead -> Payment History). Separate from Reverse
 * Payment; actual Super Admin only (Owner excluded).
 */
class CustomerPaymentDeletionController extends Controller
{
    public function store(Request $request, string $payment, CustomerPaymentReversalService $service)
    {
        abort_unless(PaymentDeletionAccess::allows($request->user()), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000'],
            'reference' => ['required', 'uuid'], 'amount' => ['prohibited']]);
        try {
            $deletion = $service->delete($payment, $request->user(), $data['reason'], $data['reference']);
        } catch (\Illuminate\Database\QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505') {
                abort(409, 'This payment has already been deleted or reversed, or the reference was already used.');
            }
            throw $exception;
        }
        $cash = app(EffectiveCustomerPayments::class)->approvedForLead($deletion->lead_id);
        $price = (float) (LeadFollowup::latestPricingSnapshot($deletion->lead_id)?->total_amount ?? 0);

        return response()->json(['success' => true, 'deletion_id' => $deletion->id,
            'payment_audit_id' => $payment, 'effective_approved' => $cash,
            'booking_amount' => $price, 'pending' => max(0, $price - $cash), 'excess' => max(0, $cash - $price)]);
    }
}
