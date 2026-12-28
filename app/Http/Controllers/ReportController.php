<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use function App\Helpers\getRepresentativeIds;
use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\Service;
use App\Models\Lead;
use App\Models\User;
use App\Models\UserType;
use App\Models\ExtraService;
use App\Models\Product;
use App\Models\Target;
use function App\Helpers\extractPhoneWithoutCountryCode;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\SalesReportExport;
use App\Services\SalesAmountCalculator;
use Illuminate\Support\Facades\Log;

use Illuminate\Database\Eloquent\Builder;
use App\Services\Sales\SalesBookingCohortService;
use App\Services\Sales\SalesAchievementService;
use App\Services\Reports\ProfitLossSummaryService;
use App\Services\Owner\OwnerReportingPeriod;
use App\Services\TargetResolverService;

class ReportController extends Controller
{
    private function abortLargeUnfilteredExport(Request $request)
    {
        // payment_range=all only widens the P&L period, so on its own it does not count as a filter.
        $filters = collect($request->except(['format', '_token', 'page', 'payment_range']))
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

    private function normalizeIds($ids): array
    {
        if ($ids instanceof \Illuminate\Support\Collection) {
            $ids = $ids->toArray();
        }

        return array_map('strval', (array) $ids);
    }

    private function allowedRepresentativeIds(): ?array
    {
        $ids = getRepresentativeIds(auth()->user());

        // The existing helper uses null for an unrestricted oversight role.
        if ($ids === null) {
            return null;
        }

        return array_values(array_unique(array_filter($this->normalizeIds($ids))));
    }


private function profitLossAllowedRepresentativeIds(): ?array
{
    $role = auth()->user()?->authorizationRole();

    if (in_array($role, UserType::ACCOUNTS_ROLES, true)) {
        return null; // Company-wide P&L access
    }

    return $this->allowedRepresentativeIds();
}

private function applyProfitLossRepresentativeScope(
    Builder $query
): Builder {
    $ids = $this->profitLossAllowedRepresentativeIds();

    if ($ids === null) {
        return $query;
    }

    if (empty($ids)) {
        return $query->whereRaw('1 = 0');
    }

    return $query->whereHas(
        'enquiry',
        fn ($leadQuery) => $leadQuery
            ->whereIn('representative_user_id', $ids)
    );
}

private function assertProfitLossRepresentativeAllowed(
    $representativeId
): void {
    $ids = $this->profitLossAllowedRepresentativeIds();

    if ($ids !== null &&
        !in_array((string) $representativeId, $ids, true)) {
        abort(403, 'You are not allowed to access this report data.');
    }
}

    private function abortIfRepresentativeOutsideScope($representativeId): void
    {
        $allowedRepresentativeIds = $this->allowedRepresentativeIds();

        if ($allowedRepresentativeIds === null) {
            return;
        }

        if (!in_array((string) $representativeId, $allowedRepresentativeIds, true)) {
            abort(403, 'You are not allowed to access this report data.');
        }
    }

    private function applyRepresentativeScope(Builder $query): Builder
    {
        $allowedRepresentativeIds = $this->allowedRepresentativeIds();

        if ($allowedRepresentativeIds === null) {
            return $query;
        }

        if (empty($allowedRepresentativeIds)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('enquiry', function ($leadQuery) use ($allowedRepresentativeIds) {
            $leadQuery->whereIn('representative_user_id', $allowedRepresentativeIds);
        });
    }

    private function scopedSalesUsers()
    {
        $allowedRepresentativeIds = $this->allowedRepresentativeIds();

        $query = User::query()
            ->with('userType')
            ->where('status', 1)
            ->whereHas('userType', function ($userTypeQuery) {
                $userTypeQuery->whereIn('user_type', UserType::SALES_ROLES);
            });

        if ($allowedRepresentativeIds !== null) {
            if (empty($allowedRepresentativeIds)) {
                return collect();
            }

            $query->whereIn('id', $allowedRepresentativeIds);
        }

        return $query->orderBy('name')->get();
    }

    private function abortIfSalesRoleForSensitiveExport(): void
    {
        $role = auth()->user()?->authorizationRole();

        if (in_array($role, UserType::SALES_ROLES, true)) {
            abort(403, 'Sales roles are not allowed to export sensitive reports.');
        }
    }

    private function abortIfSalesRoleForSensitiveReport(): void
    {
        $role = auth()->user()?->authorizationRole();

        if (in_array($role, UserType::SALES_ROLES, true)) {
            abort(403, 'Sales roles are not allowed to access sensitive reports.');
        }
    }

    /**
     * Helper method to get users in hierarchy based on user types
     */
    private function getUsersInHierarchy()
    {
        try {
            return $this->scopedSalesUsers();
        } catch (\Throwable $e) {
            Log::error('Error getting scoped Sales users for report.', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
            ]);

            // A scope-resolution failure must never expand visibility.
            return collect();
        }
    }

    private function getPendingTransfersByLead($rows)
    {
        $leadIds = collect($rows)
            ->pluck('lead_id')
            ->filter()
            ->unique()
            ->values();

        if ($leadIds->isEmpty()) {
            return collect();
        }

        return \App\Models\LeadTransfer::query()
            ->with([
                'fromUser',
                'toUser',
                'requestedBy',
            ])
            ->whereIn('lead_id', $leadIds)
            ->where('status', 'pending')
            ->orderByDesc('created_at')
            ->get()
            ->reduce(function ($carry, $transfer) {
                if (!$carry->has($transfer->lead_id)) {
                    $carry->put($transfer->lead_id, $transfer);
                }

                return $carry;
            }, collect());
    }

    private function reportPageRows($query)
    {
        // Limit complete leads so older follow-ups still contribute to each total.
        $leadIds = (clone $query)->setEagerLoads([])
            ->select('lead_id')->selectRaw('MAX(created_at) AS latest_created_at')
            ->groupBy('lead_id')->orderByDesc('latest_created_at')
            ->limit(max(1, (int) config('crm.max_report_rows', 500)))
            ->pluck('lead_id');

        return $query->whereIn('lead_id', $leadIds)
            ->orderBy('created_at', 'desc')->get();
    }

    public function index(Request $request)
    {

        // Ensure user is authenticated
        if (!auth()->check()) {
            return redirect()->route('login');
        }
        $currentUser = auth()->user();
        $hidePaymentColumns = in_array($currentUser->userType->user_type ?? '', UserType::SALES_ROLES, true);

        $representatives = getRepresentativeIds($currentUser);

        // try {
        // Get query parameters for filtering
        $serviceDate = $request->input('service_date');
        $serviceName = $request->input('service_name');
        $status = $request->input('status');
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $representativeUserId = $request->input('representative_user_id');
        //
        // Base query for payment-related followups
        $query = LeadFollowup::with([
            'enquiry.client.country',
            'enquiry.client.city',
            'enquiry.rideSegments',
            'enquiry.representative'
        ])
            //->whereNotNull('received_amount')
            //->where('received_amount', '>', 0)
            ->whereIn('status', [0, 1, 2, 3, 4, 5, 6, 7, 8, 9]);

        $query = $this->applyRepresentativeScope($query);

        if ($request->filled('from_date')) {
            $fromDate = Carbon::parse($request->from_date)->startOfDay();
            $query->whereHas('enquiry.rideSegments', function ($q) use ($fromDate) {
                $q->where('from_date', '>=', $fromDate);
            });
        }
        if ($request->filled('to_date')) {
            $toDate = Carbon::parse($request->to_date)->endOfDay();
            $query->whereHas('enquiry.rideSegments', function ($q) use ($toDate) {
                $q->where('to_date', '<=', $toDate);
            });
        }

        if ($request->filled('from_create_date')) {
            $fromDate = Carbon::parse($request->from_create_date)->startOfDay();
            $query->whereHas('enquiry', function ($q) use ($fromDate) {
                $q->where('created_at', '>=', $fromDate);
            });
        }
        if ($request->filled('to_create_date')) {
            $toDate = Carbon::parse($request->to_create_date)->endOfDay();
            $query->whereHas('enquiry', function ($q) use ($toDate) {
                $q->where('created_at', '<=', $toDate);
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

        // NOTE: Status filter is intentionally NOT applied at DB level.
        // Applying it at DB level would match leads that had this status at ANY point,
        // not just leads whose LATEST followup has this status.
        // The status filter is applied after grouping below (matching KPI report logic).

        if ($request->filled('name')) {
            $query->whereHas('enquiry.client', function ($q) use ($request) {
                $q->where('name', 'like', '%' . $request->name . '%');
            });
        }

        if ($request->filled('email')) {
            $query->whereHas('enquiry.client', function ($q) use ($request) {
                $q->where('email', 'like', '%' . $request->email . '%');
            });
        }

        if ($request->filled('phone')) {
            $query->whereHas('enquiry.client', function ($q) use ($request) {
                $q->where('contact_number', 'like', '%' . $request->phone . '%');
            });
        }
        if (isset($representativeUserId) && !empty($representativeUserId)) {
            $this->abortIfRepresentativeOutsideScope($representativeUserId);
            // representative_user_id lives on the leads (enquiry) table, not on the users table.
            $query->whereHas('enquiry', function ($q) use ($representativeUserId) {
                $q->where('representative_user_id', $representativeUserId);
            });
        }
        if ($request->filled('product_id')) {
            // product_ids lives on the leads (enquiry) table, same as KPI/dashboard logic.
            $query->whereHas('enquiry', function ($q) use ($request) {
                $q->where('product_ids', 'like', '%' . $request->product_id . '%');
            });
        }

        $allPayments = $this->reportPageRows($query);
            $statusArray = LeadFollowup::statusLabels();
        // Booking amount = latest pricing snapshot (same source as Ride Status, Sales Report and the
        // Payment Review export): a follow-up without pricing, e.g. a cancellation note, keeps the
        // earlier booking price; an explicit zero-price revision still counts as zero.
        $pricingSnapshots = LeadFollowup::latestPricingSnapshotsForLeads($allPayments->pluck('lead_id'));
        // Group by lead_id and process
        $payments = $allPayments
            ->groupBy('lead_id')
            ->map(function ($group) use ($pricingSnapshots) {
                // Get the latest followup entry
                $latest = $group->sortByDesc('created_at')->first();
                $client = $latest->enquiry->client ?? null;
                $ride = $latest->enquiry->rideSegments->first() ?? null;
                $totalAmount = (float) (($pricingSnapshots->get($latest->lead_id) ?? $latest)->total_amount ?? 0);

                $approvedPayments = PaymentAuditTrail::whereIn('lead_followup_id', $group->pluck('id'))
                    ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                    ->get();

                $totalReceived = $approvedPayments->sum('paid_amount');

                // Determine payment status based on approved amount
                $paymentStatus = 'Unpaid';
                if ($totalReceived >= $totalAmount && $totalAmount > 0) {
                    $paymentStatus = 'Full Paid';
                } elseif ($totalReceived > 0) {
                    $paymentStatus = 'Partial Paid';
                }

                // Get latest audit trail
                $latestAudit = PaymentAuditTrail::where('lead_followup_id', $latest->id)
                    ->orderBy('created_at', 'desc')
                    ->first();
                $auditStatus = $latestAudit ? $latestAudit->payment_status : null;
                if ($totalAmount > 0 && $totalReceived >= $totalAmount) {
                    $auditStatus = 1; // approved
                }
                return (object) [
                    'followup_id' => $latest->id,
                    'lead_id' => $latest->lead_id,
                    'representative_user_id' => $latest->enquiry->representative_user_id ?? null,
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
                    'received_amount' => $totalReceived, // Only approved payments
                    'balance' => $totalAmount - $totalReceived,
                    'customer_pending_amount' => max(
                        0,
                        round($totalAmount - $totalReceived, 2)
                    ),
                    'status' => $latest->status ?? 'pending',
                    'created_at' => $latest->created_at,
                    'payment_status' => $paymentStatus,
                    'service_ids' => $latest->service_ids,
                    'audit_status' => $auditStatus,
                    'next_followup_date' => $latest->next_followup_date,
                ];
            })
            ->values(); // Reset keys for view

        // Apply status filter POST-grouping: only keep leads whose LATEST followup
        // has the requested status. This matches the KPI report logic exactly.
        if ($request->has('status') && $request->status != '') {
            $filterStatus = intval($request->status);
            $payments = $payments->filter(function ($payment) use ($filterStatus) {
                return $payment->status === $filterStatus;
            })->values();
        }

        $pendingTransfersByLead = $this->getPendingTransfersByLead($payments);

        // Get services for filter dropdown (same as refund notes)
        $services = Service::select('id', 'service')->get();
        $products = Product::select('id', 'product')->get();

        // Get staff based on logged-in user hierarchy
        $staff = $this->getUsersInHierarchy();
        if (!$staff) {
            $authUser = auth()->user();
            if ($authUser) {
                $staff = $authUser;
            } else {
                $staff = null;
            }
        }

        $salesTransferUsers = User::query()
            ->with('userType')
            ->where('status', 1)
            ->where('id', '!=', $currentUser->id)
            ->whereHas('userType', function ($query) {
                $query->whereIn(
                    'user_type',
                    UserType::SALES_ROLES
                );
            })
            ->orderBy('name')
            ->get();

        return view('admin.report.admin_report', compact('payments', 'services', 'products', 'serviceDate', 'serviceName', 'status', 'fromDate', 'toDate', 'representatives', 'staff', 'statusArray', 'hidePaymentColumns', 'pendingTransfersByLead', 'salesTransferUsers'));
    }

    /**
     * Sales Report - Display comprehensive sales data
     */
    //    public function salesReport(Request $request)
    // {
    //     // Ensure user is authenticated
    //     if (!auth()->check()) {
    //         return redirect()->route('login');
    //     }

    //     $currentUser = auth()->user();
    //     $representatives = getRepresentativeIds($currentUser);

    //     // Status array
    //     $statusArray = [ 
    //         // 1 => 'Active', 
    //         2 => 'Cancelled', 
    //         5 => 'Confirmed', 
    //         7 => 'Rescheduled', 
    //         // 8 => 'Approved', 
    //     ];

    //     // 1. Check if any filter is actually applied
    //     $hasFilters = 
    //           $request->filled('month') ||
    //           $request->filled('year') ||
    //           $request->filled('service_name') ||
    //           ($request->has('status') && $request->status != '') ||
    //           $request->filled('name') ||
    //           $request->filled('email') ||
    //           $request->filled('phone') ||
    //           $request->filled('representative_user_id') ||
    //           $request->filled('manager_user_id') ||
    //           $request->filled('product_id');

    //     $salesData = collect();

    //     if ($hasFilters) {
    //         // Base query for sales data
    //         $query = LeadFollowup::with([
    //             'enquiry.client.country',
    //             'enquiry.client.city',
    //             'enquiry.rideSegments',
    //             'enquiry.representative.userType',
    //             'followedBy.userType'
    //         ])->whereIn('status', [ 2,5,7]);

    //         // Apply filters
    //         if ($request->filled('month')) {
    //             $query->whereMonth('created_at', $request->month);
    //         }
    //         if ($request->filled('year')) {
    //             $query->whereYear('created_at', $request->year);
    //         }

    //         // Sales Manager Filter
    //         if ($request->filled('manager_user_id')) {
    //             $managerUserId = $request->manager_user_id;
    //             // Get all sales executives assigned to this manager
    //             $assignedExecutives = \App\Models\SalesExecutiveAssignment::getSalesExecutivesForManager($managerUserId);
    //             $assignedExecutiveIds = $assignedExecutives->pluck('id')->toArray();
    //             // Include the manager themselves in the filter
    //             $assignedExecutiveIds[] = $managerUserId;

    //             $query->whereHas('enquiry', function ($q) use ($assignedExecutiveIds) {
    //                 $q->whereIn('representative_user_id', $assignedExecutiveIds);
    //             });
    //         }

    //         // Sales Person Filter (if both manager and sales person selected, show only that sales person)
    //         if ($request->filled('representative_user_id')) {
    //             $representativeUserId = $request->representative_user_id;
    //             $query->whereHas('enquiry', function ($q) use ($representativeUserId) {
    //                 $q->where('representative_user_id', $representativeUserId);
    //             });
    //         }

    //         if ($request->filled('service_name')) {
    //             $serviceName = $request->service_name;
    //             $query->where(function ($q) use ($serviceName) {
    //                 $q->where('service_ids', 'like', '%' . $serviceName . '%')
    //                     ->orWhere('service_ids', 'like', '%"' . $serviceName . '"%');
    //             });
    //         }

    //         if ($request->has('status') && $request->status != '') {
    //             $query->where('status', intval($request->status));
    //         }

    //         if ($request->filled('name')) {
    //             $query->whereHas('enquiry.client', function ($q) use ($request) {
    //                 $q->where('name', 'like', '%' . $request->name . '%');
    //             });
    //         }

    //         if ($request->filled('email')) {
    //             $query->whereHas('enquiry.client', function ($q) use ($request) {
    //                 $q->where('email', 'like', '%' . $request->email . '%');
    //             });
    //         }

    //         if ($request->filled('phone')) {
    //             $query->whereHas('enquiry.client', function ($q) use ($request) {
    //                 $q->where('contact_number', 'like', '%' . $request->phone . '%');
    //             });  
    //         }

    //         if ($request->filled('product_id')) {
    //             $query->whereHas('enquiry', function ($q) use ($request) {
    //                 $q->where('product_ids', 'like', '%' . $request->product_id . '%');
    //             });  
    //         }

    //         $allSalesData = $query->orderBy('created_at', 'desc')->get();

    //         // Get all services and products for reference
    //         $allServices = Service::all()->keyBy('id');
    //         $allExtraServices = ExtraService::all()->keyBy('id');
    //         $allProducts = Product::all()->keyBy('id');

    //         // Process sales data (rest of the code remains the same)
    //         $salesData = $allSalesData->groupBy('lead_id')->map(function ($group) use ($allServices, $allExtraServices, $allProducts, $statusArray) {
    //             // ... existing mapping logic ...
    //             $latest = $group->sortByDesc('created_at')->first();
    //             $client = $latest->enquiry->client ?? null;
    //             $ride = $latest->enquiry->rideSegments->first() ?? null;
    //             $totalAmount = (float) $latest->total_amount;

    //             $approvedPayments = PaymentAuditTrail::whereIn('lead_followup_id', $group->pluck('id'))
    //                 ->where('payment_status', 1)
    //                 ->get();

    //             $totalReceived = $approvedPayments->sum('paid_amount');
    //             $pendingAmount = $totalAmount - $totalReceived;

    //             $lastPayment = $approvedPayments->sortByDesc('created_at')->first();
    //             $paidDate = $lastPayment ? $lastPayment->created_at->format('Y-m-d') : null;

    //             $salesPerson = $latest->enquiry->representative ?? null;
    //             $salesPersonName = $salesPerson ? $salesPerson->name : 'N/A';

    //             $managerName = 'N/A';
    //             if ($salesPerson && $salesPerson->userType && $salesPerson->userType->parent_id) {
    //                 $managerUserType = $salesPerson->userType->parent;
    //                 if ($managerUserType) {
    //                     $manager = User::where('user_type_id', $managerUserType->id)->first();
    //                     $managerName = $manager ? $manager->name : 'N/A';
    //                 }
    //             }

    //             $productNames = [];
    //             if (!empty($latest->enquiry->product_ids)) {
    //                 $productIds = is_array($latest->enquiry->product_ids) 
    //                     ? $latest->enquiry->product_ids 
    //                     : json_decode($latest->enquiry->product_ids, true);
    //                 if (is_array($productIds)) {
    //                     foreach ($productIds as $pid) {
    //                         if (isset($allProducts[$pid])) {
    //                             $productNames[] = $allProducts[$pid]->product;
    //                         }
    //                     }
    //                 }
    //             }

    //             $serviceNames = [];
    //             if (!empty($latest->service_ids)) {
    //                 $serviceIds = is_array($latest->service_ids) 
    //                     ? $latest->service_ids 
    //                     : json_decode($latest->service_ids, true);
    //                 if (is_array($serviceIds)) {
    //                     foreach ($serviceIds as $sid) {
    //                         if (isset($allServices[$sid])) {
    //                             $serviceNames[] = $allServices[$sid]->service;
    //                         }
    //                     }
    //                 }
    //             }

    //             $extraServiceNames = [];
    //             if (!empty($latest->extra_service_ids)) {
    //                 $extraServiceIds = is_array($latest->extra_service_ids) 
    //                     ? $latest->extra_service_ids 
    //                     : json_decode($latest->extra_service_ids, true);
    //                 if (is_array($extraServiceIds)) {
    //                     foreach ($extraServiceIds as $esid) {
    //                         if (isset($allExtraServices[$esid])) {
    //                             $extraServiceNames[] = $allExtraServices[$esid]->extra_service;
    //                         }
    //                     }
    //                 }
    //             }

    //             return (object) [
    //                 'followup_id' => $latest->id,
    //                 'lead_id' => $latest->lead_id,
    //                 'client_name' => $client->name ?? 'N/A',
    //                 'email' => $client->email ?? 'N/A',
    //                 'contact' => $client->contact_number ?? 'N/A',
    //                 'received_amount' => $totalReceived,
    //                 'pending_amount' => $pendingAmount,
    //                 'total_amount' => $totalAmount,
    //                 'sales_person_name' => $salesPersonName,
    //                 'product_name' => implode(', ', $productNames) ?: 'N/A',
    //                 'service' => implode(', ', $serviceNames) ?: 'N/A',
    //                 'extra_service' => implode(', ', $extraServiceNames) ?: 'N/A',
    //                 'paid_date' => $paidDate,
    //                 'ride_status' => $statusArray[$latest->status] ?? 'Unknown',
    //                 'booking_date' => $latest->created_at ? $latest->created_at->format('Y-m-d') : 'N/A',
    //                 'service_date' => $ride && $ride->from_date ? $ride->from_date : 'N/A',
    //                 'manager_name' => $managerName,
    //                 'status' => $latest->status,
    //                 'created_at' => $latest->created_at,
    //             ];
    //         })->values();
    //     }

    //     // Get services and products for filter dropdown
    //     $services = Service::select('id', 'service')->get();
    //     $products = Product::select('id', 'product')->get();

    //     // Get staff based on logged-in user hierarchy
    //     $staff = $this->getUsersInHierarchy();
    //     if (!$staff) {
    //         $authUser = auth()->user();
    //         $staff = $authUser ? collect([$authUser]) : collect();
    //     }

    //     // Build manager list: users whose user_type is a parent of other user types
    //     $parentTypeIds = \App\Models\UserType::whereNotNull('parent_id')->pluck('parent_id')->unique();
    //     $managers = User::whereIn('user_type_id', $parentTypeIds)->where('status', 1)->orderBy('name')->get();

    //     return view('admin.report.sales_report', compact(
    //         'salesData', 
    //         'services', 
    //         'products',
    //         'staff',
    //         'managers',
    //         'statusArray',
    //         'representatives',
    //         'hasFilters'
    //     ));
    // }

    public function salesReport(Request $request)
    {
        // Ensure user is authenticated
        if (!auth()->check()) {
            return redirect()->route('login');
        }

        // A direct report visit should be useful immediately. Preserve every
        // explicitly supplied filter; only apply the current month when none
        // of the report filters was requested.
        if (!$request->filled('month') && !$request->filled('year') && !$request->filled('service_name')
            && !$request->filled('status') && !$request->filled('name') && !$request->filled('email')
            && !$request->filled('phone') && !$request->filled('representative_user_id')
            && !$request->filled('manager_user_id') && !$request->filled('product_id')) {
            $request->merge([
                'month' => now()->month,
                'year' => now()->year,
            ]);
        }

        $currentUser = auth()->user();
        $representatives = getRepresentativeIds($currentUser);

        // Status array - show payment/reportable ride states in sales report
        $statusArray = [
            2 => 'Cancelled',
            3 => 'Full Payment Received',
            4 => 'Partial Payment Received',
            5 => LeadFollowup::statusLabels()[LeadFollowup::STATUS_RIDE_COMPLETED],
            7 => 'Rescheduled',
            8 => 'Approved'
        ];

        // Check if any filter is actually applied
        $hasFilters =
            $request->filled('month') ||
            $request->filled('year') ||
            $request->filled('service_name') ||
            ($request->has('status') && $request->status != '') ||
            $request->filled('name') ||
            $request->filled('email') ||
            $request->filled('phone') ||
            $request->filled('representative_user_id') ||
            $request->filled('manager_user_id') ||
            $request->filled('product_id');

        $salesData = collect();
        $reportLimited = false;

        if ($hasFilters) {
            // Base query for sales data - include submitted and approved payment states
            $query = LeadFollowup::with([
                'enquiry.client.country',
                'enquiry.client.city',
                'enquiry.rideSegments',
                'enquiry.representative.userType',
                'followedBy.userType'
            ])->whereIn('status', LeadFollowup::SALES_REPORT_ROW_STATUSES);

            $query = $this->applyRepresentativeScope($query);

            // Apply month/year filter based on PAID DATE (from PaymentAuditTrail)
            // Only show leads that received approved payment in the selected month/year
            // if ($request->filled('month') || $request->filled('year')) {
            //     $paidDateQuery = \App\Models\PaymentAuditTrail::where('payment_status', 1);
            //     if ($request->filled('month')) {
            //         $paidDateQuery->whereMonth('paid_date', $request->month);
            //     }
            //     if ($request->filled('year')) {
            //         $paidDateQuery->whereYear('paid_date', $request->year);
            //     }
            //     $paidFollowupIds = $paidDateQuery->pluck('lead_followup_id')->unique();
            //     $paidLeadIds = \App\Models\LeadFollowup::whereIn('id', $paidFollowupIds)->pluck('lead_id')->unique();
            //     $query->whereIn('lead_id', $paidLeadIds);
            // }

                    if (
                $request->filled('month')
                ||
                $request->filled('year')
            ) {
                $filterYear =
                    $request->filled('year')
                        ? (int) $request->year
                        : (int) now()->year;

                $filterMonth =
                    $request->filled('month')
                        ? (int) $request->month
                        : null;

                if ($filterMonth) {

                    $periodStart =
                        Carbon::create(
                            $filterYear,
                            $filterMonth,
                            1
                        )
                        ->startOfMonth();

                    $periodEnd =
                        $periodStart
                            ->copy()
                            ->endOfMonth();

                } else {

                    $periodStart =
                        Carbon::create(
                            $filterYear,
                            1,
                            1
                        )
                        ->startOfYear();

                    $periodEnd =
                        $periodStart
                            ->copy()
                            ->endOfYear();
                }

                $paidLeadIds =
                    app(
                        SalesBookingCohortService::class
                    )
                    ->leadIdsForPeriod(
                        $periodStart,
                        $periodEnd,
                        $this->allowedRepresentativeIds()
                    );

                $query->whereIn(
                    'lead_id',
                    $paidLeadIds
                );
            }

            // Sales Manager Filter
            if ($request->filled('manager_user_id')) {
                $managerUserId = $request->manager_user_id;
                $this->abortIfRepresentativeOutsideScope($managerUserId);
                $assignedExecutives = \App\Models\SalesExecutiveAssignment::getSalesExecutivesForManager($managerUserId);
                $assignedExecutiveIds = $assignedExecutives->pluck('id')->toArray();
                $assignedExecutiveIds[] = $managerUserId;

                $query->whereHas('enquiry', function ($q) use ($assignedExecutiveIds) {
                    $q->whereIn('representative_user_id', $assignedExecutiveIds);
                });
            }

            // Sales Person Filter
            if ($request->filled('representative_user_id')) {
                $representativeUserId = $request->representative_user_id;
                $this->abortIfRepresentativeOutsideScope($representativeUserId);
                $query->whereHas('enquiry', function ($q) use ($representativeUserId) {
                    $q->where('representative_user_id', $representativeUserId);
                });
            }

            if ($request->filled('service_name')) {
                $serviceName = $request->service_name;
                $query->where(function ($q) use ($serviceName) {
                    $q->where('service_ids', 'like', '%' . $serviceName . '%')
                        ->orWhere('service_ids', 'like', '%"' . $serviceName . '"%');
                });
            }

            if ($request->has('status') && $request->status != '') {
                $query->whereSalesReportStatus((int) $request->status);
            }

            if ($request->filled('name')) {
                $query->whereHas('enquiry.client', function ($q) use ($request) {
                    $q->where('name', 'like', '%' . $request->name . '%');
                });
            }

            if ($request->filled('email')) {
                $query->whereHas('enquiry.client', function ($q) use ($request) {
                    $q->where('email', 'like', '%' . $request->email . '%');
                });
            }

            if ($request->filled('phone')) {
                $query->whereHas('enquiry.client', function ($q) use ($request) {
                    $q->where('contact_number', 'like', '%' . $request->phone . '%');
                });
            }

            if ($request->filled('product_id')) {
                $query->whereHas('enquiry', function ($q) use ($request) {
                    $q->where('product_ids', 'like', '%' . $request->product_id . '%');
                });
            }

            $maxReportRows = max(1, (int) config('crm.max_report_rows', 500));
            $allSalesData = $this->reportPageRows($query);
            $reportLimited = $allSalesData->pluck('lead_id')->unique()->count() >= $maxReportRows;

            // Get all services and products for reference
            $allServices = Service::all()->keyBy('id');
            $allExtraServices = ExtraService::all()->keyBy('id');
            $allProducts = Product::all()->keyBy('id');
            $leadIds = $allSalesData->pluck('lead_id')->filter()->unique()->values();
            $cancellationCharges = SalesAmountCalculator::cancellationChargesForLeads($leadIds);
            $followupIdsByLead = \App\Models\LeadFollowup::whereIn('lead_id', $leadIds)
                ->get(['id', 'lead_id'])
                ->groupBy('lead_id')
                ->map(fn($items) => $items->pluck('id'));
            $allFollowupIds = $followupIdsByLead->flatten()->unique()->values();
            $paymentsByFollowup = PaymentAuditTrail::whereIn('lead_followup_id', $allFollowupIds)
                ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                ->get()
                ->groupBy('lead_followup_id');
            // Only approved or effectively paid refunds reduce Sales Amount (shared rule); the
            // Sales-Adjusted Refund Amount column shows exactly these refunds (approved 2026-12-25).
            $deductibleRefundsByFollowup = \App\Models\LeadRefund::whereIn('lead_followup_id', $allFollowupIds)
                ->deductibleFromSalesAmount()
                ->get(['lead_followup_id', 'refund_amount'])
                ->groupBy('lead_followup_id')
                ->map(fn ($items) => (float) $items->sum('refund_amount'));
            $managerAssignments = \App\Models\SalesExecutiveAssignment::with('manager')
                ->whereIn('sales_executive_id', $allSalesData->pluck('enquiry.representative_user_id')->filter()->unique())
                ->where('status', 1)
                ->get()
                ->keyBy('sales_executive_id');

            // Capture filter month/year for use inside closure
            $filterMonth = $request->filled('month') ? $request->month : null;
            $filterYear = $request->filled('year') ? $request->year : null;


            $pricingSnapshots = \App\Models\LeadFollowup
          ::latestPricingSnapshotsForLeads($leadIds);

            // Process sales data
            $salesData = $allSalesData->groupBy('lead_id')->map(function ($group) use ($allServices, $allExtraServices, $allProducts, $statusArray, $filterMonth, $filterYear, $followupIdsByLead, $paymentsByFollowup, $deductibleRefundsByFollowup, $managerAssignments, $pricingSnapshots, $cancellationCharges) {
                $latest = $group->sortByDesc('created_at')->first();
                $bookingDate = $latest->created_at;
                if ($latest->isHistoricalRideRestoration()) {
                    $bookingDate = $group->first(fn ($followup) => !$followup->isHistoricalRideRestoration())?->created_at
                        ?? $latest->enquiry?->created_at;
                }

                $pricingFollowup = $pricingSnapshots->get($latest->lead_id)
                    ?? $latest;

                $client = $latest->enquiry->client ?? null;
                $ride = $latest->enquiry->rideSegments->first() ?? null;

                $totalAmount = \App\Services\SalesAmountCalculator
                    ::grossTotalForFollowup($pricingFollowup);

                // Get ALL followup IDs for this lead (not just current group)
                // This is important because payment might be in an earlier followup (status 3)
                // but current status is 5 (Confirmed) or 7 (Rescheduled)
                $allFollowupIdsForLead = $followupIdsByLead->get($latest->lead_id, collect());

                // Get approved payments from ALL followups of this lead
                $approvedPayments = $allFollowupIdsForLead
                    ->flatMap(fn($followupId) => $paymentsByFollowup->get($followupId, collect()));

                $totalReceived = $approvedPayments->sum('paid_amount');
                $pendingAmount = $totalAmount - $totalReceived;
                $deductibleRefund = $allFollowupIdsForLead
                    ->sum(fn ($followupId) => (float) $deductibleRefundsByFollowup->get($followupId, 0));

                // A saved assessment replaces the booking basis before the fee deduction.
                $charge = $cancellationCharges->get($latest->lead_id);
                $salesAmount = SalesAmountCalculator::salesAmountForFollowup(
                    $pricingFollowup,
                    (float) $deductibleRefund,
                    $charge === null ? null : (float) $charge
                );

                // Get approved payments scoped to the filtered month/year
                // so paid_date shown matches the selected filter period
                // $filteredPayments = $approvedPayments;
                // if ($filterMonth || $filterYear) {
                //     $filteredPayments = $approvedPayments->filter(function ($p) use ($filterMonth, $filterYear) {
                //         if (empty($p->paid_date)) return false;
                //         try {
                //             $pd = \Carbon\Carbon::parse($p->paid_date);
                //             if ($filterMonth && $pd->month != $filterMonth) return false;
                //             if ($filterYear && $pd->year != $filterYear) return false;
                //             return true;
                //         } catch (\Exception $e) {
                //             return false;
                //         }
                //     });
                // }

                // $lastPayment = $filteredPayments->sortByDesc('paid_date')->first();
                // $paidDate = 'N/A';

                // if ($lastPayment) {
                //     if (!empty($lastPayment->paid_date)) {
                //         try {
                //             $paidDate = \Carbon\Carbon::parse($lastPayment->paid_date)->format('d-m-Y');
                //         } catch (\Exception $e) {
                //             $paidDate = $lastPayment->created_at ? $lastPayment->created_at->format('d-m-Y') : 'N/A';
                //         }
                //     } else {
                //         $paidDate = $lastPayment->created_at ? $lastPayment->created_at->format('d-m-Y') : 'N/A';
                //     }
                // }

                // Shared rule (App\Support\SurvivingReceiptDate). 'N/A' = no surviving
                // receipt (row dropped below); 'Unknown' = survivor without any timestamp (kept).
                $paidDate = \App\Support\SurvivingReceiptDate::display($approvedPayments) ?? 'N/A';

                $salesPerson = $latest->enquiry->representative ?? null;
                $salesPersonName = $salesPerson ? $salesPerson->name : 'N/A';

                // Get manager name from SalesExecutiveAssignment table
                $managerName = 'N/A';
                if ($salesPerson) {
                    $assignment = $managerAssignments->get($salesPerson->id);
                    if ($assignment && $assignment->manager) {
                        $managerName = $assignment->manager->name;
                    }

                }
                // ... rest of the code for products, services, etc. remains the same ...

                $productNames = [];
                if (!empty($latest->enquiry->product_ids)) {
                    $productIds = is_array($latest->enquiry->product_ids)
                        ? $latest->enquiry->product_ids
                        : json_decode($latest->enquiry->product_ids, true);
                    if (is_array($productIds)) {
                        foreach ($productIds as $pid) {
                            if (isset($allProducts[$pid])) {
                                $productNames[] = $allProducts[$pid]->product;
                            }
                        }
                    }
                }

                $serviceNames = [];
                if (!empty($latest->service_ids)) {
                    $serviceIds = is_array($latest->service_ids)
                        ? $latest->service_ids
                        : json_decode($latest->service_ids, true);
                    if (is_array($serviceIds)) {
                        foreach ($serviceIds as $sid) {
                            if (isset($allServices[$sid])) {
                                $serviceNames[] = $allServices[$sid]->service;
                            }
                        }
                    }
                }

                $extraServiceNames = [];
                if (!empty($latest->extra_service_ids)) {
                    $extraServiceIds = is_array($latest->extra_service_ids)
                        ? $latest->extra_service_ids
                        : json_decode($latest->extra_service_ids, true);
                    if (is_array($extraServiceIds)) {
                        foreach ($extraServiceIds as $esid) {
                            if (isset($allExtraServices[$esid])) {
                                $extraServiceNames[] = $allExtraServices[$esid]->extra_service;
                            }
                        }
                    }
                }

                return (object) [
                    'followup_id' => $latest->id,
                    'lead_id' => $latest->lead_id,
                    'representative_user_id' =>
                    $latest->enquiry->representative_user_id ?? null,
                    'client_name' => $client->name ?? 'N/A',
                    'email' => $client->email ?? 'N/A',
                    'contact' => $client->contact_number ?? 'N/A',
                    'received_amount' => $totalReceived,
                    'pending_amount' => $pendingAmount,
                    'total_amount' => $totalAmount,
                    'refund_amount' => (float) $deductibleRefund,
                    'sales_amount' => $salesAmount,
                    'sales_person_name' => $salesPersonName,
                    'product_name' => implode(', ', $productNames) ?: 'N/A',
                    'service' => implode(', ', $serviceNames) ?: 'N/A',
                    'extra_service' => implode(', ', $extraServiceNames) ?: 'N/A',
                    'paid_date' => $paidDate, // NOW WILL SHOW CORRECTLY!
                    'ride_status' => $statusArray[$latest->status] ?? 'Unknown',
                    'booking_date' => $bookingDate?->format('d-m-Y') ?? 'N/A',
                    'service_date' => $ride && $ride->from_date ? (is_string($ride->from_date) ? $ride->from_date : $ride->from_date->format('d-m-Y')) : 'N/A',
                    'manager_name' => $managerName,
                    'status' => $latest->status,
                    'created_at' => $latest->created_at,
                ];
            })->filter(function ($row) {
                return isset($row->paid_date) && $row->paid_date !== 'N/A';
            })->values();
        }

        $pendingTransfersByLead = $this->getPendingTransfersByLead($salesData);

        // Get services and products for filter dropdown
        $services = Service::select('id', 'service')->get();
        $products = Product::select('id', 'product')->get();

        // Get staff based on logged-in user hierarchy
        $staff = $this->getUsersInHierarchy();
        if (!$staff) {
            $authUser = auth()->user();
            $staff = $authUser ? collect([$authUser]) : collect();
        }

        // Only genuine Sales Manager roles belong in the manager filter.
      $managerQuery =
    User::query()
        ->with('userType')
        ->where('status', 1)
        ->whereHas(
            'userType',
            function ($query) {
                $query->whereIn(
                    'user_type',
                    [
                        UserType::SENIOR_SALES_MANAGER,
                        UserType::SALES_MANAGER,
                    ]
                );
            }
        );

            $allowedRepresentativeIds =
                $this->allowedRepresentativeIds();

            if (
                $allowedRepresentativeIds !== null
            ) {
                if (
                    empty(
                        $allowedRepresentativeIds
                    )
                ) {
                    $managerQuery
                        ->whereRaw(
                            '1 = 0'
                        );
                } else {
                    $managerQuery->whereIn(
                        'id',
                        $allowedRepresentativeIds
                    );
                }
            }

            $managers =
                $managerQuery
                    ->orderBy('name')
                    ->get();

        return view('admin.report.sales_report', compact(
            'salesData',
            'services',
            'products',
            'staff',
            'managers',
            'statusArray',
            'representatives',
            'hasFilters',
            'reportLimited',
            'pendingTransfersByLead'
        ));
    }

    /**
     * Vendor Report - show vendor payment rows in a flat report
     */
    public function vendorReport(Request $request)
    {
        $this->abortIfSalesRoleForSensitiveReport();

        if (!auth()->check()) {
            return redirect()->route('login');
        }

        try {
            $query = \App\Models\LeadVendorPayment::with([
                'lead.client',
                'lead.representative',
                'lead.rideSegments',
                'vendor',
                'voucher.invoice',
                'paymentDetails.service',
                'paymentDetails.extraService',
                'vendorPayments',
                'vendorRefunds',
                'lead.leadFollowups.paymentAuditTrail'
            ]);

            // Filters
            $query->withinReportDateRanges($request->only(['from_payment_date', 'to_payment_date', 'service_date_from', 'service_date_to']));

            if ($request->filled('search')) {
                $search = trim((string) $request->search);
                $query->where(function ($recordQuery) use ($search) {
                    $recordQuery->whereHas('lead.client', function ($clientQuery) use ($search) {
                        $clientQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('contact_number', 'like', "%{$search}%");
                    })->orWhereHas('vendor', function ($vendorQuery) use ($search) {
                        $vendorQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('contact_number', 'like', "%{$search}%");
                    });
                });
            }

            if ($request->filled('client_id')) {
                $query->whereHas('lead.client', function ($q) use ($request) {
                    $q->where('id', $request->client_id);
                });
            }
            if ($request->filled('vendor_id')) {
                $query->where('vendor_id', $request->vendor_id);
            }
            if ($request->filled('service_id')) {
                $serviceId = $request->service_id;
                $query->whereHas('paymentDetails', function ($q) use ($serviceId) {
                    $q->where('service_id', $serviceId);
                });
            }

            if ($request->filled('status')) {
                $status = strtolower(trim($request->status));
                if (in_array($status, ['paid', 'full paid', 'full_paid', 'full'])) {
                    $query->where('payment_status', 'paid');
                } elseif (in_array($status, ['partial', 'partial_paid'])) {
                    $query->where('payment_status', 'partial');
                } elseif (in_array($status, ['unpaid'])) {
                    $query->where(function ($q) {
                        $q->whereNull('payment_status')->orWhere('payment_status', 'unpaid');
                    });
                } else {
                    $query->where('payment_status', $request->status);
                }
            }

            $vendorPayments = $query->orderByDesc('created_at')
                ->limit(max(1, (int) config('crm.max_report_rows', 500)))->get();

            $rows = $vendorPayments->map(function ($vp) {
                $lead = $vp->lead;
                $client = $lead->client ?? null;
                $clientName = $client->name ?? 'N/A';
                $clientContact = $client->contact_number ?? 'N/A';
                $productNames = $lead->product_names ?? [];
                $productDisplay = is_array($productNames) ? implode(', ', $productNames) : (is_string($productNames) ? $productNames : 'N/A');
                $vendorName = $vp->vendor->name ?? 'N/A';
                $originalVendorAmount = round((float) (
                    $vp->total_vendor_service_amount
                    ?? $vp->total_service_amount
                    ?? 0
                ), 2);
                $vendorServiceCost = round((float) $vp->adjusted_vendor_payable, 2);
                $grossPaidAmount = round((float) $vp->total_paid, 2);
                $refundedAmount = round((float) $vp->total_refunded, 2);
                $paidAmount = round((float) $vp->net_paid_to_vendor, 2);
                $balance = round((float) $vp->vendor_payment_balance, 2);
                $refundDueAmount = round((float) $vp->vendor_refund_due, 2);
                $paymentStatus = $vp->derived_payment_status === 'paid'
                    ? 'Full Paid'
                    : ($vp->derived_payment_status === 'partial' ? 'Partial Paid' : 'Unpaid');
                $paidDate = $vp->vendorPayments->pluck('paid_date')->filter()->sort()->last() ?? 'Not Paid';

                // service date from first ride
                $firstRide = $lead->rideSegments->first();
                $serviceDate = 'N/A';
                $serviceDateValue = null;
                if ($firstRide && $firstRide->from_date) {
                    try {
                        $serviceDateObject = Carbon::parse($firstRide->from_date);
                        $serviceDate = $serviceDateObject->format('d M Y');
                        $serviceDateValue = $serviceDateObject->toDateString();
                    } catch (\Exception $e) {
                        $serviceDate = $firstRide->from_date;
                    }

                }
                // booking date - first payments in audit trail
                $bookingDate = 'N/A';
                $firstPaymentDate = null;
                foreach ($lead->leadFollowups as $followup) {
                    $firstPayment = $followup->paymentAuditTrail->sortBy('paid_date')->first();
                    if ($firstPayment && $firstPayment->paid_date) {
                        if (!$firstPaymentDate || Carbon::parse($firstPayment->paid_date)->lt(Carbon::parse($firstPaymentDate))) {
                            $firstPaymentDate = $firstPayment->paid_date;
                        }
                    }
                }
                if ($firstPaymentDate) {
                    try {
                        $bookingDate = Carbon::parse($firstPaymentDate)->format('d M Y');
                    } catch (\Exception $e) {
                        $bookingDate = $firstPaymentDate;
                    }

                }
                // ride status -- compute similar to export
                $rideStatus = 'Pending';
                $followupStatusRecord = $lead->leadFollowups()->orderByDesc('created_at')->first();
                if ($followupStatusRecord && in_array($followupStatusRecord->status, [1, 2, 5, 7])) {
                    switch ($followupStatusRecord->status) {
                        case 1:
                            $rideStatus = 'Active';
                            break;
                        case 2:
                            $rideStatus = 'Cancelled';
                            break;
                        case 7:
                            $rideStatus = 'Rescheduled';
                            break;
                        case 5:
                            $rideStatus = LeadFollowup::statusLabels()[LeadFollowup::STATUS_RIDE_COMPLETED];
                            break;
                    }
                } else {
                    if ($firstRide) {
                        if (!empty($firstRide->is_tba)) $rideStatus = 'TBA';
                        elseif ($firstRide->from_date && $firstRide->to_date) {
                            $now = Carbon::now();
                            $fromDate = Carbon::parse($firstRide->from_date);
                            $toDate = Carbon::parse($firstRide->to_date);
                            if ($now->lt($fromDate)) $rideStatus = 'Upcoming';
                            elseif ($now->between($fromDate, $toDate)) $rideStatus = 'In Progress';
                            else $rideStatus = 'Completed';
                        } else $rideStatus = 'Pending';
                    }

                }
                // booking slip number
                $bookingSlipNumber = 'N/A';
                if ($vp->voucher && $vp->voucher->invoice) {
                    $bookingSlipNumber = $vp->voucher->invoice->invoice_id ?? 'N/A';
                }

                // manager name
                $managerName = 'N/A';
                try {
                    $rep = $lead->representative ?? null;
                    if ($rep) {
                        $assignment = \App\Models\SalesExecutiveAssignment::where('sales_executive_id', $rep->id)
                            ->where('status', 1)
                            ->with('manager')
                            ->first();
                        if ($assignment && $assignment->manager) {
                            $managerName = $assignment->manager->name;
                        }
                    }
                } catch (\Exception $e) {
                    // ignore
                }

                return (object) [
                    'vendor_name' => $vendorName,
                    'booking_slip_number' => $bookingSlipNumber,
                    'product' => $productDisplay,
                    'client_name' => $clientName,
                    'client_contact' => $clientContact,
                    'original_vendor_amount' => $originalVendorAmount,
                    'vendor_service_cost' => $vendorServiceCost,
                    'balance_amount' => $balance,
                    'gross_paid_amount' => $grossPaidAmount,
                    'refunded_amount' => $refundedAmount,
                    'paid_amount' => $paidAmount,
                    'refund_due_amount' => $refundDueAmount,
                    'status' => $paymentStatus,
                    'paid_date' => $paidDate,
                    'ride_status' => $rideStatus,
                    'service_date' => $serviceDate,
                    'service_date_value' => $serviceDateValue,
                    'booking_date' => $bookingDate,
                    'manager_name' => $managerName,
                ];
            });

            $monthStart = now()->startOfMonth();
            $monthEnd = now()->endOfMonth();
            $monthlyRows = $rows->filter(function ($row) use ($monthStart, $monthEnd) {
                if (empty($row->service_date_value)) {
                    return false;
                }

                return Carbon::parse($row->service_date_value)->betweenIncluded($monthStart, $monthEnd);
            });
            $monthlySummary = [
                'month_label' => $monthStart->format('F Y'),
                'record_count' => $monthlyRows->count(),
                'final_vendor_payable' => round((float) $monthlyRows->sum('vendor_service_cost'), 2),
                'net_paid_to_vendors' => round((float) $monthlyRows->sum('paid_amount'), 2),
                'vendor_payments_outstanding' => round((float) $monthlyRows->sum('balance_amount'), 2),
                'refunds_to_recover' => round((float) $monthlyRows->sum('refund_due_amount'), 2),
            ];

            // Lists for filters
            $services = Service::where('status', 1)->get();
            $vendors = \App\Models\Vendor::where('status', 1)->orderBy('name')->get();
            $clients = \App\Models\Client::where('status', 1)->orderBy('name')->get();

            return view('admin.report.vendor_report', compact('rows', 'services', 'vendors', 'clients', 'monthlySummary'));
        } catch (\Exception $e) {
            Log::error('Error loading vendor report: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error loading vendor report');
        }
    }

    /**
     * Export Vendor Report to Excel/CSV
     */
    public function exportVendorReport(Request $request)
    {
        $this->abortIfSalesRoleForSensitiveReport();
        $this->abortIfSalesRoleForSensitiveExport();

        try {
            // if ($response = $this->abortLargeUnfilteredExport($request)) {
            //     return $response;
            // }

            $filters = [
                'client_id' => $request->get('client_id'),
                'vendor_id' => $request->get('vendor_id'),
                'service_id' => $request->get('service_id'),
                'status' => $request->get('status'),
                'from_payment_date' => $request->get('from_payment_date'),
                'to_payment_date' => $request->get('to_payment_date'),
                'service_date_from' => $request->get('service_date_from'),
                'service_date_to' => $request->get('service_date_to'),
                'search' => $request->get('search'),
            ];

            $format = $request->get('format', 'xlsx');
            $fileName = 'vendor_report_' . date('Y-m-d_H-i-s') . '.' . ($format === 'csv' ? 'csv' : 'xlsx');

            return Excel::download(new \App\Exports\VendorReportExport($filters), $fileName);
        } catch (\Exception $e) {
            Log::error('Error exporting vendor report: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error exporting vendor report: ' . $e->getMessage());
        }
    }

    /**
     * Export Sales Report to Excel/CSV
     */
            public function exportSalesReport(
            Request $request
        ) {
            $this
                ->abortIfSalesRoleForSensitiveExport();

            $format =
                $request->get(
                    'format',
                    'xlsx'
                );

            $filters = $request->all();

            if (
                $response =
                    $this
                        ->abortLargeUnfilteredExport(
                            $request
                        )
            ) {
                return $response;
            }

            if (
                !empty(
                    $filters[
                        'representative_user_id'
                    ]
                )
            ) {
                $this
                    ->abortIfRepresentativeOutsideScope(
                        $filters[
                            'representative_user_id'
                        ]
                    );
            }

            if (
                !empty(
                    $filters[
                        'manager_user_id'
                    ]
                )
            ) {
                $this
                    ->abortIfRepresentativeOutsideScope(
                        $filters[
                            'manager_user_id'
                        ]
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Carry mandatory server-side scope into export
            |--------------------------------------------------------------------------
            */

            $filters[
                '_allowed_representative_ids'
            ] =
                $this
                    ->allowedRepresentativeIds();

            $fileName =
                'sales_report_'
                .
                date(
                    'Y-m-d_His'
                )
                .
                '.'
                .
                $format;

            return Excel::download(
                new SalesReportExport(
                    $filters
                ),
                $fileName
            );
        }

    /**
     * Profit/Loss Report - Display profit/loss data with customer, vendor, and salesperson details
     */
    public function profitLossReport(Request $request)
    {
        $this->abortIfSalesRoleForSensitiveReport();

        $financialYearLabel = $this->validateProfitLossFilters($request);

        if (!auth()->check()) {
            return redirect()->route('login');
        }

        $currentUser = auth()->user();
        $representatives = $this->profitLossAllowedRepresentativeIds();

        // Status array
        $statusArray = [
            // 0 => 'Initiated',
            // 1 => 'Active',
            2 => 'Cancelled',
            3 => 'Full Payment Received',
            4 => 'Partial Payment Received',
            5 => 'Ride Completed',
            6 => 'Pending',
            7 => 'Rescheduled',
            8 => 'Approved',
            10 => 'Sales Follow-up',
            11 => 'Close Follow-up',
            // 9 => 'Rejected'
        ];

        // Base query
        $query = LeadFollowup::with([
            'enquiry.client.country',
            'enquiry.client.city',
            'enquiry.rideSegments',
            'enquiry.representative.userType',
            'enquiry.leadVendorPayments.vendor',
            'enquiry.leadVendorPayments.vendorPayments',
            'enquiry.leadVendorPayments.vendorRefunds',
            'followedBy.userType'
        ])->whereIn(
        'status',
        LeadFollowup::FINANCIAL_REPORT_STATUSES
      );

        $query = $this->applyProfitLossRepresentativeScope($query);

        if ($request->filled('from_payment_date') || $request->filled('to_payment_date')) {
            $fromDate = $request->filled('from_payment_date')
                ? Carbon::parse($request->input('from_payment_date'))->startOfDay()
                : Carbon::create(1970, 1, 1)->startOfDay();
            $toDate = $request->filled('to_payment_date')
                ? Carbon::parse($request->input('to_payment_date'))->endOfDay()
                : now()->endOfDay();

            $periodLeadIds = app(SalesBookingCohortService::class)->leadIdsForPeriod(
                $fromDate,
                $toDate,
                $representatives
            );

            $query->whereIn('lead_id', $periodLeadIds);
        }

        if ($request->filled('from_date') || $request->filled('to_date')) {
            $fromServiceDate = $request->filled('from_date')
                ? Carbon::parse($request->input('from_date'))->startOfDay()
                : null;
            $toServiceDate = $request->filled('to_date')
                ? Carbon::parse($request->input('to_date'))->endOfDay()
                : null;

            $query->whereHas('enquiry.rideSegments', function ($ride) use ($fromServiceDate, $toServiceDate) {
                if ($fromServiceDate !== null) {
                    $ride->where('from_date', '>=', $fromServiceDate);
                }

                if ($toServiceDate !== null) {
                    $ride->where('to_date', '<=', $toServiceDate);
                }
            });
        }

        if ($request->filled('manager_user_id')) {
            $managerUserId = $request->manager_user_id;
            $this->assertProfitLossRepresentativeAllowed($managerUserId);
            // Get all sales executives assigned to this manager
            $assignedExecutives = \App\Models\SalesExecutiveAssignment::getSalesExecutivesForManager($managerUserId);
            $assignedExecutiveIds = $assignedExecutives->pluck('id')->toArray();
            // Include the manager themselves in the filter
            $assignedExecutiveIds[] = $managerUserId;

            $query->whereHas('enquiry', function ($q) use ($assignedExecutiveIds) {
                $q->whereIn('representative_user_id', $assignedExecutiveIds);
            });
        }

        if ($request->filled('from_create_date')) {
            $fromDate = Carbon::parse($request->from_create_date)->startOfDay();
            $query->whereHas('enquiry', function ($q) use ($fromDate) {
                $q->where('created_at', '>=', $fromDate);
            });
        }

        if ($request->filled('to_create_date')) {
            $toDate = Carbon::parse($request->to_create_date)->endOfDay();
            $query->whereHas('enquiry', function ($q) use ($toDate) {
                $q->where('created_at', '<=', $toDate);
            });
        }

        if ($request->filled('service_name')) {
            $serviceName = $request->service_name;
            $query->where(function ($q) use ($serviceName) {
                $q->where('service_ids', 'like', '%' . $serviceName . '%')
                    ->orWhere('service_ids', 'like', '%"' . $serviceName . '"%');
            });
        }

        if ($request->has('status') && $request->status != '') {
            $query->where('status', intval($request->status));
        }

        if ($request->filled('name')) {
            $query->whereHas('enquiry.client', function ($q) use ($request) {
                $q->where('name', 'like', '%' . $request->name . '%');
            });
        }

        if ($request->filled('email')) {
            $query->whereHas('enquiry.client', function ($q) use ($request) {
                $q->where('email', 'like', '%' . $request->email . '%');
            });
        }

        if ($request->filled('phone')) {
            $query->whereHas('enquiry.client', function ($q) use ($request) {
                $q->where('contact_number', 'like', '%' . $request->phone . '%');
            });
        }

        if ($request->filled('representative_user_id')) {
            $representativeUserId = $request->representative_user_id;
            $this->assertProfitLossRepresentativeAllowed($representativeUserId);
            $query->whereHas('enquiry', function ($q) use ($representativeUserId) {
                $q->where('representative_user_id', $representativeUserId);
            });
        }

        if ($request->filled('product_id')) {
            $query->whereHas('enquiry', function ($q) use ($request) {
                $q->where('product_ids', 'like', '%' . $request->product_id . '%');
            });
        }
        // Build manager list: users whose user_type is a parent of other user types
        $parentTypeIds = \App\Models\UserType::whereNotNull('parent_id')->pluck('parent_id')->unique();
        $managers = User::whereIn('user_type_id', $parentTypeIds)->where('status', 1)->orderBy('name')->get();

        $allData = $this->reportPageRows($query);
        $productNames = Product::pluck('product', 'id');
        $serviceNames = Service::pluck('service', 'id');

        $allLeadIds = $allData->pluck('lead_id')->unique();

        // Get ALL followup IDs for these leads (not just filtered ones)
        // Get ALL followup IDs for these leads with their lead_id
        // Use get() instead of pluck('id','lead_id') to avoid losing duplicate lead_ids
        $allFollowupsForLeads = LeadFollowup::whereIn('lead_id', $allLeadIds)
            ->select('id', 'lead_id')
            ->get();
        $followupToLeadMap = $allFollowupsForLeads->pluck('lead_id', 'id'); // followup_id => lead_id
        $allFollowupIds = $allFollowupsForLeads->pluck('id');
        // Get lead IDs that have at least one approved payment
        $approvedLeadIds = PaymentAuditTrail::whereIn('lead_followup_id', $allFollowupIds)
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->get()
            ->map(function ($pat) use ($followupToLeadMap) {
                return $followupToLeadMap->get($pat->lead_followup_id);
            })
            ->filter()
            ->unique()
            ->values();
        // Process profit/loss data
        $profitLossService = app(ProfitLossSummaryService::class);
        $profitLossData = $profitLossService->withinStableReport(fn (callable $calculate) => $allData->groupBy('lead_id')->map(function ($group) use ($statusArray, $approvedLeadIds, $productNames, $serviceNames, $calculate) {
            $latest = $group->sortBy([['created_at', 'desc'], ['id', 'desc']])->first();

            // ONLY show leads that have at least one approved payment
            if (!$approvedLeadIds->contains($latest->lead_id)) {
                return null;
            }
            // Also skip if latest followup status is not in qualifying statuses
            if (!in_array(
                (int) $latest->status,
                LeadFollowup::FINANCIAL_REPORT_STATUSES,
                true
            )) {
                return null;
            }

            $client = $latest->enquiry->client ?? null;
            $totalAmount = (float) $latest->total_amount;

            // Get ALL followup IDs for this lead
            $allFollowupIdsForLead = LeadFollowup::where('lead_id', $latest->lead_id)->pluck('id');

            // Get approved payments (client received amount)
            $approvedPayments = PaymentAuditTrail::whereIn('lead_followup_id', $allFollowupIdsForLead)
                ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                ->get();
            $clientReceivedAmount = $approvedPayments->sum('paid_amount');

            // Get vendor payments for this lead
            $vendorPayments = $latest->enquiry->leadVendorPayments ?? collect();
            $totalVendorAmount = 0;
            $vendorNames = [];

            foreach ($vendorPayments as $vp) {
                $vendorAmount = round((float) $vp->adjusted_vendor_payable, 2);
                $totalVendorAmount += $vendorAmount;
                if ($vp->vendor) {
                    $vendorNames[] = $vp->vendor->name;
                }

            }

            // Keep cash received separate from chargeable booking revenue used
            // for booking profit; refunds reduce the chargeable amount.
            // Booking price from the latest valid pricing snapshot, as in
            // ProfitLossSummaryService::forPeriod.
            $financial = $calculate(
                LeadFollowup::latestPricingSnapshot((string) $latest->lead_id) ?? $latest
            );
            if (!$financial['has_approved_payment']) {
            return null;
             }
            $clientReceivedAmount = $financial['cash_received'];
            $totalVendorAmount = $financial['vendor_cost'];
            $vendorNames = $financial['vendor_names'];
            $profitLoss = $financial['booking_profit'];
            $profitLossPercent = $financial['booking_margin'];

            // Get sales person (representative)
            $salesPerson = $latest->enquiry->representative ?? null;
            $salesPersonName = $salesPerson ? $salesPerson->name : 'N/A';

            // Get manager name from SalesExecutiveAssignment table
            $managerName = 'N/A';
            if ($salesPerson) {
                $assignment = \App\Models\SalesExecutiveAssignment::where('sales_executive_id', $salesPerson->id)
                    ->where('status', 1)
                    ->with('manager')
                    ->first();
                if ($assignment && $assignment->manager) {
                    $managerName = $assignment->manager->name;
                }

            }
            // Get last paid date from approved payments
            $lastPaidDate = $approvedPayments->sortByDesc('paid_date')->first();
            $paidDateFormatted = $lastPaidDate && $lastPaidDate->paid_date
                ? Carbon::parse($lastPaidDate->paid_date)->format('d M Y')
                : 'N/A';

            $productName = collect($latest->enquiry?->product_ids_array ?? [])
                ->map(fn ($id) => $productNames->get($id))
                ->filter()
                ->implode(', ') ?: 'Unassigned product';
            $serviceName = collect($latest->service_ids_array ?? [])
                ->map(fn ($id) => $serviceNames->get($id))
                ->filter()
                ->implode(', ') ?: 'No service recorded';

            return (object) [
                'followup_id' => $latest->id,
                'lead_id' => $latest->lead_id,
                'customer_name' => $client->name ?? 'N/A',
                'client_received_amount' => $clientReceivedAmount,
                'booking_revenue_amount' => $financial['chargeable_revenue'],
                'cash_received_amount' => $financial['cash_received'],
                'overpayment_amount' => $financial['overpayment'],
                'customer_refunded_amount' => $financial['customer_refunded'],
                'paid_date' => $paidDateFormatted,
                'vendor_name' => !empty($vendorNames) ? implode(', ', $vendorNames) : 'N/A',
                'vendor_amount' => $totalVendorAmount,
                'profit_loss' => $profitLoss,
                'profit_loss_percent' => $profitLossPercent,
                'sales_person_name' => $salesPersonName,
                'manager_name' => $managerName,
                'product_name' => $productName,
                'service_name' => $serviceName,
                'status' => $latest->status,
                'created_at' => $latest->created_at,
            ];
        })->filter()->values());

        
        // Calculate summaries from all eligible filtered bookings.
        // The HTML detail table stays bounded by reportPageRows().
        $aggregateFilters = $request->except('format');

        unset(
            $aggregateFilters['pnl_margin'],
            $aggregateFilters['pnl_search']
        );

        $aggregateFilters['_allowed_representative_ids'] =
            $this->profitLossAllowedRepresentativeIds();

        $financialRows = (new \App\Exports\ProfitLossReportExport(
            $aggregateFilters
        ))->generator();

        $revenue = 0.0;
        $vendorCost = 0.0;
        $recordCount = 0;
        $lossCount = 0;
        $lowCount = 0;
        $productProfits = [];

        foreach ($financialRows as $row) {
            $recordCount++;

            $revenue += (float) $row->booking_revenue_amount;
            $vendorCost += (float) $row->vendor_amount;

            $profit = (float) $row->profit_loss;
            $margin = (float) $row->profit_loss_percent;

            if ($profit < 0) {
                $lossCount++;
            } elseif ($margin < 15) {
                $lowCount++;
            }

            $product = (string) (
                $row->product_name ?? 'Unassigned product'
            );

            $productProfits[$product] =
                ($productProfits[$product] ?? 0) + $profit;
        }

        $grossProfit = $revenue - $vendorCost;

        $profitSummary = [
            'revenue' => round($revenue, 2),
            'vendor_cost' => round($vendorCost, 2),
            'gross_profit' => round($grossProfit, 2),
            'gross_margin' => $revenue > 0
                ? ($grossProfit / $revenue) * 100
                : 0,
            'record_count' => $recordCount,
        ];

        $productBreakdown = collect($productProfits)
            ->map(fn ($profit, $product) => (object) [
                'product' => $product,
                'profit' => round($profit, 2),
            ])
            ->sortByDesc('profit')
            ->values()
            ->take(5);

        $marginCounts = [
            'loss' => $lossCount,
            'low' => $lowCount,
        ];

        // Get services and products for filter dropdown
        $services = Service::select('id', 'service')->get();
        $products = Product::select('id', 'product')->get();

        // Get staff based on logged-in user hierarchy
        $staff = in_array(
    $currentUser->authorizationRole(),
    UserType::ACCOUNTS_ROLES,
    true
)
    ? User::query()
        ->where('status', 1)
        ->whereHas('userType', fn ($q) =>
            $q->whereIn('user_type', UserType::SALES_ROLES)
        )
        ->orderBy('name')
        ->get()
    : $this->getUsersInHierarchy();
        if (!$staff) {
            $authUser = auth()->user();
            $staff = $authUser ? collect([$authUser]) : collect();
        }

        return view('admin.report.profit_loss_report', compact(
            'profitLossData',
            'services',
            'products',
            'staff',
            'statusArray',
            'representatives',
            'managers',
            'profitSummary',
            'productBreakdown',
            'marginCounts',
            'financialYearLabel'
        ));
    }

    /**
     * KPI Report - Aggregated per employee (sales person)
     */
    public function kpiReport(Request $request)
    {
        if (!auth()->check()) {
            return redirect()->route('login');
        }

        $currentUser = auth()->user();
        $representatives = getRepresentativeIds($currentUser);

        $targetPeriod = $this->resolveTargetPeriod($request);
        $query = LeadFollowup::with(['enquiry.representative.userType', 'enquiry.rideSegments'])
            ->whereIn('status', [0, 1, 2, 3, 4, 5, 6, 7, 8, 9]);

        $query = $this->applyRepresentativeScope($query);

        if ($request->filled('month')) {

            // Month filter uses lead's created_at date (not followup's)
            $month = Carbon::createFromFormat('Y-m', $request->month);

            $start = $month->copy()->startOfMonth()->startOfDay();
            $end   = $month->copy()->endOfMonth()->endOfDay();

            $query->whereHas('enquiry', function ($q) use ($start, $end) {
                $q->where('created_at', '>=', $start)
                    ->where('created_at', '<=', $end);
            });
        } else {

            if ($request->filled('from_date')) {
                $fromDate = Carbon::parse($request->from_date)->startOfDay();
                $query->whereHas('enquiry', function ($q) use ($fromDate) {
                    $q->where('created_at', '>=', $fromDate);
                });
            }

            if ($request->filled('to_date')) {
                $toDate = Carbon::parse($request->to_date)->endOfDay();
                $query->whereHas('enquiry', function ($q) use ($toDate) {
                    $q->where('created_at', '<=', $toDate);
                });
            }
        }
        // if ($request->filled('from_date')) {
        //     $fromDate = Carbon::parse($request->from_date)->startOfDay();
        //     $query->whereHas('enquiry.rideSegments', function ($q) use ($fromDate) {
        //         $q->where('from_date', '>=', $fromDate);
        //     });
        // }

        // if ($request->filled('to_date')) {
        //     $toDate = Carbon::parse($request->to_date)->endOfDay();
        //     $query->whereHas('enquiry.rideSegments', function ($q) use ($toDate) {
        //         $q->where('to_date', '<=', $toDate);
        //     });
        // }

        if ($request->filled('from_create_date')) {
            $fromDate = Carbon::parse($request->from_create_date)->startOfDay();
            $query->whereHas('enquiry', function ($q) use ($fromDate) {
                $q->where('created_at', '>=', $fromDate);
            });
        }

        if ($request->filled('to_create_date')) {
            $toDate = Carbon::parse($request->to_create_date)->endOfDay();
            $query->whereHas('enquiry', function ($q) use ($toDate) {
                $q->where('created_at', '<=', $toDate);
            });
        }

        if ($request->filled('service_name')) {
            $serviceName = $request->service_name;
            $query->where(function ($q) use ($serviceName) {
                $q->where('service_ids', 'like', '%' . $serviceName . '%')
                    ->orWhere('service_ids', 'like', '%"' . $serviceName . '"%');
            });
        }

        if ($request->filled('representative_user_id')) {
            $representativeUserId = $request->representative_user_id;
            $this->abortIfRepresentativeOutsideScope($representativeUserId);
            $query->whereHas('enquiry', function ($q) use ($representativeUserId) {
                $q->where('representative_user_id', $representativeUserId);
            });
        }

        if ($request->filled('product_id')) {
            $query->whereHas('enquiry', function ($q) use ($request) {
                $q->where('product_ids', 'like', '%' . $request->product_id . '%');
            });
        }

        if ($request->filled('manager_user_id')) {
            $managerUserId = $request->manager_user_id;
            $this->abortIfRepresentativeOutsideScope($managerUserId);
            // Get all sales executives assigned to this manager
            $assignedExecutives = \App\Models\SalesExecutiveAssignment::getSalesExecutivesForManager($managerUserId);
            $assignedExecutiveIds = $assignedExecutives->pluck('id')->toArray();
            // Include the manager themselves in the filter
            $assignedExecutiveIds[] = $managerUserId;

            $query->whereHas('enquiry', function ($q) use ($assignedExecutiveIds) {
                $q->whereIn('representative_user_id', $assignedExecutiveIds);
            });
        }

        // KPI counters need the full filtered scope, not a limited page of leads.
        $rankedFollowups = (clone $query)->setEagerLoads([])->select('id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY lead_id ORDER BY created_at DESC) AS row_number');
        $latestFollowups = (clone $query)->whereIn('id', \Illuminate\Support\Facades\DB::query()
            ->fromSub($rankedFollowups, 'ranked_followups')->select('id')->where('row_number', 1))
            ->orderBy('created_at', 'desc')->orderBy('id')->lazy(500);
        $groupedByRep = collect();
        foreach ($latestFollowups as $followup) {
            $representative = $followup->enquiry->representative ?? null;
            $repId = $representative ? $representative->id : 'no_rep';
            $counts = $groupedByRep->get($repId, [
                'representative' => $representative,
                'total_leads' => 0, 'active' => 0, 'cancelled' => 0, 'completed' => 0,
            ]);
            $counts['total_leads']++;
            $counts['active'] += in_array($followup->status, [1]) ? 1 : 0;
            $counts['cancelled'] += $followup->status == 2 ? 1 : 0;
            $counts['completed'] += in_array($followup->status, [3, 4, 5, 7, 8]) ? 1 : 0;
            $groupedByRep->put($repId, $counts);
        }

        $kpiUsers = $this->scopedSalesUsers();

        if ($request->filled('representative_user_id')) {
            $kpiUsers = $kpiUsers->where('id', (string) $request->representative_user_id)->values();
        }

        if ($request->filled('manager_user_id')) {
            $managerTeamIds = \App\Models\SalesExecutiveAssignment::getSalesExecutivesForManager(
                $request->manager_user_id
            )->pluck('id')->map('strval')->push((string) $request->manager_user_id)->unique();

            $kpiUsers = $kpiUsers->filter(
                fn (User $user) => $managerTeamIds->contains((string) $user->id)
            )->values();
        }

        $kpiData = $kpiUsers->map(function (User $rep) use ($groupedByRep, $targetPeriod) {
            $group = $groupedByRep->get($rep->id, [
                'total_leads' => 0,
                'active' => 0,
                'cancelled' => 0,
                'completed' => 0,
            ]);
            $totalLeads = (int) $group['total_leads'];
            $targetStats = $this->getTargetStatsForRepresentative(
                $rep->id,
                $targetPeriod['year'],
                $targetPeriod['month']
            );

            return (object) [
                'representative_id' => $rep->id,
                'employee' => $rep->name,
                'total_leads' => $totalLeads,
                'active' => (int) $group['active'],
                'cancelled' => (int) $group['cancelled'],
                'completed' => (int) $group['completed'],
                'conversion_rate' => $totalLeads > 0 ? ((int) $group['completed'] / $totalLeads) * 100 : 0,
                'target_amount' => $targetStats['target_amount'],
                'achieved_amount' => $targetStats['achieved_amount'],
                'remaining_amount' => $targetStats['remaining_amount'],
            ];
        })->values();

        $kpiTotals = [
            'target_amount' => $kpiData->sum('target_amount'),
            'achieved_amount' => $kpiData->sum('achieved_amount'),
            'remaining_amount' => $kpiData->sum('remaining_amount'),
        ];

        $services = Service::select('id', 'service')->get();
        $managers = User::whereIn('user_type_id', \App\Models\UserType::whereNotNull('parent_id')->pluck('parent_id')->unique())->where('status', 1)->orderBy('name')->get();
        $staff = $this->getUsersInHierarchy();

        return view('admin.report.kpi_report', compact('kpiData', 'services', 'staff', 'managers', 'representatives', 'kpiTotals'));
    }

    /**
     * Export KPI report
     */
    public function exportKpiReport(Request $request)
    {
        if (in_array($request->user()?->userType?->user_type, \App\Models\UserType::ACCOUNTS_ROLES, true)) {
            foreach ([$request->input('representative_user_id'), $request->input('manager_user_id')] as $person) {
                app(\App\Services\Kpi\KpiDataScopeService::class)->assertRequestedUserAllowed($request->user(), $person, 'accounts');
            }
        }
        try {
            if ($response = $this->abortLargeUnfilteredExport($request)) {
                return $response;
            }

            $format = $request->get('format', 'xlsx');
            $filters = $request->all();

            if (!empty($filters['representative_user_id'])) {
                if (!in_array($request->user()?->userType?->user_type, \App\Models\UserType::ACCOUNTS_ROLES, true)) $this->abortIfRepresentativeOutsideScope($filters['representative_user_id']);
            }

            if (!empty($filters['manager_user_id'])) {
                if (!in_array($request->user()?->userType?->user_type, \App\Models\UserType::ACCOUNTS_ROLES, true)) $this->abortIfRepresentativeOutsideScope($filters['manager_user_id']);
            }

            $fileName = 'kpi_report_' . date('Y-m-d_His') . '.' . $format;

            return Excel::download(new \App\Exports\KPIReportExport($filters), $fileName);
        } catch (\Exception $e) {
            Log::error('Error exporting KPI report: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error exporting KPI report: ' . $e->getMessage());
        }
        // try {
        //     $format = $request->get('format', 'xlsx');
        //     $filters = $request->except('format');

        //     $fileName = 'kpi_report_' . date('Y-m-d_His') . '.' . ($format === 'csv' ? 'csv' : 'xlsx');

        //     return Excel::download(new \App\Exports\KPIReportExport($filters), $fileName);

        // } catch (\Exception $e) {
        //     \Log::error('KPI export error: ' . $e->getMessage() . ' | ' . $e->getTraceAsString());
        //     return response()->json(['error' => 'Export failed: ' . $e->getMessage()], 500);
        // }
    }

    /**
     * Export individual KPI report for a specific sales executive/manager
     */
    public function exportKpiReportIndividual(Request $request, $representative_id)
    {
        if (in_array($request->user()?->userType?->user_type, \App\Models\UserType::ACCOUNTS_ROLES, true)) {
            foreach ([$representative_id, $request->input('representative_user_id'), $request->input('manager_user_id')] as $person) {
                app(\App\Services\Kpi\KpiDataScopeService::class)->assertRequestedUserAllowed($request->user(), $person, 'accounts');
            }
        }
        try {
            if ($response = $this->abortLargeUnfilteredExport($request)) {
                return $response;
            }

            $format = $request->get('format', 'xlsx');
            $filters = $request->all();

            if (!in_array($request->user()?->userType?->user_type, \App\Models\UserType::ACCOUNTS_ROLES, true)) $this->abortIfRepresentativeOutsideScope($representative_id);

            if (!empty($filters['representative_user_id'])) {
                if (!in_array($request->user()?->userType?->user_type, \App\Models\UserType::ACCOUNTS_ROLES, true)) $this->abortIfRepresentativeOutsideScope($filters['representative_user_id']);
            }

            if (!empty($filters['manager_user_id'])) {
                if (!in_array($request->user()?->userType?->user_type, \App\Models\UserType::ACCOUNTS_ROLES, true)) $this->abortIfRepresentativeOutsideScope($filters['manager_user_id']);
            }

            // Get the representative name for the filename
            $representative = User::find($representative_id);
            $repName = $representative ? preg_replace('/[^A-Za-z0-9_]/', '_', $representative->name) : 'unknown';

            $fileName = 'kpi_report_' . $repName . '_' . date('Y-m-d_His') . '.' . $format;

            return Excel::download(new \App\Exports\KPIReportIndividualExport($filters, $representative_id), $fileName);
        } catch (\Exception $e) {
            Log::error('Error exporting individual KPI report: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error exporting individual KPI report: ' . $e->getMessage());
        }
    }

    /**
     * Export Profit/Loss Report to Excel/CSV
     */

private function validateProfitLossFilters(Request $request, array $rules = []): ?string
{
    $this->applyOwnerReportingPeriod($request);

    $ranges = [
        'from_date' => 'to_date',
        'from_create_date' => 'to_create_date',
        'from_payment_date' => 'to_payment_date',
    ];
    // Validate the shape before Laravel's date parser receives the value.
    $dateRules = ['bail', 'nullable', 'string', 'regex:/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', 'date_format:Y-m-d'];
    foreach ($ranges as $from => $to) {
        $rules[$from] = $rules[$to] = $dateRules;
    }
    $rules['payment_range'] = ['nullable', 'in:all'];

    $filters = $request->validate($rules);

    // Only compare dates after both bounds have passed format validation.
    $rangeRules = [];
    foreach ($ranges as $from => $to) {
        if (isset($filters[$from], $filters[$to])) {
            $rangeRules[$to] = ['date_format:Y-m-d', "after_or_equal:{$from}"];
        }
    }

    if ($rangeRules !== []) {
        $request->validate($rangeRules);
    }

    $today = now(config('app.timezone'));
    $startYear = $today->month < 4 ? $today->year - 1 : $today->year;
    $start = $today->copy()->setDate($startYear, 4, 1)->startOfDay();
    $lastDay = $start->copy()->addYear()->subDay();
    $paymentDates = [
        'from_payment_date' => $start->toDateString(),
        'to_payment_date' => $lastDay->toDateString(),
    ];

    // Explicit payment, service, and lead creation date filters retain their existing scope.
    if (!$request->anyFilled(array_merge(array_keys($ranges), array_values($ranges)))) {
        // payment_range=all keeps the previous unfiltered scope (every payment date) on request.
        if ($request->input('payment_range') === 'all') {
            return 'All time · all payment dates';
        }

        $request->merge($paymentDates);
    }

    if ($request->input('from_payment_date') !== $paymentDates['from_payment_date']
        || $request->input('to_payment_date') !== $paymentDates['to_payment_date']) {
        return null;
    }

    return sprintf('FY %s–%s · %s–%s', $start->format('Y'), $lastDay->format('y'), $start->format('j M Y'), $lastDay->format('j M Y'));
}

/**
 * Owner Dashboard links open P&L with the Owner reporting period
 * (period=monthly&month=Y-m or period=custom&from_month&to_month). Resolve it
 * with the shared OwnerReportingPeriod and express it as the existing
 * first-approved-payment cohort range, so the list, XLSX and CSV read exactly
 * the cohort the Owner cards report.
 */
private function applyOwnerReportingPeriod(Request $request): void
{
    if (!$request->filled('period')) {
        return;
    }

    if ($request->filled('from_payment_date') || $request->filled('to_payment_date')) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'period' => 'Use either a reporting period or payment dates, not both.',
        ]);
    }

    $period = OwnerReportingPeriod::resolve($request);

    $request->merge([
        'from_payment_date' => $period['start']->toDateString(),
        'to_payment_date' => $period['last_day']->toDateString(),
    ]);
}

public function exportProfitLossReport(Request $request)
{
    $this->abortIfSalesRoleForSensitiveReport();
    $this->abortIfSalesRoleForSensitiveExport();

    $this->validateProfitLossFilters($request, [
        'pnl_margin' => ['nullable', 'in:healthy,low,loss'],
        'pnl_search' => ['nullable', 'string', 'max:255'],
    ]);

    try {
        if ($response = $this->abortLargeUnfilteredExport($request)) {
            return $response;
        }

        $format = $request->get('format', 'xlsx');
        $filters = $request->except('format');

        if (!empty($filters['representative_user_id'])) {
            $this->assertProfitLossRepresentativeAllowed(
                $filters['representative_user_id']
            );
        }

        if (!empty($filters['manager_user_id'])) {
            $this->assertProfitLossRepresentativeAllowed(
                $filters['manager_user_id']
            );
        }

        $filters['_allowed_representative_ids'] =
            $this->profitLossAllowedRepresentativeIds();

        $fileName = 'profit_loss_report_'
            . date('Y-m-d_His')
            . '.'
            . $format;

        return Excel::download(
            new \App\Exports\ProfitLossReportExport($filters),
            $fileName
        );

    } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
        throw $e;

    } catch (\Exception $e) {
        Log::error(
            'Error exporting profit/loss report: ' . $e->getMessage()
        );

        return redirect()->back()->with(
            'error',
            'Error exporting profit/loss report. Please try again.'
        );
    }
}

    private function resolveTargetPeriod(Request $request): array
    {
        // If month filter provided (format: Y-m), use it directly
        if ($request->filled('month')) {
            try {
                $date = Carbon::createFromFormat('Y-m', $request->month);
                return [
                    'year'  => (int) $date->format('Y'),
                    'month' => (int) $date->format('n'),
                ];
            } catch (\Throwable $e) {
            }
        }

        $date = null;
        foreach (['from_date', 'to_date', 'from_create_date', 'to_create_date'] as $param) {
            if ($request->filled($param)) {
                try {
                    $date = Carbon::parse($request->input($param));
                    break;
                } catch (\Throwable $e) {
                    continue;
                }
            }
        }

        $date = $date ?: Carbon::now();

        return [
            'year' => (int) $date->format('Y'),
            'month' => (int) $date->format('n'),
        ];
    }

    /**
     * AJAX: Get sales persons assigned to a specific manager
     */
    public function getSalesPersonsByManager(Request $request)
    {
        $managerId = $request->get('manager_id');

        if ($managerId) {
            $this->abortIfRepresentativeOutsideScope($managerId);
        }

        if (!$managerId) {
            // Return all staff in hierarchy when no manager selected
            $staff = $this->getUsersInHierarchy();
            if (!$staff) {
                $authUser = auth()->user();
                $staff = $authUser ? collect([$authUser]) : collect();
            }
            return response()->json([
                'data' => $staff->map(function ($u) {
                    return [
                        'id' => $u->id,
                        'name' => $u->name,
                        'user_type' => optional($u->userType)->user_type ?? 'N/A',
                    ];
                })->values()
            ]);
        }

        $executives = \App\Models\SalesExecutiveAssignment::getSalesExecutivesForManager($managerId);

        // Include the manager themselves in the list (manager is also a sales person)
        $manager = User::with('userType')->find($managerId);
        if ($manager) {
            // Prepend manager to the collection so they appear first
            $executives = collect([$manager])->merge($executives);
        }

        return response()->json([
            'data' => $executives->map(function ($u) {
                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'user_type' => optional($u->userType)->user_type ?? 'N/A',
                ];
            })->values()
        ]);
    }

    // private function getTargetStatsForRepresentative($repId, int $year, int $month): array
    // {
    //     // use raw rep id (may be UUID string) when querying
    //     $targetAmount = Target::where('sales_executive_id', $repId)
    //         ->where('year', $year)
    //         ->where('month', $month)
    //         ->where('status', 'active')
    //         ->sum('target_amount');

    //     $achievedAmount = LeadFollowup::whereHas('enquiry', function ($q) use ($repId) {
    //         $q->where('representative_user_id', $repId);
    //     })
    //         ->whereYear('created_at', $year)
    //         ->whereMonth('created_at', $month)
    //         ->whereHas('paymentAuditTrail', function ($q) {
    //             $q->where('payment_status', 1);
    //         })
    //         ->sum('total_amount');

    //     $remainingAmount = max(0, (float) $targetAmount - (float) $achievedAmount);

    //     return [
    //         'target_amount' => (float) $targetAmount,
    //         'achieved_amount' => (float) $achievedAmount,
    //         'remaining_amount' => (float) $remainingAmount,
    //     ];
    // }

 private function getTargetStatsForRepresentative(
    $repId,
    int $year,
    int $month
): array {
    $targetAmount =
        app(
            TargetResolverService::class
        )
        ->amountForUsers(
            [
                (string) $repId,
            ],
            $year,
            $month
        );

    $achievedAmount =
        app(
            SalesAchievementService::class
        )
        ->amountForUsers(
            [
                (string) $repId,
            ],
            $year,
            $month
        );

    return [
        'target_amount' =>
            (float) $targetAmount,

        'achieved_amount' =>
            (float) $achievedAmount,

        'remaining_amount' =>
            max(
                0,
                (float) $targetAmount
                -
                (float) $achievedAmount
            ),
    ];
}
}
