<?php

namespace App\Http\Controllers;

use App\Models\LeadFollowup;
use App\Models\Service;
use App\Models\ExtraService;
use App\Models\PaymentAuditTrail;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Exports\PaymentReportExport;
use App\Services\ActivityAuditService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\Lead;

class PaymentReviewController extends Controller
{

public static function paymentReferenceLeadIds(string $search): array
{
    $search = trim($search);

    // Payment references may use any provider format.
    if ($search === '' || mb_strlen($search) > 150) {
        return [];
    }

    // Policy (App\Support\PaymentReviewSearch): exact, ASCII-only
    // case-insensitive; non-ASCII characters must match exactly.
    $needle = \App\Support\PaymentReviewSearch::asciiLower($search);
    $hasReferenceColumn = PaymentAuditTrail::hasPaymentReferenceColumn();
    $searchNarration = strlen($needle) >= 8;
    if (!$hasReferenceColumn && !$searchNarration) {
        return [];
    }

    // Escape LIKE wildcard characters (% and _ are literal).
    $escaped = \App\Support\PaymentReviewSearch::escapeLike($needle);

    $matchingLeadIds = [];

    $query = DB::table('payment_audit_trail as ref_audits')
        ->join(
            'lead_followups as ref_followups',
            'ref_followups.id',
            '=',
            'ref_audits.lead_followup_id'
        )
        ->select([
            'ref_followups.lead_id',
            $hasReferenceColumn ? 'ref_audits.payment_reference' : DB::raw('NULL AS payment_reference'),
            'ref_audits.narration',
        ])
        ->where(function ($query) use ($needle, $escaped, $hasReferenceColumn, $searchNarration) {
            // Dedicated reference: exact, case-insensitive.
            if ($hasReferenceColumn) {
                $query->whereRaw(
                    \App\Support\PaymentReviewSearch::asciiLowerSql('ref_audits.payment_reference') . ' = ?',
                    [$needle]
                );
            }

            // Historical narration: candidate search only.
            // The extractor below verifies the actual ID.
            if ($searchNarration) {
                $query->orWhereRaw(
                    \App\Support\PaymentReviewSearch::asciiLowerSql("COALESCE(ref_audits.narration, '')") . " LIKE ? ESCAPE '!'",
                    ['%' . $escaped . '%']
                );
            }
        });

    foreach ($query->cursor() as $audit) {
        $references =
            \App\Services\Payments\PaymentReferenceExtractor::forPayment(
                $audit->payment_reference,
                $audit->narration
            );

        foreach ($references as $reference) {
            if (strcasecmp($reference, $search) === 0) {
                $matchingLeadIds[] = $audit->lead_id;
                break;
            }
        }
    }

    return array_values(array_unique($matchingLeadIds));
}
    private function abortLargeUnfilteredExport(Request $request)
    {
        $filters = collect($request->except(['format', '_token', 'page']))
            ->filter(function ($value) {
                if (is_array($value)) {
                    return count(array_filter($value, fn($item) => filled($item))) > 0;
                }

                return filled($value);
            });

        if ($filters->isEmpty()) {
            return back()->with('error', 'Please apply at least one filter before exporting large reports.');
        }

        return null;
    }

    private function lockPaymentForDecision($followupId): array
{
    // Read the lead ID first; no write is performed here.
    $reference = LeadFollowup::findOrFail($followupId);

    // Same first lock as CustomerPaymentReversalService.
    Lead::whereKey($reference->lead_id)
        ->lockForUpdate()
        ->firstOrFail();

    $followup = LeadFollowup::whereKey($followupId)
        ->lockForUpdate()
        ->firstOrFail();

    // Historical audits must remain visible after reversal.
    $audits = PaymentAuditTrail::withReversed()
        ->where('lead_followup_id', $followup->id)
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->lockForUpdate()
        ->get();

    $finalized = $audits->contains(function ($audit) {
        return in_array(
            (int) $audit->payment_status,
            PaymentAuditTrail::FINAL_REVIEW_STATUSES,
            true
        );
    });

    return [$followup, $audits->first(), $finalized];
}

    /**
     * Decision guard, evaluated after lockPaymentForDecision().
     * The canonical decision target is the submitted payment follow-up:
     * it carries a submitted audit (3/4), or legacy-style no audit while the
     * follow-up itself is a full/partial payment with a positive amount.
     * Approval/rejection children (status 8/9) copy received_amount but are
     * never decision targets, so they can never mint a second approved audit.
     */
    private function paymentDecisionConflict(LeadFollowup $followup, ?PaymentAuditTrail $latestAudit, bool $finalized)
    {
        if ($finalized) {
            return response()->json([
                'success' => false,
                'message' => 'This payment has already been approved or rejected.',
            ], 409);
        }

        $isSubmission = $latestAudit
            ? in_array((int) $latestAudit->payment_status, [
                PaymentAuditTrail::STATUS_FULL_PAYMENT_RECEIVED_SUBMITTED,
                PaymentAuditTrail::STATUS_PARTIAL_PAYMENT_RECEIVED_SUBMITTED,
            ], true)
            : (in_array((int) $followup->status, [
                LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
            ], true) && (float) $followup->received_amount > 0);

        if (!$isSubmission) {
            return response()->json([
                'success' => false,
                'message' => 'Only a submitted customer payment can be approved or rejected.',
            ], 422);
        }

        return null;
    }

    /**
     * Finalize the submitted payment's own audit as approved. Same fields as the
     * existing individual approval; when no audit exists the row is created on the
     * submitted follow-up exactly like approveAll(), so approval is never a no-op.
     */
    private function approveSubmittedPayment(LeadFollowup $followup, ?PaymentAuditTrail $latestAudit, string $paidDate, Request $request, string $defaultNarration): PaymentAuditTrail
    {
        $reference = $request->filled('payment_reference')
            ? ['payment_reference' => trim($request->input('payment_reference'))]
            : [];

        if ($latestAudit) {
            PaymentAuditTrail::where('lead_followup_id', $followup->id)
                ->update([
                    'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
                    'payment_method' => $request->payment_method,
                    'paid_date' => $paidDate,
                    'narration' => $request->narration,
                    'updated_at' => now(),
                    ...$reference,
                ]);

            return PaymentAuditTrail::where('lead_followup_id', $followup->id)->firstOrFail();
        }

        return PaymentAuditTrail::create([
            'id' => Str::uuid(),
            'lead_followup_id' => $followup->id,
            'paid_amount' => $followup->received_amount,
            'paid_date' => $paidDate,
            'payment_method' => $request->payment_method,
            'narration' => $request->narration ?? $defaultNarration,
            'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
            'created_by' => auth()->id(),
            ...$reference,
        ]);
    }

    /**
     * Log full exception detail server-side and return a fixed, safe message
     * for the browser (no SQL, driver or stack text). The caller has already
     * rolled the transaction back, so nothing partial is saved.
     */
    private function safeDecisionError(string $action, \Throwable $e): string
    {
        Log::error('Payment review decision failed', [
            'action' => $action,
            'route' => optional(request()->route())->getName(),
            'user_id' => auth()->id(),
            'exception' => get_class($e),
            'error' => $e->getMessage(),
            'file' => $e->getFile() . ':' . $e->getLine(),
        ]);

        return 'The payment could not be ' . $action . ' because of a server error. No changes were saved. Please try again or contact support.';
    }

    private function ensurePaymentReferenceAvailable(Request $request): void
    {
        if ($request->filled('payment_reference') && !PaymentAuditTrail::hasPaymentReferenceColumn()) {
            throw ValidationException::withMessages([
                'payment_reference' => 'Payment references are temporarily unavailable. Try again after the database update.',
            ]);
        }
    }

    /**
     * Finalize the submitted payment's own audit as rejected (same as rejectAll()):
     * submitted amount, date and method stay intact. A later customer resubmission
     * is a new follow-up with its own submitted audit and is unaffected.
     */
    private function rejectSubmittedPayment(LeadFollowup $followup, ?PaymentAuditTrail $latestAudit, Request $request, string $defaultNarration): PaymentAuditTrail
    {
        if ($latestAudit) {
            PaymentAuditTrail::where('lead_followup_id', $followup->id)
                ->update([
                    'payment_status' => PaymentAuditTrail::STATUS_REJECTED,
                    'narration' => $request->narration ?? $defaultNarration,
                    'updated_at' => now()
                ]);

            return PaymentAuditTrail::where('lead_followup_id', $followup->id)->firstOrFail();
        }

        return PaymentAuditTrail::create([
            'id' => Str::uuid(),
            'lead_followup_id' => $followup->id,
            'paid_amount' => $followup->received_amount,
            'paid_date' => now(),
            'payment_method' => $request->payment_method ?? 'Manual Rejection',
            'narration' => $request->narration ?? $defaultNarration,
            'payment_status' => PaymentAuditTrail::STATUS_REJECTED,
            'created_by' => auth()->id(),
        ]);
    }

    private function paymentAuditAlreadyFinalized($followupId): bool
    {
        return PaymentAuditTrail::withReversed()
            ->where('lead_followup_id', $followupId)
            ->whereIn('payment_status', PaymentAuditTrail::FINAL_REVIEW_STATUSES)
            ->exists();
    }

    private function rejectIfPaymentAuditFinalized($followupId)
    {
        if ($this->paymentAuditAlreadyFinalized($followupId)) {
            return response()->json([
                'success' => false,
                'message' => 'This payment has already been approved or rejected.',
            ], 409);
        }

        return null;
    }

    private function paymentReviewStatus(Request $request): int|string|null
{
    if (!$request->has('status')) {
        return null;
    }

    $status = $request->query('status');

    return $status === null || $status === '' ? 'all' : (int) $status;
}

    public function index(Request $request)
    {
        // Ensure user is authenticated
        if (!auth()->check()) {
            return redirect()->route('login');
        }

        $request->validate([
            'approved_from' => ['nullable', 'date_format:Y-m-d'],
            'approved_to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:approved_from',
            ],
        ]);

        try {
            // Get query parameters for filtering
            $serviceDate = $request->input('service_date');
            $serviceName = $request->input('service_name');
            $paymentStatus = $request->input('payment_status'); // Approval status: pending, approved, rejected
             $status = $this->paymentReviewStatus($request);
            $fromDate = $request->input('from_date');
            $toDate = $request->input('to_date');
            $approvedFrom = $request->input('approved_from');
            $approvedTo = $request->input('approved_to');
            $hasApprovalDateFilter = filled($approvedFrom) || filled($approvedTo);
            $perPage = min(max((int) $request->input('per_page', 20), 1), 100);

            // Base query for payment-related followups
            $query = LeadFollowup::with([
                'enquiry.client.country',
                'enquiry.client.city',
                'enquiry.rideSegments'
            ]);
            // Shared with the export: includes Approve All installments exactly once.
            \App\Support\PaymentReviewSearch::applyPaymentRows($query);

            if ($fromDate && $toDate) {
                $query->whereBetween('created_at', [
                    Carbon::parse($fromDate)->startOfDay(),
                    Carbon::parse($toDate)->endOfDay()
                ]);
            } elseif ($fromDate) {
                $query->where('created_at', '>=', Carbon::parse($fromDate)->startOfDay());
            } elseif ($toDate) {
                $query->where('created_at', '<=', Carbon::parse($toDate)->endOfDay());
            }


if ($hasApprovalDateFilter) {
    $query->whereHas('paymentAuditTrail', function ($auditQuery) use (
        $approvedFrom,
        $approvedTo
    ) {
        $auditQuery->where(
            'payment_status',
            PaymentAuditTrail::STATUS_APPROVED
        );

        $auditQuery->whereExists(function ($eventQuery) use (
            $approvedFrom,
            $approvedTo
        ) {
            $eventQuery->selectRaw('1')
                ->from('activity_audits as approval_events')
                ->whereColumn(
                    'approval_events.entity_id',
                    'payment_audit_trail.id'
                )
                ->where(
                    'approval_events.entity_type',
                    PaymentAuditTrail::class
                )
                ->where('approval_events.module', 'payment')
                ->where('approval_events.action', 'approved');

            if ($approvedFrom) {
                $eventQuery->whereDate(
                    'approval_events.created_at',
                    '>=',
                    $approvedFrom
                );
            }

            if ($approvedTo) {
                $eventQuery->whereDate(
                    'approval_events.created_at',
                    '<=',
                    $approvedTo
                );
            }
        });
    });
}

            $referenceLeadIds = [];

            if ($request->filled('search')) {
                // Shared with PaymentReportExport; LIKE wildcards are literal.
                $referenceLeadIds = \App\Support\PaymentReviewSearch::apply($query, (string) $request->input('search'));
            }
            // Apply service date filter
            if ($serviceDate) {
                $query->whereHas('enquiry.rideSegments', function ($q) use ($serviceDate) {
                    $q->whereDate('from_date', $serviceDate);
                });
            }

            // Apply service name filter
            if ($serviceName) {
                $query->where(function ($q) use ($serviceName) {
                    // Handle both array and JSON string formats
                    $q->where('service_ids', 'like', '%' . $serviceName . '%')
                        ->orWhere('service_ids', 'like', '%"' . $serviceName . '"%');
                });
            }

            // Apply status filter - use normalized $status ('all' means no DB filter)
            if ($status !== null && $status !== 'all') {
                $query->where('status', $status);
            }

            // Pending chip count: leads with an unreviewed payment under the current filters
            // (these leads are never hidden by the "all reviewed" rule below, so the count matches the list).
            $pendingLeadCount = (clone $query)->setEagerLoads([])
                ->whereDoesntHave('paymentAuditTrail', fn ($q) => $q->withReversed()->whereIn('payment_status', PaymentAuditTrail::FINAL_REVIEW_STATUSES))
                ->distinct()->count('lead_id');

            // Apply payment status filter (approval status from audit trail)
            if ($paymentStatus && $paymentStatus !== '') {
                if ($paymentStatus === 'approved') {
                    $query->whereHas('paymentAuditTrail', function ($q) {
                        $q->where('payment_status', PaymentAuditTrail::STATUS_APPROVED);
                    });
                } elseif ($paymentStatus === 'rejected') {
                    $query->whereHas('paymentAuditTrail', function ($q) {
                        $q->where('payment_status', 2);
                    });
               } elseif ($paymentStatus === 'pending') {
    $query->whereDoesntHave('paymentAuditTrail', function ($q) {
        $q->withReversed()
            ->whereIn(
                'payment_status',
                PaymentAuditTrail::FINAL_REVIEW_STATUSES
            );
    });
}
            }

          if (
    !$hasApprovalDateFilter
    && $status !== 'all'
    && $status !== 3
    && $status !== 4
) {

    $visibleLeadIds = (clone $query)
        ->setEagerLoads([])
        ->select('lead_id')
        ->whereDoesntHave(
            'paymentAuditTrail',
            fn ($q) => $q->withReversed()
                ->whereIn(
                    'payment_status',
                    PaymentAuditTrail::FINAL_REVIEW_STATUSES
                )
        );

    $query->where(function ($visibilityQuery) use (
        $visibleLeadIds,
        $referenceLeadIds
    ) {
        // Preserve the existing normal listing rule.
        $visibilityQuery->whereIn(
            'lead_id',
            $visibleLeadIds
        );

        // Exact reference search can locate reviewed bookings.
        if (!empty($referenceLeadIds)) {
            $visibilityQuery->orWhereIn(
                'lead_id',
                $referenceLeadIds
            );
        }
    });
}

            $paymentsPaginator = (clone $query)
                ->setEagerLoads([])
                ->select('lead_id')
                ->selectRaw('MAX(created_at) as latest_created_at')
                ->groupBy('lead_id')
                ->orderByDesc('latest_created_at')
                ->paginate($perPage)
                ->appends($request->query());

            $pageLeadIds = collect($paymentsPaginator->items())
                ->pluck('lead_id')
                ->filter()
                ->values();

            $allPayments = collect();
            if ($pageLeadIds->isNotEmpty()) {
                $allPayments = (clone $query)
                    ->whereIn('lead_id', $pageLeadIds->all())
                    ->orderBy('created_at', 'desc')
                    ->get();
            }

            $auditsByFollowup = PaymentAuditTrail::whereIn('lead_followup_id', $allPayments->pluck('id'))
                ->orderBy('created_at', 'desc')->get()->groupBy('lead_followup_id');

                $referencesByLead = PaymentAuditTrail::withReversed()
    ->join(
        'lead_followups as reference_followups',
        'reference_followups.id',
        '=',
        'payment_audit_trail.lead_followup_id'
    )
    ->whereIn('reference_followups.lead_id', $pageLeadIds->all())
    ->get([
        'reference_followups.lead_id',
        PaymentAuditTrail::hasPaymentReferenceColumn()
            ? 'payment_audit_trail.payment_reference'
            : DB::raw('NULL AS payment_reference'),
        'payment_audit_trail.narration',
    ])
    ->groupBy('lead_id')
    ->map(function ($audits) {
        return $audits
            ->flatMap(function ($audit) {
                return \App\Services\Payments\PaymentReferenceExtractor::forPayment(
                    $audit->payment_reference,
                    $audit->narration
                );
            })
            ->unique()
            ->values()
            ->all();
    });

            // Filters select bookings, not which installments contribute to their balance.
            // PaymentAuditTrail's effective scope excludes audited reversals, as in
            // EffectiveCustomerPayments. Batch both readers for the current page.
         $approvedByLead = app(\App\Services\EffectiveCustomerPayments::class)
    ->approvedTotalsByLead($pageLeadIds);
            $pricingByLead = LeadFollowup::latestPricingSnapshotsForLeads($pageLeadIds);

            // Group by lead_id and process
            $mappedPayments = $allPayments
                ->groupBy('lead_id')
                ->map(function ($group) use ($auditsByFollowup, $approvedByLead, $pricingByLead,$referencesByLead) {
                    // Get the latest followup entry
                    $latest = $group->sortByDesc('created_at')->first();
                    $client = $latest->enquiry->client ?? null;
                    $ride = $latest->enquiry->rideSegments->first() ?? null;
                    $totalAmount = (float) ($pricingByLead->get($latest->lead_id)?->total_amount ?? 0);

                    // Calculate received amount only from approved payments (audit trail status = 1)
                    $groupAudits = $group->pluck('id')
                        ->flatMap(fn ($id) => $auditsByFollowup->get($id, collect()));
                    $totalReceivedApproved = round((float) $approvedByLead->get($latest->lead_id, 0), 2);

                    // Also calculate total received as the sum of received_amount fields on followup records
                    // This represents the receipts submitted by users (may be unreviewed)
                    $totalReceivedFromFollowups = (float) $group->sum(function ($g) {
                        return (float) ($g->received_amount ?? 0);
                    });

                    // Determine whether ALL payment followups in this group have been
                    // reviewed (i.e. have an audit entry with payment_status 1 or 2).
                    // We only want to remove the lead from listing when every payment
                    // followup for that lead has been approved/rejected. If some remain
                    // unreviewed, the lead should stay visible.
                    $followupIds = $group->pluck('id')->toArray();
                    $reviewedFollowupCount = $groupAudits
                        ->whereIn('payment_status', PaymentAuditTrail::FINAL_REVIEW_STATUSES)
                        ->pluck('lead_followup_id')->unique()->count();

                    $allFollowupsReviewed = count($followupIds) > 0 && $reviewedFollowupCount >= count($followupIds);

                    // Current payment state uses effective approved cash, not submitted attempts.
                    $paymentStatus = 'Unpaid';
                    if ($totalReceivedApproved >= $totalAmount && $totalAmount > 0) {
                        $paymentStatus = 'Full Paid';
                    } elseif ($totalReceivedApproved > 0) {
                        $paymentStatus = 'Partial Paid';
                    }

                    // Get latest audit trail
                    $latestAudit = $auditsByFollowup->get($latest->id, collect())->first();

                    // Determine audit status: prefer latest audit. Do not infer approval from
                    // unreviewed followup receipts. If the approved payments already cover
                    // the total, mark as approved.
                    $auditStatus = $latestAudit ? $latestAudit->payment_status : null;
                    if ($totalAmount > 0 && $totalReceivedApproved >= $totalAmount) {
                        $auditStatus = 1; // approved
                    }

                    return (object) [
                        'followup_id' => $latest->id,
                        'lead_id' => $latest->lead_id,
                        'payment_references' => $referencesByLead->get(
                            $latest->lead_id,
                            []
                        ),
                        'first_name' => $client->name ?? '',
                        'phone_number' => $client->contact_number ?? '',
                        'email' => $client->email ?? '',
                        'whatsapp_number' => $client->alternate_number ?? '',
                        'address' => $client->address ?? '',
                        'country_name' => $client->country->name ?? 'N/A',
                        'city_name' => $client->city->name ?? 'N/A',
                        'from_date' => $ride->from_date ?? null,
                        'to_date' => $ride->to_date ?? null,
                        'from_place' => $ride->from_place ?? '',
                        'to_place' => $ride->to_place ?? '',
                        'total_amount' => $totalAmount,
                        'received_amount' => $totalReceivedFromFollowups, // Sum of submitted receipts (may be unreviewed)
                        'received_amount_approved' => $totalReceivedApproved,
                        'balance' => max(0, round($totalAmount - $totalReceivedApproved, 2)),
                        'excess' => max(0, round($totalReceivedApproved - $totalAmount, 2)),
                        'status' => $latest->status ?? 'pending',
                        'created_at' => $latest->created_at,
                        'payment_status' => $paymentStatus,
                        'service_ids' => $latest->service_ids,
                        'audit_status' => $auditStatus,
                        'all_followups_reviewed' => $allFollowupsReviewed
                    ];
                });

            $payments = $mappedPayments->values();

            // Get services for filter dropdown (same as refund notes)
            $services = Service::select('id', 'service')->get();

            $reviewSummary = $this->reviewSummary();

            return view('admin.account.payment-review.payment-review', compact('payments', 'paymentsPaginator', 'services', 'serviceDate', 'serviceName', 'status', 'paymentStatus', 'fromDate', 'toDate', 'reviewSummary', 'pendingLeadCount'));
        } catch (\Exception $e) {
            Log::error("Error in payment review index: " . $e->getMessage());
            return view('admin.account.payment-review.payment-review', [
                'payments' => collect(),
                'services' => collect(),
                'serviceDate' => null,
                'serviceName' => null,
                'status' => null,
                'paymentStatus' => null
            ]);
        }
    }

    /**
     * Read-only header cards for the redesigned page (all payments, independent of list filters).
     */
    private function reviewSummary(): array
    {
        $pending = LeadFollowup::query()
            ->whereNotNull('received_amount')->where('received_amount', '>', 0)
            ->whereIn('status', [LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED])
            ->whereDoesntHave('paymentAuditTrail', fn ($q) => $q->withReversed()->whereIn('payment_status', PaymentAuditTrail::FINAL_REVIEW_STATUSES));
        $stale = (clone $pending)->where('created_at', '<', now()->subHours(72));
        $oldestStale = (clone $stale)->with('enquiry.client')->orderBy('created_at')->first();
        $oldest = (clone $pending)->min('created_at');

        // Approval time comes from the recorded approval event (same source as the
        // approved_from/approved_to filter), never from created_at/updated_at.
        $approvalEvents = function ($events) {
            $events->from('activity_audits as approval_events')
                ->whereColumn('approval_events.entity_id', 'payment_audit_trail.id')
                ->where('approval_events.entity_type', PaymentAuditTrail::class)
                ->where('approval_events.module', 'payment')
                ->where('approval_events.action', 'approved');
        };
        // ActivityAuditService records approvals best-effort; without its table there
        // is no reliable approval time, so the card shows none instead of failing.
        $approvedToday = !\Illuminate\Support\Facades\Schema::hasTable('activity_audits') ? collect() : PaymentAuditTrail::where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->select(['payment_audit_trail.id', 'payment_audit_trail.paid_amount', 'payment_audit_trail.created_at'])
            ->selectSub(function ($events) use ($approvalEvents) {
                $approvalEvents($events);
                $events->selectRaw('MAX(approval_events.created_at)');
            }, 'approved_event_at')
            ->whereExists(function ($events) use ($approvalEvents) {
                $approvalEvents($events);
                $events->selectRaw('1')
                    ->whereBetween('approval_events.created_at', [now()->startOfDay(), now()->endOfDay()]);
            })
            ->get();
        $decisionHours = $approvedToday->map(fn ($a) => $a->created_at && $a->approved_event_at
            ? $a->created_at->diffInMinutes(Carbon::parse($a->approved_event_at)) / 60 : null)->filter(fn ($h) => $h !== null);

        return [
            'pending_count' => (clone $pending)->count(),
            'pending_amount' => (float) (clone $pending)->sum('received_amount'),
            'oldest_days' => $oldest ? (int) Carbon::parse($oldest)->startOfDay()->diffInDays(now()->startOfDay()) : null,
            'approved_today_count' => $approvedToday->count(),
            'approved_today_amount' => (float) $approvedToday->sum('paid_amount'),
            'avg_decision_hours' => $decisionHours->isNotEmpty() ? round($decisionHours->avg(), 1) : null,
            'rejected_week_count' => PaymentAuditTrail::where('payment_status', PaymentAuditTrail::STATUS_REJECTED)
                ->whereBetween('updated_at', [now()->startOfWeek(), now()->endOfWeek()])->count(),
            'stale_count' => (clone $stale)->count(),
            'stale_amount' => (float) (clone $stale)->sum('received_amount'),
            'stale_oldest_client' => $oldestStale?->enquiry?->client?->name,
        ];
    }

    public function show($id)
    {
        // Ensure user is authenticated
        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Get detailed payment information for the modal
        $followup =
        LeadFollowup::with([
            'enquiry.client.country',
            'enquiry.client.city',
            'enquiry.rideSegments',

            /*
            |--------------------------------------------------------------------------
            | Assigned Sales Person
            |--------------------------------------------------------------------------
            */
            'enquiry.representative',
        ])
        ->findOrFail(
            $id
        );

        // Current agreed booking price, separate from historical payment price.
        $currentPricing = LeadFollowup::latestPricingSnapshot(
            (string) $followup->lead_id
        );

        $currentBookingAmount = $currentPricing !== null
            ? (float) $currentPricing->total_amount
            : (float) ($followup->total_amount ?? 0);

        $currentApprovedReceived = (float) PaymentAuditTrail::query()
            ->whereHas('leadFollowup', function ($query) use ($followup) {
                $query->where('lead_id', $followup->lead_id);
            })
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->sum('paid_amount');

        // Get payment history for this lead from PaymentAuditTrail (to avoid duplicates)
        // Resolved once per request, not per history row or per field.
        $reversalsAvailable = \App\Support\PaymentReversalPresenter::available();
        $actorCanReverse = $reversalsAvailable && \App\Support\PaymentApprovalAccess::allows(auth()->user());
        $paymentHistory = PaymentAuditTrail::withReversed()
            ->with(array_merge(['leadFollowup.followedBy'], \App\Support\PaymentReversalPresenter::with($reversalsAvailable)))
            ->whereHas('leadFollowup', function ($query) use ($followup) {
                $query->where('lead_id', $followup->lead_id);
            })
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($auditTrail) use ($reversalsAvailable, $actorCanReverse) {
                $followupRecord = $auditTrail->leadFollowup;
                $reversal = $reversalsAvailable ? $auditTrail->reversal : null;
                $reversalDetails = \App\Support\PaymentReversalPresenter::details($auditTrail, $reversalsAvailable);

                // Determine status text based on audit trail payment_status
                $statusText = '';
                switch ($auditTrail->payment_status) {
                    case 1:
                        $statusText = 'Payment Approved';
                        break;
                    case 2:
                        $statusText = 'Payment Rejected';
                        break;
                    case 3:
                        $statusText = 'Full Payment Received';
                        break;
                    case 4:
                        $statusText = 'Partial Payment Received';
                        break;
                    default:
                        $statusText = 'Payment Pending';
                }

                return [
                    'id' => $followupRecord ? $followupRecord->id : $auditTrail->id,
                     'amount' => $auditTrail->paid_amount,
                    'payment_audit_id' => $auditTrail->id,
                    'reversed' => $reversal !== null,
                    'deleted' => $reversalDetails['deleted'], // T-064: Deleted vs Reversed label
                    'reversal' => $reversal?->makeHidden('actor'),
                    'can_reverse' => $actorCanReverse
                        && $reversal === null && (int) $auditTrail->payment_status === 1 && (float) $auditTrail->paid_amount > 0,
                    'reversal_reason' => $reversalDetails['reversal_reason'],
                    'reversed_at' => $reversalDetails['reversed_at'],
                    'reversed_by_name' => $reversalDetails['reversed_by_name'],
                    'reversed_by_role' => $reversalDetails['reversed_by_role'],
                    'total_amount' => $followupRecord ? $followupRecord->total_amount : 0,
                    'status' => $auditTrail->payment_status,
                    'status_text' => $statusText,
                    'created_at' => $auditTrail->created_at,
                    'followup_note' => $followupRecord ? $followupRecord->followup_note : $auditTrail->narration,
                    'file' => $followupRecord ? $followupRecord->file : null,
                    'created_by_name' => $followupRecord && $followupRecord->followedBy ? $followupRecord->followedBy->name : null,
                    'created_by_email' => $followupRecord && $followupRecord->followedBy ? $followupRecord->followedBy->email : null,
                    'created_by_id' => $auditTrail->created_by,
                    'payment_method' => $followupRecord ? $followupRecord->payment_method : $auditTrail->payment_method,
                    'paid_date' => $followupRecord ? $followupRecord->paid_date : $auditTrail->paid_date,
                    'audit_trail' => [
                    'payment_method' => $auditTrail->payment_method,
                    'paid_date' => $auditTrail->paid_date,
                    'narration' => $auditTrail->narration,
                    'payment_reference' => $auditTrail->payment_reference,
                    'payment_references' =>
                        \App\Services\Payments\PaymentReferenceExtractor::forPayment(
                            $auditTrail->payment_reference,
                            $auditTrail->narration
                        ),
                    'payment_status' => $auditTrail->payment_status
                ]
                ];
            });

        // Get services
        $services = [];
        if ($followup->service_ids) {
            $serviceIds = is_array($followup->service_ids) ? $followup->service_ids : json_decode($followup->service_ids, true);
            $services = Service::whereIn('id', $serviceIds)->get();
        }

        // Get extra services
        $extraServices = [];
        if ($followup->extra_service_ids) {
            $extraServiceIds = is_array($followup->extra_service_ids) ? $followup->extra_service_ids : json_decode($followup->extra_service_ids, true);
            $extraServices = ExtraService::whereIn('id', $extraServiceIds)->get();
        }

        $latestAudit = PaymentAuditTrail::where('lead_followup_id', $followup->id)
            ->orderBy('created_at', 'desc')
            ->first();

      $representative =
    $followup
        ->enquiry
        ?->representative;


return response()->json([

    'followup' =>
        $followup,

        'current_booking_amount' => $currentBookingAmount,
        'current_approved_received' => $currentApprovedReceived,
        'current_balance' => max(0, $currentBookingAmount - $currentApprovedReceived),
        'current_excess' => max(0, $currentApprovedReceived - $currentBookingAmount),

    'client' =>
        $followup
            ->enquiry
            ?->client,

    'representative' =>
        $representative
            ? [
                'id' =>
                    $representative->id,

                'name' =>
                    $representative->name,

                'email' =>
                    $representative->email
                    ?? null,
            ]
            : null,

    'rides' =>
        $followup
            ->enquiry
            ?->rideSegments
        ?? [],

    'services' =>
        $services,

    'extraServices' =>
        $extraServices,

    'paymentHistory' =>
        $paymentHistory,

    'latestAudit' =>
        $latestAudit,

]);
    }

    public function approve(Request $request, $id)
    {
        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validator = $request->validate([
            'payment_method' => ['required', 'string', new \App\Rules\SafeText()],
            'received_date' => 'required|date|before_or_equal:today',
            'narration' => ['nullable', 'string', new \App\Rules\SafeText()],
            // Any banking/provider format (spaces, punctuation, leading zeros) is
            // stored exactly; only NUL/control bytes and invalid UTF-8 are refused.
            'payment_reference' => [
                'nullable',
                'string',
                // Implicit rule: also runs for trim-empty input (NUL, VT, spaces),
                // which Laravel otherwise skips for max/SafeText. Max 150 chars.
                new \App\Rules\PaymentReferenceInput(),
            ],
        ]);

        // PaymentReferenceInput has checked the original input before normalization.
        // Keep the previous business behavior: trim outer whitespace only.
        if ($request->has('payment_reference')
            && is_string($request->input('payment_reference'))) {

            $reference = trim($request->input('payment_reference'));

            $request->merge([
                'payment_reference' => $reference === '' ? null : $reference,
            ]);
        }

        if (!$validator) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed'
            ], 422);
        }

        $this->ensurePaymentReferenceAvailable($request);

       $canSelectPastDate = in_array(auth()->user()->authorizationRole(), [
            \App\Models\UserType::SUPER_ADMIN,
            ...\App\Models\UserType::ACCOUNTS_ROLES,
        ], true);

        if (!$canSelectPastDate && $request->received_date < date('Y-m-d')) {
            return response()->json([
                'success' => false,
                'message' => 'Only Super Admin and Accounts roles can select a past date.',
            ], 403);
        }

        LeadFollowup::findOrFail($id);

        // Parse received_date to Y-m-d format (start of day) before opening the transaction.
        try {
            $parsedPaidDate = \Carbon\Carbon::createFromFormat('Y-m-d', $request->received_date)->startOfDay()->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Please select a valid date.'
            ], 422);
        }

        DB::beginTransaction();
        try {
            // Lead -> follow-up -> audit locks, then re-check under the lock.
            [$originalFollowup, $latestAudit, $finalized] = $this->lockPaymentForDecision($id);

            if ($response = $this->paymentDecisionConflict($originalFollowup, $latestAudit, $finalized)) {
                DB::rollBack();
                return $response;
            }

            // Get latest followup for this lead
            $latestFollowup = LeadFollowup::where('lead_id', $originalFollowup->lead_id)
                ->orderBy('created_at', 'desc')
                ->first();

            // Create NEW followup for approval with correct status codes
            $newFollowup = LeadFollowup::create([
                'id' => Str::uuid(),
                'parent_followup_id' => $originalFollowup->id,
                'lead_id' => $latestFollowup->lead_id,
                'followed_by' => auth()->id(),
                'followup_note' => 'Payment Approved',
                'status' => 8, // 8 = Approve (as per your status codes)
                'received_amount' => $originalFollowup->received_amount,
                'total_amount' => $latestFollowup->total_amount,
                'service_ids' => $latestFollowup->service_ids,
                'extra_service_ids' => $latestFollowup->extra_service_ids,
                'file' => $latestFollowup->file,
                // Preserve service/discount details so approval doesn't lose per-service discounts
                'service_amount' => $latestFollowup->service_amount ?? null,
                'discount_amount' => $latestFollowup->discount_amount ?? null,
                'service_details' => $latestFollowup->service_details ?? null,
                'next_followup_date' => $latestFollowup->next_followup_date,
            ]);

            $oldPaymentStatus = $latestAudit?->payment_status;
            $paymentAudit = $this->approveSubmittedPayment($originalFollowup, $latestAudit, $parsedPaidDate, $request, 'Payment approved');

            app(ActivityAuditService::class)->record(
                'payment',
                'approved',
                $paymentAudit,
                ['payment_status' => $oldPaymentStatus],
                [
                    'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
                    'approved_by' => auth()->id(),
                ],
                [
                    'lead_id' => $originalFollowup->lead_id,
                    'client_id' => $originalFollowup->enquiry?->client_id,
                    'followup_id' => $originalFollowup->id,
                    'amount' => $originalFollowup->received_amount,
                ]
            );

            Log::info('Payment approved successfully', [
                'followup_id' => $newFollowup->id,
                'paid_amount' => $originalFollowup->received_amount,
                'paid_date' => $request->received_date,
                'payment_method' => $request->payment_method,
                'narration' => $request->narration
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Payment approved successfully!',
                'new_followup_id' => $newFollowup->id
            ]);
        } catch (\Exception $e) {
            Log::error('Payment approval failed: ' . $e->getMessage());
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => $this->safeDecisionError('approved', $e)
            ], 500);
        }
    }

    public function reject(Request $request, $id)
    {
        // Ensure user is authenticated
        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $request->validate([
            'narration' => 'nullable|string'
        ]);

        LeadFollowup::findOrFail($id);

        DB::beginTransaction();
        try {
            // Lead -> follow-up -> audit locks, then re-check under the lock.
            [$originalFollowup, $latestAudit, $finalized] = $this->lockPaymentForDecision($id);

            if ($response = $this->paymentDecisionConflict($originalFollowup, $latestAudit, $finalized)) {
                DB::rollBack();
                return $response;
            }

            // Get latest followup for this lead
            $latestFollowup = LeadFollowup::where('lead_id', $originalFollowup->lead_id)
                ->orderBy('created_at', 'desc')
                ->first();

            // Create NEW followup for rejection with correct status codes
            $newFollowup = LeadFollowup::create([
                'id' => Str::uuid(),
                'parent_followup_id' => $originalFollowup->id,
                'lead_id' => $latestFollowup->lead_id,
                'followed_by' => auth()->id(),
                'followup_note' => 'Payment Rejected',
                'status' => 9, // 9 = Reject (as per your status codes)
                'received_amount' => $originalFollowup->received_amount,
                'total_amount' => $latestFollowup->total_amount,
                'service_ids' => $latestFollowup->service_ids,
                'extra_service_ids' => $latestFollowup->extra_service_ids,
                'file' => $latestFollowup->file,
                // Preserve breakdown and discounts when creating rejection followup
                'service_amount' => $latestFollowup->service_amount ?? null,
                'discount_amount' => $latestFollowup->discount_amount ?? null,
                'service_details' => $latestFollowup->service_details ?? null,
                'next_followup_date' => $latestFollowup->next_followup_date,
            ]);

            // Finalize the submitted payment's own audit (canonical target), as
            // rejectAll() and rejectHistory() do, so it leaves the pending queue
            // and can no longer be approved afterwards.
            $oldPaymentStatus = $latestAudit?->payment_status;
            $paymentAudit = $this->rejectSubmittedPayment($originalFollowup, $latestAudit, $request, 'Payment rejected');

            app(ActivityAuditService::class)->record(
                'payment',
                'rejected',
                $paymentAudit,
                ['payment_status' => $oldPaymentStatus],
                [
                    'payment_status' => PaymentAuditTrail::STATUS_REJECTED,
                    'rejection_reason' => $request->narration ?? null,
                ],
                [
                    'lead_id' => $originalFollowup->lead_id,
                    'client_id' => $originalFollowup->enquiry?->client_id,
                    'followup_id' => $originalFollowup->id,
                    'amount' => $originalFollowup->received_amount,
                ]
            );
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Payment rejected successfully!',
                'new_followup_id' => $newFollowup->id
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => $this->safeDecisionError('rejected', $e)
            ], 500);
        }
    }

    public function approveHistory(Request $request, $id)
    {

        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $request->validate([
            'payment_method' => ['required', 'string', new \App\Rules\SafeText()],
            'received_date' => 'required|date|before_or_equal:today',
            'narration' => ['nullable', 'string', new \App\Rules\SafeText()],
            // Any banking/provider format (spaces, punctuation, leading zeros) is
            // stored exactly; only NUL/control bytes and invalid UTF-8 are refused.
            'payment_reference' => [
                'nullable',
                'string',
                // Implicit rule: also runs for trim-empty input (NUL, VT, spaces),
                // which Laravel otherwise skips for max/SafeText. Max 150 chars.
                new \App\Rules\PaymentReferenceInput(),
            ],
        ]);

        // PaymentReferenceInput has checked the original input before normalization.
        // Keep the previous business behavior: trim outer whitespace only.
        if ($request->has('payment_reference')
            && is_string($request->input('payment_reference'))) {

            $reference = trim($request->input('payment_reference'));

            $request->merge([
                'payment_reference' => $reference === '' ? null : $reference,
            ]);
        }

        $this->ensurePaymentReferenceAvailable($request);

       $canSelectPastDate = in_array(auth()->user()->authorizationRole(), [
            \App\Models\UserType::SUPER_ADMIN,
            ...\App\Models\UserType::ACCOUNTS_ROLES,
        ], true);

        if (!$canSelectPastDate && $request->received_date < date('Y-m-d')) {
            return response()->json([
                'success' => false,
                'message' => 'Only Super Admin and Accounts roles can select a past date.',
            ], 403);
        }

        LeadFollowup::findOrFail($id);

        // Parse received_date to Y-m-d format (start of day) before opening the transaction.
        try {
            $parsedPaidDate = \Carbon\Carbon::createFromFormat('Y-m-d', $request->received_date)->startOfDay()->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Please select a valid date.'
            ], 422);
        }

        DB::beginTransaction();
        try {
            // Lead -> follow-up -> audit locks, then re-check under the lock.
            [$originalFollowup, $latestAudit, $finalized] = $this->lockPaymentForDecision($id);

            if ($response = $this->paymentDecisionConflict($originalFollowup, $latestAudit, $finalized)) {
                DB::rollBack();
                return $response;
            }

            // Get latest followup for this lead to copy all data
            $latestFollowup = LeadFollowup::where('lead_id', $originalFollowup->lead_id)
                ->orderBy('created_at', 'desc')
                ->first();

            // Create NEW followup entry for approval (don't update existing)
            $newFollowup = LeadFollowup::create([
                'id' => Str::uuid(),
                'parent_followup_id' => $originalFollowup->id,
                'lead_id' => $originalFollowup->lead_id,
                'followed_by' => auth()->id(),
                'followup_note' => 'Payment Approved (from history)',
                'status' => 8, // 8 = Approve
                'received_amount' => $originalFollowup->received_amount,
                'total_amount' => $latestFollowup->total_amount,
                'service_ids' => $latestFollowup->service_ids,
                'extra_service_ids' => $latestFollowup->extra_service_ids,
                'file' => $originalFollowup->file, // Keep original receipt file
                // Preserve service/discount details
                'service_amount' => $latestFollowup->service_amount ?? null,
                'discount_amount' => $latestFollowup->discount_amount ?? null,
                'service_details' => $latestFollowup->service_details ?? null,
                'next_followup_date' => $latestFollowup->next_followup_date,
            ]);

            $oldPaymentStatus = $latestAudit?->payment_status;
            $paymentAudit = $this->approveSubmittedPayment($originalFollowup, $latestAudit, $parsedPaidDate, $request, 'Payment approved (from history)');

            app(ActivityAuditService::class)->record(
                'payment',
                'approved',
                $paymentAudit,
                ['payment_status' => $oldPaymentStatus],
                [
                    'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
                    'approved_by' => auth()->id(),
                ],
                [
                    'lead_id' => $originalFollowup->lead_id,
                    'client_id' => $originalFollowup->enquiry?->client_id,
                    'followup_id' => $originalFollowup->id,
                    'amount' => $originalFollowup->received_amount,
                ]
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Payment approved successfully.'
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Error approving payment history: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $this->safeDecisionError('approved', $e)
            ], 500);
        }
    }

    public function rejectHistory(Request $request, $id)
    {
        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $request->validate([
            'narration' => 'nullable|string'
        ]);

        LeadFollowup::findOrFail($id);

        DB::beginTransaction();
        try {
            // Lead -> follow-up -> audit locks, then re-check under the lock.
            [$originalFollowup, $latestAudit, $finalized] = $this->lockPaymentForDecision($id);

            if ($response = $this->paymentDecisionConflict($originalFollowup, $latestAudit, $finalized)) {
                DB::rollBack();
                return $response;
            }

            // Get latest followup for this lead to copy all data
            $latestFollowup = LeadFollowup::where('lead_id', $originalFollowup->lead_id)
                ->orderBy('created_at', 'desc')
                ->first();

            // Create NEW followup entry for rejection (don't update existing)
            $newFollowup = LeadFollowup::create([
                'id' => Str::uuid(),
                'parent_followup_id' => $originalFollowup->id,
                'lead_id' => $originalFollowup->lead_id,
                'followed_by' => auth()->id(),
                'followup_note' => 'Payment Rejected (from history)',
                'status' => 9, // 9 = Reject
                'received_amount' => $originalFollowup->received_amount,
                'total_amount' => $latestFollowup->total_amount,
                'service_ids' => $latestFollowup->service_ids,
                'extra_service_ids' => $latestFollowup->extra_service_ids,
                'file' => $originalFollowup->file, // Keep original receipt file
                // Preserve service breakdown and discounts
                'service_amount' => $latestFollowup->service_amount ?? null,
                'discount_amount' => $latestFollowup->discount_amount ?? null,
                'service_details' => $latestFollowup->service_details ?? null,
                'next_followup_date' => $latestFollowup->next_followup_date,
            ]);

            // Finalize the submitted payment's own audit (existing history-rejection fields).
            $oldPaymentStatus = $latestAudit?->payment_status;

            $paymentAudit = $this->rejectSubmittedPayment(
                $originalFollowup,
                $latestAudit,
                $request,
                'Payment rejected'
            );
            app(ActivityAuditService::class)->record(
                'payment',
                'rejected',
                $paymentAudit,
                ['payment_status' => $oldPaymentStatus],
                [
                    'payment_status' => PaymentAuditTrail::STATUS_REJECTED,
                    'rejection_reason' => $request->narration ?? null,
                ],
                [
                    'lead_id' => $originalFollowup->lead_id,
                    'client_id' => $originalFollowup->enquiry?->client_id,
                    'followup_id' => $originalFollowup->id,
                    'amount' => $originalFollowup->received_amount,
                ]
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Payment rejected successfully.'
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Error rejecting payment history: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $this->safeDecisionError('rejected', $e)
            ], 500);
        }
    }

    public function approveAll(Request $request, $id)
    {
        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Same field rules as individual/history approval. References are per
        // installment (payment_references[<followup id>]) because each installment
        // can carry a different bank/UPI ID; all input is validated before any write.
        $request->validate([
            'payment_method' => ['required', 'string', new \App\Rules\SafeText()],
            'received_date' => 'required|date|before_or_equal:today',
            'narration' => ['nullable', 'string', new \App\Rules\SafeText()],
            'payment_references' => ['nullable', 'array', 'max:100'],
            'payment_references.*' => ['nullable', 'string', new \App\Rules\PaymentReferenceInput()],
        ]);
        $bulkReferences = [];
        foreach ((array) $request->input('payment_references', []) as $followupKey => $value) {
            $value = is_string($value) ? trim($value) : '';
            if ($value !== '') {
                $bulkReferences[(string) $followupKey] = $value;
            }
        }
        if ($bulkReferences && !PaymentAuditTrail::hasPaymentReferenceColumn()) {
            throw ValidationException::withMessages([
                'payment_references' => 'Payment references are temporarily unavailable. Try again after the database update.',
            ]);
        }

       $canSelectPastDate = in_array(auth()->user()->authorizationRole(), [
            \App\Models\UserType::SUPER_ADMIN,
            ...\App\Models\UserType::ACCOUNTS_ROLES,
        ], true);

        if (!$canSelectPastDate && $request->received_date < date('Y-m-d')) {
            return response()->json([
                'success' => false,
                'message' => 'Only Super Admin and Accounts roles can select a past date.',
            ], 403);
        }

        try {
            $parsedPaidDate = \Carbon\Carbon::createFromFormat('Y-m-d', $request->received_date)
                ->startOfDay()
                ->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Please select a valid date.'
            ], 422);
        }

       DB::beginTransaction();

try {
    $processedCount = 0;

            $originalFollowup = LeadFollowup::findOrFail($id);

            // Serialize payment decisions and reversals for this lead.
\App\Models\Lead::whereKey($originalFollowup->lead_id)
    ->lockForUpdate()
    ->firstOrFail();

            // Get all payment-related followups for this lead that have partial/full payment status
            $paymentFollowups = LeadFollowup::where('lead_id', $originalFollowup->lead_id)
                ->whereNotNull('received_amount')
                ->where('received_amount', '>', 0)
                ->whereIn('status', [
                    LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                    LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                ])
                ->get();

            // Filter to only include followups that don't have approved/rejected audit trails
           $followupsToProcess = $paymentFollowups->filter(function ($followup) {
    // Include reversed audits when checking whether this payment
    // was already finalized. Reversal does not reopen an installment.
    $alreadyFinalized = PaymentAuditTrail::withReversed()
        ->where('lead_followup_id', $followup->id)
        ->whereIn(
            'payment_status',
            PaymentAuditTrail::FINAL_REVIEW_STATUSES
        )
        ->exists();

    return !$alreadyFinalized;
});

            // Every supplied reference must belong to an installment approved by
            // this request; otherwise nothing is written.
            $unknownReferences = array_diff(
                array_keys($bulkReferences),
                $followupsToProcess->pluck('id')->map(fn ($followupId) => (string) $followupId)->all()
            );
            if ($unknownReferences) {
                throw ValidationException::withMessages([
                    'payment_references' => 'Payment references were supplied for installments that are not awaiting approval on this booking. No payments were approved.',
                ]);
            }

          foreach ($followupsToProcess as $followup) {

    $followup = LeadFollowup::whereKey($followup->id)
        ->lockForUpdate()
        ->firstOrFail();

    $existingFinalAudit = PaymentAuditTrail::withReversed()
        ->where('lead_followup_id', $followup->id)
        ->whereIn(
            'payment_status',
            PaymentAuditTrail::FINAL_REVIEW_STATUSES
        )
        ->exists();

    if ($existingFinalAudit) {
        continue;
    }
                // Update follow-up status to approve (8 = Approve)
                $followup->status = 8;
                $followup->followup_note = 'Payment Approved (Approve All)';
                $followup->save();

                // Find and update existing audit trail entry or create new one
                $auditTrail = PaymentAuditTrail::withReversed()
    ->where('lead_followup_id', $followup->id)
    ->lockForUpdate()
    ->first();
                $oldPaymentStatus = $auditTrail?->payment_status;

                if ($auditTrail) {
                    $auditTrail->payment_status = 1; // 1 = Approve
                    $auditTrail->payment_method = $request->payment_method;
                    $auditTrail->paid_date = $parsedPaidDate;
                    $auditTrail->narration = $request->narration ?? ($auditTrail->narration . ' [Approved via Approve All]');
                    // A supplied reference replaces; otherwise the stored one is kept.
                    if (isset($bulkReferences[(string) $followup->id])) {
                        $auditTrail->payment_reference = $bulkReferences[(string) $followup->id];
                    }
                    $auditTrail->save();
                    Log::info('Audit trail updated for followup ID: ' . $followup->id);
                } else {
                    $auditTrail = PaymentAuditTrail::create([
                        'id' => Str::uuid(),
                        'lead_followup_id' => $followup->id,
                        'paid_amount' => $followup->received_amount,
                        'paid_date' => $parsedPaidDate,
                        'payment_method' => $request->payment_method,
                        'narration' => $request->narration ?? 'Payment approved via Approve All',
                        'payment_status' => 1, // 1 = Approve
                        'created_by' => auth()->id(),
                        ...(isset($bulkReferences[(string) $followup->id])
                            ? ['payment_reference' => $bulkReferences[(string) $followup->id]] : []),
                    ]);
                }

                app(ActivityAuditService::class)->record(
                    'payment',
                    'approved',
                    $auditTrail,
                    ['payment_status' => $oldPaymentStatus],
                    [
                        'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
                        'approved_by' => auth()->id(),
                    ],
                    [
                        'lead_id' => $followup->lead_id,
                        'client_id' => $followup->enquiry?->client_id,
                        'followup_id' => $followup->id,
                        'amount' => $followup->received_amount,
                    ]
                );
                $processedCount++;
            }
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Successfully approved {$processedCount} payments."
            ]);
        } catch (ValidationException $e) {
            // Invalid bulk input: nothing was written.
            DB::rollback();
            throw $e;
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Error approving all payments: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $this->safeDecisionError('approved', $e)
            ], 500);
        }
    }

    public function rejectAll(Request $request, $id)
    {
        if (!auth()->check()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $request->validate([
            'narration' => 'nullable|string'
        ]);

       DB::beginTransaction();

try {
    $processedCount = 0;

            $originalFollowup = LeadFollowup::findOrFail($id);
            // Serialize payment decisions and reversals for this lead.
\App\Models\Lead::whereKey($originalFollowup->lead_id)
    ->lockForUpdate()
    ->firstOrFail();

            // Get all payment-related followups for this lead that have partial/full payment status
            $paymentFollowups = LeadFollowup::where('lead_id', $originalFollowup->lead_id)
                ->whereNotNull('received_amount')
                ->where('received_amount', '>', 0)
                ->whereIn('status', [
                    LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                    LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                ])
                ->get();

            // Filter to only include followups that don't have approved/rejected audit trails
           $followupsToProcess = $paymentFollowups->filter(function ($followup) {
    // Include reversed audits when checking whether this payment
    // was already finalized. Reversal does not reopen an installment.
    $alreadyFinalized = PaymentAuditTrail::withReversed()
        ->where('lead_followup_id', $followup->id)
        ->whereIn(
            'payment_status',
            PaymentAuditTrail::FINAL_REVIEW_STATUSES
        )
        ->exists();

    return !$alreadyFinalized;
});

           foreach ($followupsToProcess as $followup) {

    $followup = LeadFollowup::whereKey($followup->id)
        ->lockForUpdate()
        ->firstOrFail();

    $existingFinalAudit = PaymentAuditTrail::withReversed()
        ->where('lead_followup_id', $followup->id)
        ->whereIn(
            'payment_status',
            PaymentAuditTrail::FINAL_REVIEW_STATUSES
        )
        ->exists();

    if ($existingFinalAudit) {
        continue;
    }
                // Update follow-up status to reject (9 = Reject)
                $followup->status = 9;
                $followup->followup_note = 'Payment Rejected (Reject All)';
                $followup->save();

                // Find and update existing audit trail entry or create new one
               $auditTrail = PaymentAuditTrail::withReversed()
    ->where('lead_followup_id', $followup->id)
    ->lockForUpdate()
    ->first();
                $oldPaymentStatus = $auditTrail?->payment_status;

                if ($auditTrail) {
                    $auditTrail->payment_status = 2; // 2 = Reject
                    $auditTrail->narration = ($auditTrail->narration ?? '') . ' [Rejected via Reject All]';
                    $auditTrail->save();
                    Log::info('Audit trail updated for followup ID: ' . $followup->id);
                } else {
                    $auditTrail = PaymentAuditTrail::create([
                        'id' => Str::uuid(),
                        'lead_followup_id' => $followup->id,
                        'paid_amount' => $followup->received_amount,
                        'paid_date' => now(),
                        'payment_method' => 'Manual Rejection',
                        'narration' => $request->narration ?? 'Payment rejected via Reject All',
                        'payment_status' => 2, // 2 = Reject
                        'created_by' => auth()->id()
                    ]);
                }

                app(ActivityAuditService::class)->record(
                    'payment',
                    'rejected',
                    $auditTrail,
                    ['payment_status' => $oldPaymentStatus],
                    [
                        'payment_status' => PaymentAuditTrail::STATUS_REJECTED,
                        'rejection_reason' => $request->narration ?? null,
                    ],
                    [
                        'lead_id' => $followup->lead_id,
                        'client_id' => $followup->enquiry?->client_id,
                        'followup_id' => $followup->id,
                        'amount' => $followup->received_amount,
                    ]
                );
                $processedCount++;
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Successfully rejected {$processedCount} payments."
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Error rejecting all payments: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $this->safeDecisionError('rejected', $e)
            ], 500);
        }
    }


public function export(Request $request)
{
    $request->validate([
        'approved_from' => [
            'nullable',
            'date_format:Y-m-d',
        ],
        'approved_to' => [
            'nullable',
            'date_format:Y-m-d',
            'after_or_equal:approved_from',
        ],
    ]);

    try {

            if ($response = $this->abortLargeUnfilteredExport($request)) {
                return $response;
            }

           $filters = [
            'service_date' => $request->input('service_date'),
            'service_name' => $request->input('service_name'),
            'status' => $this->paymentReviewStatus($request),
            'payment_status' => $request->input('payment_status'),
            'search' => $request->input('search'),
            'from_date' => $request->input('from_date'),
            'to_date' => $request->input('to_date'),
            'approved_from' => $request->input('approved_from'),
             'approved_to' => $request->input('approved_to'),
        ];

            $fileName = 'payment_reports_' . date('Y-m-d_H-i-s') . '.xlsx';

            return Excel::download(new PaymentReportExport($filters, matchReviewVisibility: true), $fileName);
        } catch (\Exception $e) {
            Log::error('Error exporting payment report: ' . $e->getMessage());
            return redirect()->back()->with('error', 'The payment report could not be exported because of a server error. Please try again or contact support.');
        }
    }
}
