<?php

namespace App\Http\Controllers;

use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\Service;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Services\SidebarPendingCounts;
use Illuminate\Support\Facades\Cache;

class ExceptionalController extends Controller
{
    /**
     * Show dashboard entries where received_amount (sum of followups) > total_amount
     */
    public function index(Request $request)
{
    if (!auth()->check()) {
        return redirect()->route('login');
    }

    $validated = $request->validate([
        'from_date' => [
            'nullable',
            'date_format:Y-m-d',
        ],
        'to_date' => [
            'nullable',
            'date_format:Y-m-d',
            ...($request->filled('from_date')
    ? ['after_or_equal:from_date']
    : []),
        ],
    ]);

    $fromDate = $validated['from_date'] ?? null;
    $toDate = $validated['to_date'] ?? null;

    try {
        $query = LeadFollowup::query();

        if ($fromDate) {
            $query->where(
                'created_at',
                '>=',
                Carbon::parse($fromDate)->startOfDay()
            );
        }

        if ($toDate) {
            $query->where(
                'created_at',
                '<=',
                Carbon::parse($toDate)->endOfDay()
            );
        }

        $addedToSalesCount = $query
            ->where('added_to_sales', true)
            ->distinct()
            ->count('lead_id');

        $payments = app(
            \App\Services\ExceptionalOpenCases::class
        )->rows($fromDate, $toDate);

        $services = Service::select(
            'id',
            'service'
        )->get();

        return view(
            'admin.account.exceptional.exceptional',
            compact(
                'payments',
                'services',
                'fromDate',
                'toDate',
                'addedToSalesCount'
            )
        );

    } catch (\Throwable $e) {

        Log::error(
            'Error loading exceptional dashboard',
            [
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'exception' => $e,
            ]
        );

        abort(
            503,
            'Unable to load Exceptional Dashboard. Please try again.'
        );
    }
}

    /**
     * Show edit total amount page for a followup (edits latest followup total for that lead)
     */
    // public function editTotal($followupId)
    // {
    //     $followup = LeadFollowup::with('enquiry.client')->findOrFail($followupId);

    //     // get latest followup for this lead (we will update that)
    //     $latestFollowup = LeadFollowup::where('lead_id', $followup->lead_id)->orderBy('created_at', 'desc')->first();

    //     return view('admin.account.exceptional.edit-total', ['followup' => $followup, 'latest' => $latestFollowup]);
    // }

    /**
     * Update total amount on latest followup for the lead
     */
    public function updateTotal(Request $request, $followupId)
    {
        $request->validate([
            'total_amount' => 'required|numeric|min:0'
        ]);

        // Update the specific followup passed (not an implicitly-determined "latest"),
        // so the UI that opened the edit for that followup will reflect the change.
        $followup = LeadFollowup::findOrFail($followupId);
        $newTotal = $request->input('total_amount');
        Log::info('ExceptionalController@updateTotal: updating specific followup total', [
            'followup_id' => $followupId,
            'old_total' => $followup->total_amount,
            'new_total' => $newTotal,
        ]);

        try {
            $followup->total_amount = $newTotal;
            // An explicit ₹0 set here is an authoritative price revision, not a
            // zero-value note: mark it so Exceptional and Accounts both honour
            // it (LeadFollowup::hasAuthoritativeOverpaymentTotal). Positive
            // totals are authoritative already; the marker is left unchanged.
            if ((float) $newTotal === 0.0) {
                $followup->pricing_revision = true;
            }
            $saved = $followup->save();
            Log::info('ExceptionalController@updateTotal: save result', ['followup_id' => $followupId, 'saved' => $saved]);
        } catch (\Throwable $e) {
            Log::error('ExceptionalController@updateTotal: save failed', ['error' => $e->getMessage(), 'followupId' => $followupId]);
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Failed to update total: ' . $e->getMessage()], 500);
            }
            return redirect()->back()->with('error', 'Failed to update total.');
        }

        // If this was an AJAX/JSON request, return JSON so client-side JS can handle it
        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Total amount updated successfully.',
                'followup' => $followup
            ], 200);
        }

        return redirect()->route('admin.account.exceptional')->with('success', 'Total amount updated successfully.');
    }

    /**
     * Create a refund note for excess payment without canceling the followup
     */
    public function createRefundNote(Request $request)
    {
        if (!auth()->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $request->validate([
                'followup_id' => 'required|exists:lead_followups,id',
                'refund_amount' => 'required|numeric|min:0.01',
                'refund_reason' => 'nullable|string',
            ]);

            $followupId = $request->input('followup_id');
            $refundAmount = (float) $request->input('refund_amount');
            $refundReason = $request->input('refund_reason', 'Excess payment refund from exceptional dashboard');

            DB::beginTransaction();
            $followup = LeadFollowup::with('enquiry')
                ->whereKey($followupId)
                ->lockForUpdate()
                ->firstOrFail();
            $originalAmount = (float) ($followup->total_amount ?? 0);

            $existingRefund = \App\Models\LeadRefund::where('lead_followup_id', $followupId)
                ->lockForUpdate()
                ->first();

            if ($existingRefund) {
                DB::commit();
                Log::info('Refund note already exists for followup', ['followup_id' => $followupId, 'refund_id' => $existingRefund->id]);
                return response()->json([
                    'success' => true,
                    'message' => 'Refund note already exists',
                    'refund_id' => $existingRefund->id,
                    'followup_id' => $followupId
                ]);
            }

            $leadFollowupIds = LeadFollowup::query()
                ->where('lead_id', $followup->lead_id)
                ->lockForUpdate()
                ->pluck('id');
            $approvedReceived = (float) PaymentAuditTrail::query()
                ->whereIn('lead_followup_id', $leadFollowupIds)
                ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                ->sum('paid_amount');
            $availableExcess = max(0, $approvedReceived - $originalAmount);

            if ($refundAmount > $availableExcess) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Refund amount exceeds the available excess payment.',
                ], 422);
            }

            // Create new refund note
            $refund = \App\Models\LeadRefund::create([
                'id' => \Illuminate\Support\Str::uuid()->toString(),
                'lead_followup_id' => $followupId,
                'original_amount' => $originalAmount,
                'refund_amount' => $refundAmount,
                'refund_reason' => $refundReason,
                'status' => 0, // Pending status
            ]);

            DB::commit();

            Log::info('Refund note created from exceptional dashboard', [
                'refund_id' => $refund->id,
                'followup_id' => $followupId,
                'refund_amount' => $refundAmount,
                'original_amount' => $originalAmount
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Refund note created successfully',
                'refund_id' => $refund->id,
                'followup_id' => $followupId
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            Log::error('Validation failed in createRefundNote', ['errors' => $e->errors()]);
            return response()->json([
                'success' => false,
                'message' => $e->validator->errors()->first()
            ], 422);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            Log::error('Error creating refund note from exceptional dashboard: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error creating refund note: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * "Add to Sales" action from the Exceptional Dashboard.
     *
     * Business rule:
     *   - Service amount (total_amount) = ₹35,000  → currently in achieved sales
     *   - Client paid (received_amount)  = ₹40,000  → ₹5,000 extra sitting in exceptional
     *   - Admin decides NOT to refund the extra ₹5,000
     *   - We set total_amount = received_amount (₹40,000) so that the full amount
     *     now flows into the DashboardController achieved calculation.
     *   - We flag added_to_sales = true so the button permanently switches to a
     *     "done" state across page reloads.
     */
    public function addToSales(Request $request, $followupId)
    {
        if (!auth()->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $followup = LeadFollowup::findOrFail($followupId);

            // Guard: already processed
            if ($followup->added_to_sales) {
                return response()->json([
                    'success' => false,
                    'message' => 'This entry has already been added to sales.',
                ], 422);
            }

            $oldTotal = (float) ($followup->total_amount ?? 0);

            // ── Compute effectiveReceived the same way index() does ──────────────
            // The displayed "Received" on the dashboard is NOT simply followup->received_amount;
            // it is the sum of approved PaymentAuditTrail entries for ALL followups of this lead.
            // Reading just the raw column would give the wrong number (often = total_amount).
            $allFollowupIds = LeadFollowup::where('lead_id', $followup->lead_id)->pluck('id');

            $approvedTotal = PaymentAuditTrail::whereIn('lead_followup_id', $allFollowupIds)
                ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                ->sum('paid_amount');

            $followupReceivedSum = LeadFollowup::whereIn('id', $allFollowupIds)->sum('received_amount');

            // Mirror index(): prefer approved audit total; fall back to followup sum for older data
            // A reversed payment is still audited history: never fall back to
            // the raw received_amount sum just because the scope hides it.
            $hasAudits = PaymentAuditTrail::withReversed()->whereIn('lead_followup_id', $allFollowupIds)->exists();
            $effectiveReceived = $hasAudits ? (float) $approvedTotal : (float) $followupReceivedSum;

            $extraAmount = $effectiveReceived - $oldTotal;   // e.g. ₹31k - ₹26.5k = ₹4.5k

            if ($extraAmount <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'No extra amount found to add to sales.',
                ], 422);
            }

            // Update total_amount to effectiveReceived so the dashboard picks up the full amount.
            $followup->total_amount   = $effectiveReceived;
            $followup->added_to_sales = true;
            $followup->save();

            Log::info('ExceptionalController@addToSales: extra amount accepted into sales', [
                'followup_id'       => $followupId,
                'old_total'         => $oldTotal,
                'new_total'         => $effectiveReceived,
                'approved_audit'    => $approvedTotal,
                'extra_added'       => $extraAmount,
                'added_by'          => auth()->id(),
            ]);

            return response()->json([
                'success'     => true,
                'message'     => 'Extra ₹' . number_format($extraAmount, 2) . ' has been added to sales.',
                'followup_id' => $followupId,
                'new_total'   => $effectiveReceived,
                'extra_added' => $extraAmount,
            ]);

        } catch (\Exception $e) {
            Log::error('ExceptionalController@addToSales: error', [
                'followup_id' => $followupId,
                'error'       => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error adding to sales: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function pendingBadgeCount(Request $request, SidebarPendingCounts $counts)
{
    $cacheKey = 'crm:sidebar:exceptional:pending:v1';
    $count = Cache::get($cacheKey);

    if (
        $count === null
        && Cache::add($cacheKey . ':refreshing', true, 90)
    ) {
        $count = $counts->countFor($request->user(), 'exceptional');

        if ($count !== null) {
            Cache::put($cacheKey, $count, 90);
        }
    }

    return response()->json([
        'count' => $count,
    ])->header('Cache-Control', 'private, no-store');
}
}
