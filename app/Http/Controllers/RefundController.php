<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\LeadRefund;
use App\Models\CustomerRefundSettlement;
use App\Models\LeadRide;
use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\Service;
use App\Models\ExtraService;
use App\Models\Voucher;
use App\Models\Invoice;
use App\Services\LeadStatusTransitionService;
use App\Services\Operations\RefundCaseCompletionService;
use App\Services\Reports\ProfitLossSummaryService;
use App\Services\Rides\LegacyCustomerRefundGuard;
use App\Support\RefundApproval;
use App\Support\RefundRideLink;
use App\Support\ServiceDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;
use App\Models\UserType;
use App\Support\SafeUploadName;

class RefundController extends Controller
{
    /**
     * Display refund notes listing
     */
    public function index(Request $request)
    {
        if (!auth()->user()) {
            return redirect()->route('login');
        }
        try {
            // Get query parameters for filtering
            $serviceDate = $request->input('service_date');
            $refundDateFilter = $request->input('refund_date');
            $followupIdFilter = $request->input('followup_id');
            $nameFilter = $request->input('name');
            $emailFilter = $request->input('email');
            $phoneFilter = $request->input('phone');
            $staffFilter = $request->input('staff');
            $serviceIdFilter = $request->input('service_id');
            $productFilter = $request->input('product');
            // For direct links from exceptional dashboard

            // Show leads in Refund Notes ONLY when email/WA was sent (status >= 1):
            // status=0 = just created (never sent) — NOT shown
            // status=1 = notifications sent, pending processing — shown in PENDING tab
            // status=2 = marked as done — shown in COMPLETE tab
            // Save Changes alone does NOT make a lead appear here (it saves with status=0)
            // Only popup OK click (which calls sendRefundEmail → status=1) makes it appear
            $hasTwoStepSettlements = Schema::hasTable('customer_refund_settlements');
            $query = LeadFollowup::with([
                'enquiry.client',
                'enquiry.representative',
                'enquiry.rideSegments'
            ])
                ->whereHas('refunds', function ($refundQ) {
                $refundQ->whereIn(
                    'id',
                    app(\App\Services\Operations\RefundSummaryService::class)
                        ->visibleCustomerRefunds()
                        ->select('id')
                );
              })
                ->orderBy('created_at', 'desc');

            // Apply filters
            if ($serviceDate) {
                $query->whereHas('enquiry.rideSegments', function ($q) use ($serviceDate) {
                    $q->whereDate('from_date', $serviceDate)
                        ->where(fn ($dated) => $dated->whereNull('is_tba')->orWhere('is_tba', false));
                });
            }

           if ($refundDateFilter) {
            $query->whereHas('refunds', function ($q) use ($refundDateFilter) {
                $q->whereDate('refund_date', $refundDateFilter);
            });
        }

            if ($nameFilter) {
                $query->whereHas('enquiry.client', function ($q) use ($nameFilter) {
                    $q->where('name', 'like', '%' . $nameFilter . '%');
                });
            }

            if ($emailFilter) {
                $query->whereHas('enquiry.client', function ($q) use ($emailFilter) {
                    $q->where('email', 'like', '%' . $emailFilter . '%');
                });
            }

            if ($phoneFilter) {
                $query->whereHas('enquiry.client', function ($q) use ($phoneFilter) {
                    $q->where('contact_number', 'like', '%' . $phoneFilter . '%')
                        ->orWhere('alternate_number', 'like', '%' . $phoneFilter . '%');
                });
            }

            if ($staffFilter) {
                $query->whereHas('enquiry.representative', function ($q) use ($staffFilter) {
                    $q->where('name', 'like', '%' . $staffFilter . '%');
                });
            }

            $validated = $request->validate([
                'service_id' => ['nullable', 'uuid', 'exists:services,id'],
            ]);
            $serviceIdFilter = $validated['service_id'] ?? null;

           
            if ($serviceIdFilter) {
                $query->whereJsonContains(
                    'service_ids',
                    (string) $serviceIdFilter
                );
            }

            
            if ($productFilter) {
                $serviceIds = Service::query()
                    ->where('service', 'ilike', '%' . $productFilter . '%')
                    ->pluck('id');

                $extraServiceIds = ExtraService::query()
                    ->where('extra_service', 'ilike', '%' . $productFilter . '%')
                    ->pluck('id');

                $query->where(function ($q) use (
                    $serviceIds,
                    $extraServiceIds
                ) {
                    foreach ($serviceIds as $id) {
                        $q->orWhereJsonContains(
                            'service_ids',
                            (string) $id
                        );
                    }

                    foreach ($extraServiceIds as $id) {
                        $q->orWhereJsonContains(
                            'extra_service_ids',
                            (string) $id
                        );
                    }

                    if (
                        $serviceIds->isEmpty()
                        && $extraServiceIds->isEmpty()
                    ) {
                        $q->whereRaw('1 = 0');
                    }
                });
            }

            // Filter by specific followup_id if provided (from exceptional dashboard link)
            if ($followupIdFilter) {
                $query->where('id', $followupIdFilter);
            }

            $rides = $query->get();

            // Deduplicate by lead_id: keep only the latest followup per lead
            // This prevents multiple cancelled followups for the same lead from appearing as duplicates
            $seenLeadIds = [];
           
           $rides = $rides->filter(function ($ride) use (
                &$seenLeadIds
            ) {
                // Only include if refund is notified (status>=1: email/WA sent via popup OK)
               
                $hasRefund = app(
                    \App\Services\Operations\RefundSummaryService::class
                )
                    ->visibleCustomerRefunds()
                    ->where('lead_followup_id', $ride->id)
                    ->exists();

                if ($hasRefund) {
                    return true;
                }
                // For cancelled followups without refunds, only show one per lead
                if (isset($seenLeadIds[$ride->lead_id])) {
                    return false; // Already seen this lead_id, skip duplicate
                }
                $seenLeadIds[$ride->lead_id] = true;
                return true;
            });

            // Select the refund for the requested tab,
// not simply the newest refund on a follow-up.
$requestedStatus = $request->input(
    'refund_status',
    'pending'
);

            if (!in_array($requestedStatus, ['pending', 'rejected', 'complete'], true)) {
                $requestedStatus = 'pending';
            }
            $refundSummaryService = app(\App\Services\Operations\RefundSummaryService::class);
            $actionableRefunds = match ($requestedStatus) {
                'complete' => null,
                'rejected' => $refundSummaryService->rejectedCustomerRefunds($rides->pluck('id')),
                default => $refundSummaryService->actionableCustomerRefunds($rides->pluck('id')),
            };

            // Transform data for refund notes
            $refundsData = [];
            $refundProducts = \App\Models\Product::pluck('product', 'id');
            foreach ($rides as $ride) {
                if ($actionableRefunds !== null && !$actionableRefunds->has($ride->id)) {
                    continue;
                }

                $lead = $ride->enquiry;
                $client = $lead->client ?? null;
                // $ride is a LeadFollowup with status = 2 (cancelled)

                // Get service names
                $serviceNames = [];
                if ($ride->service_ids) {
                    $serviceIds = is_array($ride->service_ids)
                        ? $ride->service_ids
                        : json_decode($ride->service_ids, true);
                    if ($serviceIds) {
                        $serviceNames = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
                    }
                }

                // Calculate amounts
                // Prefer approved payment amounts from PaymentAuditTrail when available.
                // First check for approved audit entries for this followup, then fall back to sum of approved audits for the whole lead.
                $approvedForThisFollowup = 0;
                $approvedForLead = 0;
                try {
                    if ($ride && $ride->id) {
                        $approvedForThisFollowup = (float) PaymentAuditTrail::where('lead_followup_id', $ride->id)
                            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                            ->sum('paid_amount');
                    }
                    if ($lead) {
                        $followupIds = $lead->leadFollowups()->pluck('id')->toArray();
                        if (!empty($followupIds)) {
                            $approvedForLead = (float) PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
                                ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                                ->sum('paid_amount');
                        }
                    }
                } catch (\Exception $e) {
                    Log::warning('Error computing approved payment sums for refund listing: ' . $e->getMessage(), ['lead_id' => $ride->lead_id ?? null]);
                }

                // Determine total amount to display: prefer existing refund.original_amount, then approved for this followup, then approved sum for lead, then ride total_amount
                $totalAmount = (float) ($ride->total_amount ?? 0);
                $receivedAmount = 0;

                // Get total received amount from payment history
                $paymentHistory = $lead->leadFollowups()
                    ->whereNotNull('received_amount')
                    ->where('received_amount', '>', 0)
                    ->get();

                // Approved, non-reversed customer cash only. Summing
                // received_amount counted approval/rejection child rows and
                // pending/rejected submissions as collected cash.
                $receivedAmount = app(\App\Services\EffectiveCustomerPayments::class)
                    ->approvedForLead((string) $lead->id);

              // Eligibility, refund date, tab status and actions
// must all refer to the same refund ID.
$visibleQuery = app(
    \App\Services\Operations\RefundSummaryService::class
)
    ->visibleCustomerRefunds()
    ->where('lead_followup_id', $ride->id);

if ($actionableRefunds !== null) {
    $visibleQuery->whereKey($actionableRefunds->get($ride->id)->id);
}

if ($refundDateFilter) {
    $visibleQuery->whereDate(
        'refund_date',
        $refundDateFilter
    );
}

$existingRefund = null;
$customerSettlement = null;
$settlementSnapshot = null;

foreach (
    $visibleQuery
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->get() as $candidate
) {
    $candidateSettlement = $hasTwoStepSettlements
        ? CustomerRefundSettlement::with('transactions')
            ->where('lead_id', $ride->lead_id)
            ->where('lead_followup_id', $ride->id)
            ->where('lead_refund_id', $candidate->id)
            ->first()
        : null;

    $candidateSnapshot = $candidateSettlement
        ? app(
            \App\Services\Rides\CustomerRefundWorkflowService::class
        )->snapshot($candidateSettlement)
        : null;

  $candidateStatus = $candidateSnapshot
    ? (
        (float) $candidateSnapshot['remaining'] <= 0
            ? 2
            : (
                (float) $candidateSnapshot['already_refunded'] > 0
                    ? 1
                    : 0
            )
    )
    : (int) $candidate->status;

if ($requestedStatus === 'complete') {
    if ($candidateStatus !== 2) {
        continue;
    }
} elseif (!in_array($candidateStatus, [0, 1], true)) {
    continue;
}

    $existingRefund = $candidate;
    $customerSettlement = $candidateSettlement;
    $settlementSnapshot = $candidateSnapshot;

    break;
}

if (!$existingRefund) {
    continue;
}

                $refundStatus = $settlementSnapshot
                    ? $settlementSnapshot['label']
                    : (
                        $existingRefund
                            ? $this->getRefundStatusText($existingRefund->status)
                            : 'pending'
                    );

                $refundAmount = $receivedAmount; // Default refund amount
                $refundDate = null;

                if ($existingRefund) {

                $refundStatus = $settlementSnapshot
                    ? $settlementSnapshot['label']
                    : $this->getRefundStatusText($existingRefund->status);

                $refundAmount = $settlementSnapshot
                    ? $settlementSnapshot['remaining']
                    : $existingRefund->refund_amount;

                $refundDate = $existingRefund->refund_date;
                    // If an original_amount was stored on the refund previously, prefer that for display
                    if (!empty($existingRefund->original_amount)) {
                        $totalAmount = (float) $existingRefund->original_amount;
                    }
                } else {
                    // No existing refund - prefer approved amounts if present
                    if (!empty($approvedForThisFollowup) && $approvedForThisFollowup > 0) {
                        $totalAmount = (float) $approvedForThisFollowup;
                    } elseif (!empty($approvedForLead) && $approvedForLead > 0) {
                        $totalAmount = (float) $approvedForLead;
                    }
                }


                // Get service date from first ride segment if available
                $serviceDateInfo = ServiceDate::forLead($lead);

                // try to find voucher and invoice for this lead
                $invoiceIdValue = null;
                try {
                    $voucherForLead = \App\Models\Voucher::where('lead_id', $ride->lead_id)->first();
                    if ($voucherForLead) {
                        $inv = \App\Models\Invoice::where('voucher_id', $voucherForLead->id)->first();
                        if ($inv) $invoiceIdValue = $inv->invoice_id;
                    }
                } catch (\Exception $e) {
                    // ignore lookup errors and leave invoice id null
                    Log::warning('Error fetching related invoice for refund listing: ' . $e->getMessage(), ['lead_id' => $ride->lead_id]);
                }

                $staffName = 'N/A';
                if ($lead && $lead->representative) {
                    $staffName = $lead->representative->name ?? 'N/A';
                }

                // Distinct Assessed / Paid / Outstanding / Status (shared rule).
                $refundPosition = app(\App\Services\Rides\CustomerRefundWorkflowService::class)->position(
                    $existingRefund,
                    $customerSettlement,
                    \App\Services\Rides\CustomerRefundWorkflowService::cents($receivedAmount)
                );

                $rideCompleted = app(LeadStatusTransitionService::class)
                    ->displayedBusinessStatus($lead) === LeadFollowup::STATUS_RIDE_COMPLETED;
                $isOpenLegacy = !$customerSettlement && $requestedStatus !== 'complete';
                // Same check the mark-as-done endpoint runs.
                $completionBlock = $isOpenLegacy
                    ? app(LegacyCustomerRefundGuard::class)->completionBlock((string) $lead->id, $existingRefund, $rideCompleted)
                    : null;

                $refundsData[] = [
                    'completion_block' => $completionBlock['message'] ?? null,
                    'can_decide' => $requestedStatus !== 'complete'
                        && RefundApproval::available('lead_refunds')
                        // Records from before approval tracking need a decision only
                        // when the ride was completed before the refund was paid.
                        && ($existingRefund->approval_status !== null || $rideCompleted),
                    'ride_status_url' => $customerSettlement && $requestedStatus !== 'complete'
                        ? RefundRideLink::url((string) $lead->id, RefundRideLink::CUSTOMER)
                        : null,
                    'ride_completed' => $rideCompleted,
                    'has_ride' => $lead->rideSegments->isNotEmpty(),
                    'service_date_label' => $serviceDateInfo['label'],
                    'refund_assessed' => $refundPosition['assessed'],
                    'refund_paid' => $refundPosition['paid'],
                    'refund_outstanding' => $refundPosition['outstanding'],
                    'refund_status_label' => $refundPosition['status'],
                    'refund_stale' => $refundPosition['stale'],
                    'id' => $ride->id,
                    'lead_id' => $ride->lead_id,
                    'invoice_id' => $invoiceIdValue,
                    'client_name' => $client ? $client->name : 'N/A',
                    'client_email' => $client ? $client->email : 'N/A',
                    'contact_number' => $client ? $client->contact_number : 'N/A',
                    'staff_name' => $staffName,
                    'service_date' => $serviceDateInfo['date'],
                    'service_names' => implode(', ', $serviceNames),
                    'product_names' => collect($lead?->product_ids_array ?? [])->map(fn ($id) => $refundProducts[$id] ?? null)->filter()->implode(', '),
                    'pending_since' => $existingRefund?->created_at,
                    'original_amount' => $totalAmount,
                    'refund_amount' => $refundAmount,
                    'refund_date' => $refundDate ? $refundDate->format('d M Y') : null,
                    'refund_status' => $refundStatus,
                    'has_refund' => $existingRefund ? true : false,
                    'is_two_step' => $customerSettlement !== null,
                    'refund_id' => $existingRefund ? $existingRefund->id : null,
                    'followup_id' => $ride->id,
                    'remarks' => $existingRefund->remarks ?? null,
                    'approval_status' => $existingRefund->approval_status ?? null,
                 'refund_numeric_status' => $settlementSnapshot
                    ? (
                        (float) $settlementSnapshot['remaining'] <= 0
                            ? 2
                            : (
                                (float) $settlementSnapshot['already_refunded'] > 0
                                    ? 1
                                    : 0
                            )
                    )
                    : (
                        $existingRefund
                            ? (int) $existingRefund->status
                            : null
                    ),
                ];
            }

            
            //dd($refundsData);
            // Default: pending, so Accounts / Operations process them first. Rejected
            // refunds are pending by status and have their own tab.

           if ($requestedStatus === 'complete') {
                $refundsData = array_filter(
                    $refundsData,
                    fn ($item) => $item['refund_numeric_status'] === 2
                );
            } else {
                $refundsData = array_filter(
                    $refundsData,
                    fn ($item) => in_array(
                        $item['refund_numeric_status'],
                        [0, 1],
                        true
                    )
                );
            }

            // Reindex array to keep the view indexes consistent
            $refundsData = array_values($refundsData);

            // Cards summarize the same status-filtered rows currently shown.
            // $customerPendingCount = collect($refundsData)
            //     ->filter(fn ($item) => strtolower((string) ($item['refund_status'] ?? '')) !== 'completed')
            //     ->count();

            // Get services for filter dropdown
            $services = Service::select('id', 'service')->get();
            
            $refundSummary = app(
                \App\Services\Operations\RefundSummaryService::class
            )->summary();

        $refundSummary['customer_pending_scope'] = 'global';

        if ($requestedStatus === 'pending') {
            // Match the same deduplicated, filtered customer refund
            // rows that are rendered in the table.
            $refundSummary['customer_pending'] = count($refundsData);
            $refundSummary['customer_pending_scope'] = 'filtered';
        }

            // Keep the customer pending card consistent with
            // the customer refund list's current filters.
            // $refundSummary['customer_pending'] = $customerPendingCount;

          
            return view(
                'admin.pages.refund-notes.index',
                compact(
                    'refundsData',
                    'services',
                    'refundSummary'
                )
            )->with('selectedStatus', $requestedStatus);

       
            } catch (\Throwable $e) {
                Log::error('Refund Queue index failed', [
                    'exception' => $e,
                    'user_id' => auth()->id(),
                    'filters' => $request->except(['_token']),
                ]);

                abort(
                    500,
                    'Unable to load refund records. Please contact the administrator.'
                );
            }
    }

    /**
     * Show refund details for preview/edit
     */
    public function show(Request $request, $followupId)
    {
        if (!auth()->user()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        try {
            $followup = LeadFollowup::with([
                'enquiry.client.country',
                'enquiry.client.city',
                'enquiry.leadFollowups' => function ($query) {
                    $query->where('status', 2)->orderByDesc('created_at');
                },
                'enquiry.rideSegments',
                'enquiry.leadVendorPayments.vendor',
            ])->find($followupId);

            if (!$followup) {
                return response()->json(['error' => 'Followup not found'], 404);
            }

            $lead = $followup->enquiry;
            $client = $lead->client ?? null;

            // Use the exact refund selected in the queue.
            // Never load another refund belonging to this follow-up.
            $selectedRefundId = $request->query('refund_id');

            $refundQuery = app(
                \App\Services\Operations\RefundSummaryService::class
            )
                ->visibleCustomerRefunds()
                ->where('lead_followup_id', $followupId);

            if ($selectedRefundId !== null) {
                $validated = $request->validate([
                    'refund_id' => ['required', 'uuid'],
                ]);

                $existingRefund = (clone $refundQuery)
                    ->whereKey($validated['refund_id'])
                    ->first();

                if (!$existingRefund) {
                    return response()->json([
                        'success' => false,
                        'message' => 'The selected refund record was not found for this booking.',
                    ], 404);
                }
            } else {
                // Preserve existing follow-up-only detail links.
                $existingRefund = (clone $refundQuery)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->first();
            }
            $isCancelled = ($followup->status == 2);
            
            // If not cancelled and no refund exists, this is an invalid request
            if (!$isCancelled && !$existingRefund) {
                return response()->json(['error' => 'Followup is not cancelled and has no refund note'], 400);
            }

            // Get all rides for this lead
            $allRides = $lead->rideSegments ?? collect(); // Changed from 'rides' to 'rideSegments'
            
            // Use the current followup (which may or may not be cancelled)
            $latestFollowup = $followup;

            // Get service and extra service names
            $serviceNames = [];
            $extraServiceNames = [];

            if ($latestFollowup->service_ids) {
                $serviceIds = is_array($latestFollowup->service_ids)
                    ? $latestFollowup->service_ids
                    : json_decode($latestFollowup->service_ids, true);
                if ($serviceIds) {
                    $serviceNames = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
                }
            }

            if ($latestFollowup->extra_service_ids) {
                $extraServiceIds = is_array($latestFollowup->extra_service_ids)
                    ? $latestFollowup->extra_service_ids
                    : json_decode($latestFollowup->extra_service_ids, true);
                if ($extraServiceIds) {
                    $extraServiceNames = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
                }
            }

            // Calculate amounts
            $totalAmount = (float) ($latestFollowup->total_amount ?? 0);

            // $existingRefund already fetched above - no need to fetch again
            // Prefer approved payment audit amounts when available
            try {
                $approvedForThisFollowup = (float) PaymentAuditTrail::where('lead_followup_id', $latestFollowup->id)
                    ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                    ->sum('paid_amount');

                $followupIds = $lead->leadFollowups()->pluck('id')->toArray();
                $approvedForLead = 0;
                if (!empty($followupIds)) {
                    $approvedForLead = (float) PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
                        ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                        ->sum('paid_amount');
                }
                // If no existing refund.original_amount present, prefer approved sums
                if ((!$existingRefund || empty($existingRefund->original_amount))) {
                    if (!empty($approvedForThisFollowup) && $approvedForThisFollowup > 0) {
                        $totalAmount = $approvedForThisFollowup;
                    } elseif (!empty($approvedForLead) && $approvedForLead > 0) {
                        $totalAmount = $approvedForLead;
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Error computing approved payment sums for refund show: ' . $e->getMessage(), ['followup_id' => $latestFollowup->id]);
            }

            $paymentHistory = $lead->leadFollowups()
                ->whereNotNull('received_amount')
                ->where('received_amount', '>', 0)
                ->with(['followedBy', 'paymentAuditTrail'])
                ->orderByDesc('created_at')
                ->get()
                ->map(function ($followup) {
                    $paymentMethod = 'Cash';
                    if ($followup->paymentAuditTrail && $followup->paymentAuditTrail->isNotEmpty()) {
                        $latestPaymentAudit = $followup->paymentAuditTrail->first();
                        $paymentMethod = $latestPaymentAudit->payment_method ?? 'Cash';
                    }
                    return [
                        'id' => $followup->id,
                        'amount' => $followup->received_amount,
                        'total_amount' => $followup->total_amount,
                        'status' => $followup->status,
                        'followup_note' => $followup->followup_note,
                        'file' => $followup->file,
                        'created_at' => $followup->created_at,
                        'created_by_name' => $followup->followedBy ? $followup->followedBy->name : null,
                        'created_by_email' => $followup->followedBy ? $followup->followedBy->email : null,
                        'payment_method' => $paymentMethod,
                    ];
                });

            // Approved, non-reversed customer cash only (history rows include
            // approval/rejection children and unapproved submissions).
            $receivedAmount = app(\App\Services\EffectiveCustomerPayments::class)
                ->approvedForLead((string) $lead->id);

            

            // Same Booking Profit as the P&L report and Owner Dashboard.
            $profitFollowup = LeadFollowup::latestPricingSnapshot((string) $lead->id)
                ?? $lead->leadFollowups()->orderByDesc('created_at')->orderByDesc('id')->first()
                ?? $followup;
            $bookingProfitLoss = app(ProfitLossSummaryService::class)
                ->forFollowup($profitFollowup)['booking_profit'];

            // Prefer original_amount saved on an existing refund for display if present
            if ($existingRefund && !empty($existingRefund->original_amount)) {
                $totalAmount = (float) $existingRefund->original_amount;
            }

            $settlementSnapshot = null;

if (
    $existingRefund
    && Schema::hasTable('customer_refund_settlements')
) {
    $settlement = CustomerRefundSettlement::query()
        ->with('transactions')
        ->where('lead_id', $followup->lead_id)
        ->where('lead_followup_id', $followup->id)
        ->where('lead_refund_id', $existingRefund->id)
        ->first();

    if ($settlement) {
        $settlementSnapshot = app(
            \App\Services\Rides\CustomerRefundWorkflowService::class
        )->snapshot($settlement);
    }
}

            $rideCompleted = app(LeadStatusTransitionService::class)
                ->displayedBusinessStatus($lead) === LeadFollowup::STATUS_RIDE_COMPLETED;
            $guard = app(LegacyCustomerRefundGuard::class);
            $isExceptional = $existingRefund && $guard->isExceptional($existingRefund);
            $editLock = $this->legacyEditLock($existingRefund, $settlementSnapshot !== null, $rideCompleted, $isExceptional);
            if ($settlementSnapshot !== null && $allRides->isEmpty()) {
                $editLock = 'This refund is assessed and paid on its own refund page. The details below are read-only.';
            }

            $response = [
                'refund_settlement' => $settlementSnapshot,
                'is_two_step' => $settlementSnapshot !== null,
                'has_ride' => $allRides->isNotEmpty(),
                'ride_status_url' => $settlementSnapshot
                    ? RefundRideLink::url((string) $lead->id, RefundRideLink::CUSTOMER)
                    : null,
                'edit_lock' => $editLock,
                'amount_lock' => !$editLock && $rideCompleted && !$isExceptional
                    ? 'The ride is completed. The amount and reason are locked; add the payment details and proof.'
                    : null,
                'is_exceptional' => $isExceptional,
                'refund_cap' => $isExceptional
                    ? $guard->exceptionalCapCents((string) $lead->id, $existingRefund) / 100
                    : null,
                'completion_block' => $existingRefund && !$settlementSnapshot
                    ? ($guard->completionBlock((string) $lead->id, $existingRefund, $rideCompleted)['message'] ?? null)
                    : null,
                'booking_status' => $rideCompleted ? 'Ride Completed' : ($isExceptional ? 'Excess Payment' : 'Cancelled'),
                'ride' => [
                    'id' => $followup->id,
                    'lead_id' => $followup->lead_id,
                    'from_date' => $followup->from_date ? $followup->from_date->format('d-m-Y H:i') : null,
                    'to_date' => $followup->to_date ? $followup->to_date->format('d-m-Y H:i') : null,
                    'from_place' => $followup->from_place,
                    'to_place' => $followup->to_place,
                ],
                'all_rides' => $allRides->map(function ($ride) {
                    return [
                        'id' => $ride->id,
                        'from_date' => $ride->from_date ? $ride->from_date->format('d-m-Y H:i') : null,
                        'to_date' => $ride->to_date ? $ride->to_date->format('d-m-Y H:i') : null,
                        'from_place' => $ride->from_place,
                        'to_place' => $ride->to_place,
                        'is_tba' => (bool) $ride->is_tba,
                    ];
                }),
                'client' => [
                    'name' => $client ? $client->name : 'N/A',
                    'email' => $client ? $client->email : 'N/A',
                    'contact_number' => $client ? $client->contact_number : 'N/A',
                    'whatsapp_number' => $client ? $client->alternate_number : 'N/A',
                    'country' => $client && $client->country ? $client->country->name : 'N/A',
                    'city' => $client && $client->city ? $client->city->name : 'N/A',
                    'address' => $client ? $client->address : 'N/A',
                ],
                'service_names' => implode(', ', $serviceNames),
                'extra_service_names' => implode(', ', $extraServiceNames),
                'original_amount' => $totalAmount,
                'received_amount' => $receivedAmount,
                'booking_profit_loss' => $bookingProfitLoss,
                'refund' => $existingRefund ? [
                    'id' => $existingRefund->id,
                    'refund_amount' => $existingRefund->refund_amount,
                    'refund_type' => $existingRefund->refund_type,
                    'refund_date' => $existingRefund->refund_date ? $existingRefund->refund_date->format('Y-m-d') : null,
                    'refund_reason' => $existingRefund->refund_reason,
                    'refund_proof' => $existingRefund->refund_proof,
                    'remarks' => $existingRefund->remarks,
                    'status' => $existingRefund->status ?? 0,
                    'approval_status' => $existingRefund->approval_status,
                    'approval_label' => RefundApproval::label($existingRefund->approval_status),
                ] : null,
                'followup_id' => $followup->id,
                'payment_history' => $paymentHistory
            ];

            return response()->json($response);
        } catch (\Exception $e) {
            Log::error("Error in refund show: " . $e->getMessage());
            return response()->json(['error' => 'Internal server error'], 500);
        }
    }

    /**
     * Store or update refund information
     */
    public function store(Request $request)
    {
        $refundProofPath = null;
        if (!auth()->user()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        try {
            // Determine user role and build role-specific validation rules
            $currentRole = auth()->user()?->authorizationRole();
            $isAdmin = in_array($currentRole, UserType::ADMIN_ROLES ?? []);
            $isAccounts = in_array($currentRole, UserType::ACCOUNTS_ROLES ?? []);
            $isOperations = in_array($currentRole, UserType::OPERATIONS_ROLES ?? []);

            // Only accounts, operations or admins can submit refunds
            if (!($isAccounts || $isOperations || $isAdmin)) {
                return response()->json(['success' => false, 'message' => 'Forbidden: insufficient permissions'], 403);
            }

            // An existing Exceptional Dashboard refund returns excess cash of a
            // booking that is not cancelled. It is capped by the approved excess
            // (LegacyCustomerRefundGuard), not by the booking value.
            $isExceptional = $this->isExistingExceptionalRefund(
                $request->input('followup_id'),
                $request->input('refund_id')
            );

            // Base rules
           $rules = [
            'followup_id' => 'required|string',
            'refund_id' => 'nullable|uuid',
        ];

            $messages = [
                'followup_id.required' => 'Required refund information is missing. Please reopen the refund and try again.'
            ];

            // Operations (or admin) are responsible for original amount
            if ($isOperations || $isAdmin) {
                $rules['original_amount'] = 'required|numeric|min:0';

                $messages['original_amount.required'] = 'Original amount is required.';
                $messages['original_amount.numeric'] = 'Original amount must be a valid number.';
                $messages['original_amount.min'] = 'Original amount must be zero or greater.';
            }

            // Accounts, Operations (or admin) can edit refund amount and reason
            if ($isAccounts || $isOperations || $isAdmin) {
                // Ensure refund_amount is not greater than original_amount
                $rules['refund_amount'] = 'required|numeric|min:0' . ($isExceptional ? '' : '|lte:original_amount');
                $rules['refund_reason'] = 'nullable|string';

                $messages['refund_amount.required'] = 'Please enter the refund amount.';
                $messages['refund_amount.numeric'] = 'Refund amount must be a valid number.';
                $messages['refund_amount.min'] = 'Refund amount must be zero or greater.';
                $messages['refund_amount.lte'] = 'Refund amount cannot be greater than the original amount.';
            }

            // Accounts (or admin) are responsible for refund type and date.
            // Customer refund proof is optional, but must be a valid file when uploaded.
            if ($isAccounts || $isAdmin) {
                $rules['refund_type'] = 'required|string';
                $rules['refund_date'] = 'required|date';
                $rules['refund_proof'] = 'nullable|file|mimes:pdf,jpg,jpeg,png|max:2048';

                $messages['refund_type.required'] = 'Please select a refund method (Refund Type).';
                $messages['refund_date.required'] = 'Please provide the refund date.';
                $messages['refund_date.date'] = 'Refund date must be a valid date (YYYY-MM-DD).';
                $messages['refund_proof.file'] = 'Refund proof must be a file (PDF or image).';
                $messages['refund_proof.mimes'] = 'Refund proof must be a PDF or image (JPG, JPEG, PNG).';
                $messages['refund_proof.max'] = 'Refund proof must be smaller than 2 MB.';
            }

            $validator = Validator::make($request->all(), $rules, $messages);
            if ($validator->fails()) {
                Log::error('Refund validation failed', [
                    'errors' => $validator->errors(),
                    'request' => $request->all(),
                    'role' => $currentRole
                ]);

                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors()
                ], 422);
            }

            Log::info('Refund store request received', [
                'followup_id' => $request->followup_id,
                'original_amount' => $request->original_amount,
                'refund_amount' => $request->refund_amount,
                'refund_type' => $request->refund_type,
                'has_file' => $request->hasFile('refund_proof')
            ]);

            $followup = LeadFollowup::find($request->followup_id);
            if (!$followup) {
                Log::error('Followup not found for refund', ['followup_id' => $request->followup_id]);
                return response()->json(['success' => false, 'message' => 'Followup not found'], 404);
            }

            if ((int) $followup->status !== 2 && !$isExceptional) {
                return response()->json([
                    'success' => false,
                    'message' => 'Refund can only be created for cancelled followups.',
                ], 422);
            }

            // Prevent legacy refund saving when the booking
            // is already managed by a two-step settlement.
            if (
                \Illuminate\Support\Facades\Schema::hasTable(
                    'customer_refund_settlements'
                )
                && \App\Models\CustomerRefundSettlement::query()
                    ->where('lead_id', $followup->lead_id)
                    ->exists()
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Customer refund details are already saved. Please open Ride Status to view the existing refund.',
                ], 409);
            }

            // Do not reopen a completed legacy refund.
// $completedRefund = LeadRefund::query()
//     ->where('lead_followup_id', $request->followup_id)
//     ->where('status', 2)
//     ->exists();

// if ($completedRefund) {
//     return response()->json([
//         'success' => false,
//         'message' => 'This customer refund is already completed. Please view the saved refund details.',
//     ], 409);
// }

            // Handle file upload
            if (($isAccounts || $isAdmin) && $request->hasFile('refund_proof')) {
                try {
                    $file = $request->file('refund_proof');

                    $fileName = SafeUploadName::make($file, 'refund');

                    $refundProofPath = $file->storeAs('refunds', $fileName, 'public');
                    if (!$refundProofPath) {
                        throw new \RuntimeException('Refund proof could not be stored.');
                    }

                    Log::info('Refund proof uploaded successfully', [
                        'path' => $refundProofPath,
                        'extension' => $file->getClientOriginalExtension(),
                        'stored_name' => $fileName
                    ]);
                } catch (\Exception $e) {
                    Log::error('Error uploading refund proof', [
                        'error' => $e->getMessage(),
                        'followup_id' => $request->followup_id,
                        'trace' => $e->getTraceAsString()
                    ]);
                    return response()->json([
                        'success' => false,
                        'message' => 'Error uploading refund proof: ' . $e->getMessage()
                    ], 500);
                }
            }

            // Check if refund already exists
            // Serialize legacy refund saves with two-step assessment.
$response = \Illuminate\Support\Facades\DB::transaction(
    function () use (
        $request,
        $followup,
        $isAccounts,
        $isOperations,
        $isAdmin,
        $isExceptional,
        $currentRole,
        &$refundProofPath
    ) {
        $lead = \App\Models\Lead::query()->whereKey($followup->lead_id)->lockForUpdate()->firstOrFail();
        $rideCompleted = !$isExceptional && app(\App\Services\LeadStatusTransitionService::class)->displayedBusinessStatus($lead) === LeadFollowup::STATUS_RIDE_COMPLETED;

        // Recheck settlement AFTER acquiring the lock.
        if (
            Schema::hasTable('customer_refund_settlements')
            && CustomerRefundSettlement::query()
                ->where('lead_id', $followup->lead_id)
                ->exists()
        ) {
            // if ($refundProofPath) {
            //     \Illuminate\Support\Facades\Storage::disk(
            //         'public'
            //     )->delete($refundProofPath);

            //     $refundProofPath = null;
            // }

            return response()->json([
                'success' => false,
                'message' =>
                    'Customer refund details are already saved. Please open Ride Status.',
            ], 409);
        }

        // Lock the selected refund before changing it.
$selectedRefundId = $request->input('refund_id');

if ($selectedRefundId) {
    // An edit must target the exact refund displayed in the modal.
    $existingRefund = LeadRefund::query()
        ->whereKey($selectedRefundId)
        ->where('lead_followup_id', $followup->id)
        ->lockForUpdate()
        ->first();

    if (!$existingRefund) {
        return response()->json([
            'success' => false,
            'message' =>
                'The selected refund does not belong to this booking.',
        ], 409);
    }
} else {
    // Preserve old clients that submit followup_id only.
    $existingRefunds = LeadRefund::query()
        ->where('lead_followup_id', $followup->id)
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->lockForUpdate()
        ->limit(2)
        ->get();

    // Without a refund ID, editing among multiple records is unsafe.
    if ($existingRefunds->count() > 1) {
        return response()->json([
            'success' => false,
            'message' =>
                'Multiple refunds exist for this booking. Open the exact refund from the list before saving.',
        ], 409);
    }

    // One existing refund: preserve legacy update.
    // No existing refund: preserve the legacy create path.
    $existingRefund = $existingRefunds->first();
}

        // After the ride is completed an approved refund can still receive its payment
        // details and proof; its amount and reason are final.
        if ($rideCompleted && (
            !$existingRefund
            || RefundApproval::blockReason($existingRefund, true) !== null
            || app(LegacyCustomerRefundGuard::class)->assessmentChanged($existingRefund, array_intersect_key(
                $request->all(),
                array_flip($isAccounts ? ['refund_amount', 'refund_reason'] : ['original_amount', 'refund_amount', 'refund_reason'])
            ))
        )) {
            return response()->json(['success' => false, 'message' => 'Saved refund history is read-only while the ride is completed.'], 409);
        }

        if ($isExceptional && !$existingRefund) {
            return response()->json([
                'success' => false,
                'message' => 'Refund can only be created for cancelled followups.',
            ], 422);
        }

        // Protect the exact refund being edited.
            // A different completed sibling must not block an open refund.
            if (
                $existingRefund
                && (int) $existingRefund->status === 2
            ) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'The selected customer refund is already completed.',
                ], 409);
            }

           // Protect two-step refunds from legacy updates.
            if (
                $existingRefund
                && $this->isTwoStepCustomerRefund($existingRefund)
            ) {
                // if ($refundProofPath) {
                //     \Illuminate\Support\Facades\Storage::disk('public')
                //         ->delete($refundProofPath);

                //     $refundProofPath = null;
                // }

                return response()->json([
                    'success' => false,
                    'message' => 'Customer refund details are already saved. Please open Ride Status to view them.',
                ], 409);
            }

            // Shared financial guard (under the lead lock): the legacy refund
            // may never exceed current effective approved customer cash.
            // Operations/Admin own Original Amount; Accounts saves are checked
            // against the stored assessment.
            $guardOriginal = ($isOperations || $isAdmin) && !$isExceptional
                ? $request->original_amount
                : ($existingRefund?->original_amount ?? $request->original_amount);
            $guardError = app(\App\Services\Rides\LegacyCustomerRefundGuard::class)->saveError(
                (string) $followup->lead_id,
                $existingRefund,
                $guardOriginal,
                $request->refund_amount
            );
            if ($guardError) {
                return response()->json([
                    'success' => false,
                    'message' => $guardError,
                    'errors' => ['refund_amount' => [$guardError]],
                ], 422);
            }

            // Build update/create payload only with allowed fields for the current role
            $payload = [];

            // The booking value of an exceptional refund is not editable.
            if (($isOperations || $isAdmin) && !$isExceptional) {
                $payload['original_amount'] = $request->original_amount;
            }

            if ($isAccounts || $isOperations || $isAdmin) {
                $payload['refund_amount'] = $request->refund_amount;
                $payload['refund_reason'] = $request->refund_reason;
            }

            if ($isAccounts || $isAdmin) {
                $payload['refund_type'] = $request->refund_type;
                $payload['refund_date'] = $request->refund_date;
                // use uploaded proof if present, else leave existing
                if ($refundProofPath) {
                    $payload['refund_proof'] = $refundProofPath;
                }
                // allow optional remarks on store
                if ($request->has('remarks')) {
                    $payload['remarks'] = $request->remarks;
                }
            }

            // Always set status to processed (1) on any update/create performed by either team
            if (!empty($payload)) {
                $payload['status'] = 1;
            }

            if ($existingRefund) {
                Log::info('Updating existing refund', ['refund_id' => $existingRefund->id, 'role' => $currentRole]);
                if (!empty($payload)) {
                    // Refund method, date and proof are payment details; only a
                    // changed amount or reason needs a new approval.
                    app(LegacyCustomerRefundGuard::class)->updateAssessment(
                        (string) $followup->lead_id,
                        $existingRefund,
                        $payload + ['updated_at' => now()]
                    );
                }

                Log::info('Refund updated successfully', ['refund_id' => $existingRefund->id]);
                return response()->json([
                    'success' => true,
                    'message' => 'Refund updated successfully',
                    'refund_id' => $existingRefund->id
                ]);
            } else {
                Log::info('Creating new refund', ['role' => $currentRole]);
                // Fill default values for fields not provided to avoid DB errors
                $createData = [
                    'id' => Str::uuid(),
                    'lead_followup_id' => $request->followup_id,
                    'original_amount' => $payload['original_amount'] ?? 0,
                    'refund_amount' => $payload['refund_amount'] ?? 0,
                    'refund_type' => $payload['refund_type'] ?? null,
                    'refund_date' => $payload['refund_date'] ?? null,
                    'refund_reason' => $payload['refund_reason'] ?? null,
                    'refund_proof' => $payload['refund_proof'] ?? null,
                    'status' => $payload['status'] ?? 1
                ];

              $refund = LeadRefund::create($createData);

                Log::info('Refund created successfully', ['refund_id' => $refund->id]);
                return response()->json([
                    'success' => true,
                    'message' => 'Refund created successfully',
                    'refund_id' => $refund->id
                ]);
            }
                              }, 3);

            // Transaction has finished. The proof now either belongs
            // to a committed refund or must be removed.
            $body = $response->getData(true);

            if (empty($body['success'])) {
                if ($refundProofPath) {
                   try {
                $deleted = \Illuminate\Support\Facades\Storage::disk('public')
                    ->delete($refundProofPath);

                if (!$deleted) {
                    Log::warning('Refund proof cleanup returned false', [
                        'followup_id' => $request->input('followup_id'),
                        'proof_path' => $refundProofPath,
                    ]);
                }
            } catch (\Throwable $cleanupException) {
                Log::warning('Refund proof cleanup exception', [
                    'followup_id' => $request->input('followup_id'),
                    'proof_path' => $refundProofPath,
                    'error' => $cleanupException->getMessage(),
                ]);
            }

                    $refundProofPath = null;
                }
            } else {
                // Successful database commit owns the uploaded proof.
                $refundProofPath = null;
            }

            return $response;

       } catch (ValidationException $e) {
    if ($refundProofPath) {
    try {
        if (!\Illuminate\Support\Facades\Storage::disk('public')
            ->delete($refundProofPath)) {
            Log::warning('Refund validation proof cleanup returned false', [
                'proof_path' => $refundProofPath,
                'followup_id' => $request->input('followup_id'),
            ]);
        }
    } catch (\Throwable $cleanupException) {
        Log::warning('Refund validation proof cleanup exception', [
            'proof_path' => $refundProofPath,
            'error' => $cleanupException->getMessage(),
        ]);
    }
}

    Log::error('Refund validation failed', [
                'errors' => $e->errors(),
                'followup_id' => $request->input('followup_id')
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
       } catch (\Exception $e) {
    if ($refundProofPath) {
        try {
            $deleted = \Illuminate\Support\Facades\Storage::disk('public')
                ->delete($refundProofPath);

            if (!$deleted) {
                Log::warning('Refund exception proof cleanup returned false', [
                    'followup_id' => $request->input('followup_id'),
                    'proof_path' => $refundProofPath,
                ]);
            }
        } catch (\Throwable $cleanupException) {
            Log::warning('Refund exception proof cleanup exception', [
                'followup_id' => $request->input('followup_id'),
                'proof_path' => $refundProofPath,
                'error' => $cleanupException->getMessage(),
            ]);
        }
    }
            Log::error('Error processing refund', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'followup_id' => $request->input('followup_id')
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error processing refund: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Download refund note
     */
    public function download($refundId)
    {
        if (!auth()->user()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        $refund = LeadRefund::findOrFail($refundId);
        $path = ltrim((string) $refund->refund_proof, '/');
        abort_unless(
            preg_match('~\A(?:refunds|customer-refunds|vendor-refunds)/.+\.(?:pdf|jpe?g|png)\z~i', $path)
            && !str_contains($path, "\0")
            && !str_contains($path, '\\')
            && !preg_match('~(?:^|/)\.\.?(/|$)~', $path),
            404
        );

        $role = optional(auth()->user()->userType)->user_type;
        abort_unless(in_array($role, array_merge(
            UserType::ADMIN_ROLES, UserType::ACCOUNTS_ROLES,
            UserType::OPERATIONS_ROLES, [UserType::OWNER]
        ), true), 403);
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (!$disk->exists($path)) {
            $disk = \Illuminate\Support\Facades\Storage::disk('local');
        }
        abort_unless($disk->exists($path), 404);
        $mime = $disk->mimeType($path);
        abort_unless(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true), 404);

        return $disk->response(
            $path,
            'refund_proof_' . $refund->id . '.' . pathinfo($path, PATHINFO_EXTENSION),
            ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'],
            request()->boolean('preview') ? 'inline' : 'attachment'
        );
    }
    /** True only for a saved refund on a booking that was not cancelled. */
    private function isExistingExceptionalRefund($followupId, $refundId): bool
    {
        if (!is_string($followupId) || !is_string($refundId) || !Str::isUuid($refundId)) {
            return false;
        }

        $refund = LeadRefund::with('leadFollowup')
            ->whereKey($refundId)
            ->where('lead_followup_id', $followupId)
            ->first();

        return $refund !== null && app(LegacyCustomerRefundGuard::class)->isExceptional($refund);
    }

    /** Why the Refund Queue form is read-only, or null when it can be saved. */
    private function legacyEditLock(?LeadRefund $refund, bool $twoStep, bool $rideCompleted, bool $exceptional): ?string
    {
        if ($twoStep) {
            return 'This refund is assessed and paid in Ride Status. The details below are read-only.';
        }
        if ($refund && (int) $refund->status === 2) {
            return 'This refund is completed and protected. A correction needs an authorized process.';
        }
        if ($rideCompleted && !$exceptional && (!$refund || RefundApproval::blockReason($refund, true) !== null)) {
            return 'The ride is completed, so the saved refund details are read-only until the refund is approved.';
        }

        return null;
    }

        /**
         * Check whether this refund is controlled by the
         * customer two-step settlement workflow.
         *
         * Read-only lookup. No changes to permissions.
         */
        private function isTwoStepCustomerRefund(
            \App\Models\LeadRefund $refund
        ): bool {
            if (
                !\Illuminate\Support\Facades\Schema::hasTable(
                    'customer_refund_settlements'
                )
            ) {
                return false;
            }

            return \App\Models\CustomerRefundSettlement::query()
                ->where('lead_refund_id', $refund->id)
                ->exists();
        }
    public function markAsDone($refundId)
{
    if (!auth()->user()) {
        return response()->json([
            'success' => false,
            'message' => 'Unauthorized',
        ], 401);
    }

    try {
        $result = \Illuminate\Support\Facades\DB::transaction(
            function () use ($refundId) {
                $reference = LeadRefund::with('leadFollowup')
                    ->findOrFail($refundId);

                $leadId = $reference->leadFollowup?->lead_id;

                if (!$leadId) {
                    abort(404, 'Refund booking not found.');
                }

                // Shared locking with the two-step workflow.
                $lead = \App\Models\Lead::whereKey($leadId)->lockForUpdate()->firstOrFail();

                $refund = LeadRefund::whereKey($refundId)
                    ->lockForUpdate()
                    ->firstOrFail();

                // A linked two-step refund must be completed
                // through its own recorded payment flow.
                if ($this->isTwoStepCustomerRefund($refund)) {
                    return response()->json([
                        'success' => false,
                        'message' =>
                            'This refund is managed in Ride Status. Please check the saved refund payment and outstanding balance there.',
                    ], 409);
                }

                // Approval, duplicate completion, stale assessment (cash fell
                // after it), over-refund, required details and proof.
                $rideCompleted = app(LeadStatusTransitionService::class)
                    ->displayedBusinessStatus($lead) === LeadFollowup::STATUS_RIDE_COMPLETED;
                $block = app(LegacyCustomerRefundGuard::class)
                    ->completionBlock((string) $leadId, $refund, $rideCompleted);

                if ($block) {
                    return response()->json([
                        'success' => false,
                        'message' => $block['message'],
                    ], $block['code']);
                }

                $oldStatus = $refund->status;

                $refund->update([
                    'status' => 2,
                    'updated_at' => now(),
                ]);

                app(\App\Services\ActivityAuditService::class)->record(
                    'customer_refund',
                    'marked_done',
                    $refund,
                    ['status' => $oldStatus],
                    ['status' => $refund->status],
                    [
                        'lead_id' => $leadId,
                        'client_id' => $lead->client_id,
                        'lead_followup_id' => $refund->lead_followup_id,
                    ]
                );

                return $refund;
            },
            3
        );

        if ($result instanceof \Illuminate\Http\JsonResponse) {
            return $result;
        }

        // Close the Operations case after database commit.
        $this->closeOperationsRefundCase($result);

        return response()->json([
            'success' => true,
            'message' => 'Refund marked as done successfully',
            'refund' => [
                'id' => $result->id,
                'status' => $result->status,
                'status_text' => $this->getRefundStatusText(
                    $result->status
                ),
            ],
        ]);

    } catch (\Exception $e) {
        Log::error(
            'Error marking refund as done: ' . $e->getMessage(),
            [
                'refund_id' => $refundId,
                'trace' => $e->getTraceAsString(),
            ]
        );

        return response()->json([
            'success' => false,
            'message' =>
                'Error marking refund as done: ' . $e->getMessage(),
        ], 500);
    }
}

  
private function closeOperationsRefundCase(LeadRefund $refund): void
{
    try {
        $actor = auth()->user();

        if (!$actor) {
            return;
        }

        $refund->loadMissing('leadFollowup');

        $leadId = $refund->leadFollowup?->lead_id;

        if (!$leadId) {
            return;
        }

        // Close only after this refund is completed.
        if ((int) $refund->status !== 2) {
            return;
        }

        // The case is shared with the vendor refund of this booking.
        app(RefundCaseCompletionService::class)->completeIfSettled(
            (string) $leadId,
            $actor,
            'Customer refund completed.'
        );

    } catch (\Throwable $e) {
        Log::warning(
            'Unable to close Operations refund case.',
            [
                'refund_id' => $refund->id,
                'error' => $e->getMessage(),
            ]
        );
    }
}

    /**
     * Delete refund proof and add remarks (only allowed for Accounts or Admin)
     */
    public function deleteProof(Request $request, $refundId)
    {
        if (!auth()->user()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $refund = LeadRefund::findOrFail($refundId);

            if ($this->isTwoStepCustomerRefund($refund)) {
    return response()->json([
        'success' => false,
        'message' => 'This refund has a recorded payment history. Please use the refund correction option to preserve the original payment proof.',
    ], 409);
}

            // Check role
            $currentRole = auth()->user()?->authorizationRole();
            $isAdmin = in_array($currentRole, UserType::ADMIN_ROLES ?? []);
            $isAccounts = in_array($currentRole, UserType::ACCOUNTS_ROLES ?? []);

            if (!($isAccounts || $isAdmin)) {
                return response()->json(['success' => false, 'message' => 'Forbidden: insufficient permissions'], 403);
            }

            $validator = Validator::make($request->all(), [
                'remarks' => 'required|string'
            ], [
                'remarks.required' => 'Remarks are required to remove proof after submission.'
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }


          $updated = \Illuminate\Support\Facades\DB::transaction(
    function () use ($refundId, $request, $refund) {
        $refund->loadMissing('leadFollowup');

        $leadId = $refund->leadFollowup?->lead_id;

        if (!$leadId) {
            abort(404, 'Refund booking not found.');
        }

        \App\Models\Lead::whereKey($leadId)
            ->lockForUpdate()
            ->firstOrFail();

        $lockedRefund = LeadRefund::whereKey($refundId)
            ->lockForUpdate()
            ->firstOrFail();

        // The proof of a completed payment is history and stays in place.
        if ((int) $lockedRefund->status === 2) {
            return null;
        }

        // Recheck after locking.
        if ($this->isTwoStepCustomerRefund($lockedRefund)) {
            return false;
        }

        $lockedRefund->update([
            'refund_proof' => null,
            'remarks' => $request->remarks,
            'updated_at' => now(),
        ]);

        return true;
    },
    3
);

if ($updated === null) {
    return response()->json([
        'success' => false,
        'message' => 'This refund is completed, so its payment proof is protected and cannot be removed.',
    ], 409);
}

if (!$updated) {
    return response()->json([
        'success' => false,
        'message' =>
            'This refund has a recorded payment history. Please use the refund correction option to preserve the original payment proof.',
    ], 409);
}

            // Retain physical proof files for historical compatibility and audit.

            Log::info('Refund proof removed', ['refund_id' => $refundId, 'user_id' => auth()->id()]);

            return response()->json(['success' => true, 'message' => 'Refund proof removed successfully']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Refund not found'], 404);
        } catch (\Exception $e) {
            Log::error('Error removing refund proof: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error removing proof: ' . $e->getMessage()], 500);
        }
    }
    /**
     * Generate refund invoice
     */
    public function generateRefundInvoice($refundId)
    {
        try {
            $refund = LeadRefund::with([
                'leadFollowup.enquiry.client.country',
                'leadFollowup.enquiry.client.city',
                'leadFollowup.enquiry.rideSegments'
            ])->findOrFail($refundId);

            // Get the original voucher and invoice
            $lead = $refund->leadFollowup->enquiry;
            $voucher = Voucher::where('lead_id', $lead->id)->first();
            $originalInvoice = null;
            
            if ($voucher) {
                $originalInvoice = Invoice::where('voucher_id', $voucher->id)->first();
            }

            // Generate refund invoice ID if not already generated
            if (!$refund->refund_invoice_id) {
                $refundInvoiceId = $this->generateRefundInvoiceId();
                $refund->update(['refund_invoice_id' => $refundInvoiceId]);
            }

            // Get comprehensive refund data
            $refundData = $this->getRefundInvoiceData($refund, $voucher, $originalInvoice);

            $is_pdf = true;
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.account.refunds.refund-invoice-preview', compact(
                'refund',
                'refundData',
                'originalInvoice',
                'voucher',
                'is_pdf'
            ));

            Log::info("Refund invoice PDF generated successfully for refund: " . $refund->id);
            return $pdf->setPaper('a4', 'portrait')->stream('refund-invoice-' . $refund->refund_invoice_id . '.pdf');
            
        } catch (\Exception $e) {
            Log::error('Error in RefundController@generateRefundInvoice: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
            return response()->json(['error' => 'Error generating refund invoice PDF: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Download refund invoice PDF
     */
    public function downloadRefundInvoice($refundId)
    {
        try {
            $refund = LeadRefund::with([
                'leadFollowup.enquiry.client.country',
                'leadFollowup.enquiry.client.city',
                'leadFollowup.enquiry.rideSegments'
            ])->findOrFail($refundId);

            // Get the original voucher and invoice
            $lead = $refund->leadFollowup->enquiry;
            $voucher = Voucher::where('lead_id', $lead->id)->first();
            $originalInvoice = null;
            
            if ($voucher) {
                $originalInvoice = Invoice::where('voucher_id', $voucher->id)->first();
            }

            // Generate refund invoice ID if not already generated
            if (!$refund->refund_invoice_id) {
                $refundInvoiceId = $this->generateRefundInvoiceId();
                $refund->update(['refund_invoice_id' => $refundInvoiceId]);
            }

            // Get comprehensive refund data
            $refundData = $this->getRefundInvoiceData($refund, $voucher, $originalInvoice);

            $is_pdf = true;
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.account.refunds.refund-invoice-preview', compact(
                'refund',
                'refundData',
                'originalInvoice',
                'voucher',
                'is_pdf'
            ));

            Log::info("Refund invoice PDF download generated successfully for refund: " . $refund->id);
            return $pdf->setPaper('a4', 'portrait')->download('refund-invoice-' . $refund->refund_invoice_id . '.pdf');
            
        } catch (\Exception $e) {
            Log::error('Error in RefundController@downloadRefundInvoice: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
            return response()->json(['error' => 'Error downloading refund invoice PDF: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get comprehensive refund invoice data
     */
    private function getRefundInvoiceData($refund, $voucher, $originalInvoice)
    {
        $leadFollowup = $refund->leadFollowup;
        $lead = $leadFollowup->enquiry;
        $client = $lead->client;

        // Get service names
        $serviceNames = [];
        if ($leadFollowup->service_ids) {
            $serviceIds = is_array($leadFollowup->service_ids)
                ? $leadFollowup->service_ids
                : json_decode($leadFollowup->service_ids, true);
            if ($serviceIds) {
                $serviceNames = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
            }
        }

        // Get extra service names
        $extraServiceNames = [];
        if ($leadFollowup->extra_service_ids) {
            $extraServiceIds = is_array($leadFollowup->extra_service_ids)
                ? $leadFollowup->extra_service_ids
                : json_decode($leadFollowup->extra_service_ids, true);
            if ($extraServiceIds) {
                $extraServiceNames = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
            }
        }

        // Get ride information
        $rideInfo = $this->getRefundRideInformation($lead);
        $allRides = $this->getRefundAllRideSegments($lead);

        return [
            'refund' => $refund,
            'client' => $client,
            'service_names' => implode(', ', $serviceNames),
            'extra_service_names' => implode(', ', $extraServiceNames),
            'ride' => $rideInfo,
            'all_rides' => $allRides,
            'original_invoice' => $originalInvoice,
            'voucher' => $voucher,
            'refund_date' => $refund->refund_date ? $refund->refund_date->format('d-m-Y') : Carbon::now()->format('d-m-Y'),
            'refund_invoice_id' => $refund->refund_invoice_id,
            // Authorized (assessed) vs actual effective refund cash vs balance.
            // Display only; stored refund and invoice ID are unchanged.
            'position' => app(\App\Services\Rides\CustomerRefundWorkflowService::class)->positionFor($refund),
        ];
    }

    /**
     * Generate unique refund invoice ID
     */
    private function generateRefundInvoiceId()
    {
        $year = Carbon::now()->year;
        $lastRefund = LeadRefund::where('refund_invoice_id', 'like', "REF-{$year}-%")
            ->orderBy('refund_invoice_id', 'desc')
            ->first();

        if ($lastRefund) {
            $lastNumber = intval(substr($lastRefund->refund_invoice_id, -4));
            $newNumber = $lastNumber + 1;
        } else {
            $newNumber = 1;
        }

        return "REF-{$year}-" . str_pad($newNumber, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Get ride information for refund
     */
    private function getRefundRideInformation($lead)
    {
        $latestRide = $lead->rideSegments()->orderBy('from_date', 'desc')->first();
        
        if (!$latestRide) {
            return [
                'from_date' => 'N/A',
                'to_date' => 'N/A',
                'from_place' => 'N/A',
                'to_place' => 'N/A',
                'duration' => 'N/A'
            ];
        }

        $duration = 'N/A';
        if ($latestRide->from_date && $latestRide->to_date) {
            $fromDate = Carbon::parse($latestRide->from_date);
            $toDate = Carbon::parse($latestRide->to_date);
            $duration = $fromDate->diffInDays($toDate) + 1 . ' Day(s)';
        }

        return [
            'from_date' => $latestRide->from_date ? Carbon::parse($latestRide->from_date)->format('d-m-Y H:i') : 'N/A',
            'to_date' => $latestRide->to_date ? Carbon::parse($latestRide->to_date)->format('d-m-Y H:i') : 'N/A',
            'from_place' => $latestRide->from_place ?? 'N/A',
            'to_place' => $latestRide->to_place ?? 'N/A',
            'duration' => $duration
        ];
    }

    /**
     * Get all ride segments for refund
     */
    private function getRefundAllRideSegments($lead)
    {
        $rides = $lead->rideSegments()->orderBy('from_date', 'asc')->get();
        
        return $rides->map(function ($ride) {
            return [
                'from_date' => $ride->from_date ? Carbon::parse($ride->from_date)->format('d-m-Y H:i') : 'N/A',
                'to_date' => $ride->to_date ? Carbon::parse($ride->to_date)->format('d-m-Y H:i') : 'N/A',
                'from_place' => $ride->from_place ?? 'N/A',
                'to_place' => $ride->to_place ?? 'N/A',
            ];
        })->toArray();
    }

    /**
     * Preview refund invoice as HTML
     */
    public function previewRefundInvoice($refundId)
    {
        try {
            Log::info("Previewing refund invoice HTML for refund ID: " . $refundId);
            
            $refund = LeadRefund::with([
                'leadFollowup.enquiry.client.country',
                'leadFollowup.enquiry.client.city',
                'leadFollowup.enquiry.rideSegments'
            ])->findOrFail($refundId);

            // Get the original voucher and invoice
            $lead = $refund->leadFollowup->enquiry;
            $voucher = Voucher::where('lead_id', $lead->id)->first();
            $originalInvoice = null;
            
            if ($voucher) {
                $originalInvoice = Invoice::where('voucher_id', $voucher->id)->first();
            }

            // Read-only: a refund invoice number is assigned only when the
            // invoice PDF is generated or downloaded.
            $refundData = $this->getRefundInvoiceData($refund, $voucher, $originalInvoice);

            Log::info("Refund invoice HTML preview generated successfully for refund: " . $refund->id);
            $is_pdf = false;
            return view('admin.account.refunds.refund-invoice-preview', compact(
                'refund',
                'refundData',
                'originalInvoice',
                'voucher',
                'is_pdf'
            ));
            
        } catch (\Exception $e) {
            Log::error('Error in RefundController@previewRefundInvoice: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
            return response()->json(['error' => 'Error generating refund invoice preview: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get refund status text
     */
    private function getRefundStatusText($status)
    {
        switch ((int) $status) {
            case 0:
                return 'pending';
            case 1:
                return 'processed';
            case 2:
                return 'completed';
            case 3:
                return 'cancelled';
            default:
                return 'pending';
        }
    }
}
