<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\City;
use App\Models\Lead;
use App\Models\User;
use Faker\Core\Uuid;
use App\Models\Client;
use App\Models\Country;
use App\Models\Product;
use App\Models\Service;
use App\Models\LeadRide;
use App\Models\UserType;
use Illuminate\Support\Str;
use App\Imports\LeadsImport;
use App\Models\ExtraService;
use App\Models\LeadFollowup;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use App\Models\PaymentAuditTrail;
use App\Models\LeadAuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Services\AirpointsIntegrationService;
use App\Services\LeadAllocationService;
use App\Services\LeadAssignmentFollowupService;
use App\Services\LeadAiCurrentFactsService;
use App\Services\LeadSourceFollowupService;
use App\Services\LeadStatusTransitionService;
use App\Services\LeadListFilter;
use App\Services\SalesAmountCalculator;
use App\Support\PhoneNormalizer;
use function App\Helpers\getRepresentativeIds;
use App\Services\ActiveLeadService;
use App\Models\LeadAllocationQueue;
use App\Models\LeadAiScore;
use App\Models\LeadAiScoringSetting;
use App\Models\KpiOutreachAssignment;
use App\Services\Kpi\KpiOutreachService;
use App\Services\Kpi\KpiActivityRecorder;
use App\Services\ActivityAuditService;
use App\Models\ActivityAudit;
use Illuminate\Database\Eloquent\Builder;

class ClientController extends Controller
{
    private const UNASSIGNED_REPRESENTATIVE_FILTERS = [
        'na',
        'n/a',
        'unassigned',
    ];

    private function isUnassignedRepresentativeFilter($value): bool
    {
        return in_array(
            strtolower(trim((string) $value)),
            self::UNASSIGNED_REPRESENTATIVE_FILTERS,
            true
        );
    }

    /**
     * Helper method to get users in hierarchy based on user types and sales executive assignments
     */
    private function getUsersInHierarchy()
    {
        try {
            $currentUser = auth()->user();

            // If user doesn't have a user type, return all users as fallback
            if (!$currentUser || !$currentUser->userType) {
                return User::all();
            }

            // If the logged-in user is a Sales Manager, allow them to see other Sales Managers
            // as well as Sales Executives (so they can assign to managers and their team).
            // try {
            //     $roleName = $currentUser->userType->user_type;
            //     if (trim(strtolower($roleName)) === trim(strtolower(UserType::SALES_MANAGER))) {
            //         $typeIds = UserType::whereIn('user_type', [UserType::SALES_MANAGER, UserType::SALES_EXECUTIVE])->pluck('id')->toArray();
            //         return User::whereIn('user_type_id', $typeIds)->where('status', 1)->get();
            //     }
            //     // If the logged-in user is a Senior Sales Manager, allow them to see
            //     // Senior Sales Managers, Sales Managers, and Sales Executives.
            //     if (trim(strtolower($roleName)) === trim(strtolower(UserType::SENIOR_SALES_MANAGER))) {
            //         $typeIds = UserType::whereIn('user_type', [UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER, UserType::SALES_EXECUTIVE])->pluck('id')->toArray();
            //         return User::whereIn('user_type_id', $typeIds)->where('status', 1)->get();
            //     }
            // } catch (\Exception $e) {
            //     // don't block normal flow on errors here; fall back to default behaviour
            //     Log::warning('Error evaluating Sales Manager special case: ' . $e->getMessage());
            // }

            $userType = $currentUser->authorizationRole();

            // Admin and Super Admin can see all users
            if (in_array($userType, [UserType::SUPER_ADMIN, UserType::ADMIN])) {
                return User::where('status', 1)->get();
            }

            // Sales Managers can see themselves + assigned sales executives
            if (in_array($userType, [UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER])) {
                $assignedExecutiveIds = \App\Models\SalesExecutiveAssignment::getSalesExecutivesForManager($currentUser->id)->pluck('id');
                $userIds = $assignedExecutiveIds->push($currentUser->id); // Include manager's own ID

                return User::whereIn('id', $userIds)->where('status', 1)->get();
            }

            // Operations roles - allow them to see all active users except Super Admin and Admin
            if (in_array($userType, UserType::OPERATIONS_ROLES)) {
                // Get user_type ids for admin/super admin to exclude
                $excludeTypeIds = UserType::whereIn('user_type', [UserType::SUPER_ADMIN, UserType::ADMIN])->pluck('id')->toArray();

                return User::where('status', 1)
                    ->whereNotIn('user_type_id', $excludeTypeIds)
                    ->get();
            }

            // For other roles (Sales Executive, etc.) - only return themselves
            return collect([$currentUser]);
        } catch (\Exception $e) {
            // Log the error and return current user as fallback
            Log::error('Error getting users in hierarchy: ' . $e->getMessage());
            return collect([auth()->user()]);
        }
    }

    private function normalizeIdList($value): array
    {
        if ($value instanceof \Illuminate\Support\Collection) {
            $value = $value->all();
        }

        if (is_array($value)) {
            $ids = $value;
        } elseif (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                $ids = $decoded;
            } elseif (is_string($decoded)) {
                $decodedAgain = json_decode($decoded, true);
                $ids = is_array($decodedAgain) ? $decodedAgain : [$decoded];
            } else {
                $ids = [];
            }
        } else {
            $ids = [];
        }

        $ids = array_filter($ids, function ($id) {
            return (is_string($id) || is_numeric($id)) && trim((string) $id) !== '';
        });

        return array_values(array_unique(array_map('strval', $ids)));
    }

    private function buildLeadExportRow($lead, int $index, $allProducts, ?array $effectiveAffected = null): array
    {
        // Scheduled follow-up columns use the actual latest activity. The
        // commercial status below deliberately ignores follow-up-only actions.
        $latestFollowup = $lead->leadFollowups
            ->sortByDesc('created_at')
            ->sortByDesc('id')
            ->first();

        $productIds = is_array($lead->product_ids)
            ? $lead->product_ids
            : (json_decode($lead->product_ids, true) ?? []);

        $productNames = collect($productIds)
            ->map(fn($id) => $allProducts->get((string) $id) ?? $allProducts->get($id))
            ->filter()
            ->pluck('product')
            ->implode(', ');

        $firstSegment = $lead->rideSegments->first();
        $lastSegment = $lead->rideSegments->last();
        $statusResolver = app(LeadStatusTransitionService::class);
        // T-064: effective payment status for leads with a reversed/deleted installment
        // ($effectiveAffected: one lookup for the whole export instead of one per row).
        $statusText = app(\App\Services\Payments\EffectivePaymentStatusResolver::class)
            ->label((string) $lead->id, $statusResolver->displayedBusinessStatus($lead), 'N/A', $effectiveAffected);

        $formatDate = function ($date, $format = 'Y-m-d') {
            if (!$date) return '';
            try {
                if (is_string($date)) {
                    return Carbon::parse($date)->format($format);
                }
                return $date->format($format);
            } catch (\Exception $e) {
                return is_string($date) ? $date : '';
            }
        };

        $phoneDigits = $lead->client
            ? PhoneNormalizer::digits($lead->client->contact_number)
            : '';
        $altDigits = $lead->client
            ? PhoneNormalizer::digits($lead->client->alternate_number)
            : '';

        return [
            $index + 1,
            $lead->client->name ?? '',
            $lead->client->company_name ?? '',
            $lead->client->gst_number ?? '',
            $lead->client->email ?? '',
            $phoneDigits,
            $altDigits,
            $lead->client->date_of_birth ? $formatDate($lead->client->date_of_birth) : '',
            $lead->client->address ?? '',
            $lead->client->country->name ?? '',
            $lead->client->city->name ?? '',
            $productNames,
            $lead->representative->name ?? '',
            $lead->number_of_passengers ?? 1,
            $firstSegment ? $formatDate($firstSegment->from_date) : '',
            $lastSegment ? $formatDate($lastSegment->to_date) : '',
            $firstSegment ? $firstSegment->from_place : '',
            $lastSegment ? $lastSegment->to_place : '',
            $latestFollowup && $latestFollowup->next_followup_date ? $formatDate($latestFollowup->next_followup_date, 'Y-m-d H:i') : '',
            $statusText,
            $formatDate($lead->created_at, 'Y-m-d H:i:s'),
            $formatDate($lead->updated_at, 'Y-m-d H:i:s'),
            $lead->leadFollowups->pluck('followup_note')->filter()->implode('; '),
        ];
    }

    private function abortUnlessCanAccessLead(Lead $lead): void
    {
        $user = auth()->user();

        if (!$user) {
            abort(403, 'You are not allowed to access this lead.');
        }

        $representatives = getRepresentativeIds($user);

        if ($representatives === null) {
            return;
        }

        if ($representatives instanceof \Illuminate\Support\Collection) {
            $representatives = $representatives->all();
        }

        $representatives = array_map('strval', (array) $representatives);

        if (!in_array((string) $lead->representative_user_id, $representatives, true)) {
            abort(403, 'You are not allowed to access this lead.');
        }
    }

    private function abortUnlessCanAccessClient(Client $client): void
    {
        $user = auth()->user();

        if (!$user) {
            abort(403, 'You are not allowed to access this client.');
        }

        $representatives = getRepresentativeIds($user);

        if ($representatives === null) {
            return;
        }

        if ($representatives instanceof \Illuminate\Support\Collection) {
            $representatives = $representatives->all();
        }

        $representatives = array_map('strval', (array) $representatives);

        $canAccess = $client->leads()
            ->whereIn('representative_user_id', $representatives)
            ->exists();

        if (!$canAccess) {
            abort(403, 'You are not allowed to access this client.');
        }
    }

    public function buildLeadFollowupViewData(Lead $lead): array
    {
        $lead->loadMissing(['rideSegments', 'client']);

        $clientInfo = [
            'name' => $lead->client->name ?? 'N/A',
            'email' => $lead->client->email ?? 'N/A',
            'phone' => $lead->client->contact_number ?? 'N/A',
            'services' => 'N/A',
            'products' => 'N/A',
            'trip_from' => 'N/A',
            'trip_to' => 'N/A',
            'passengers' => $lead->number_of_passengers ?? 'N/A',
            'occasion' => $lead->occasion ?? 'N/A',
        ];

        $services = Service::with(['extraServices' => function ($query) {
            $query->where('extra_services.status', 1)
                ->select(
                    'extra_services.id',
                    'extra_services.extra_service',
                    'extra_services.extra_service_amount',
                    'extra_services.status'
                );
        }])->get();

        $allExtraServices = \Illuminate\Support\Facades\Schema::hasTable('extra_services')
            ? ExtraService::customerVisible()
                ->select(
                    'id',
                    'extra_service',
                    'description',
                    'extra_service_amount',
                    'status',
                    'usage_scope'
                )
                ->get()
            : collect();

        $leadServiceIds = $this->normalizeIdList($lead->service_ids);

        if (!empty($leadServiceIds)) {
            try {
                $clientInfo['services'] = Service::whereIn('id', $leadServiceIds)
                    ->pluck('service')
                    ->implode(', ');
            } catch (\Exception $e) {
                Log::error('Error processing service IDs for lead: ' . $e->getMessage());
            }
        }

        try {
            $productNames = $lead->product_names ?? [];
            $clientInfo['products'] = is_array($productNames)
                ? implode(', ', $productNames)
                : ($productNames ?: 'N/A');
        } catch (\Exception $e) {
            Log::error('Error processing product IDs for lead: ' . $e->getMessage());
            $clientInfo['products'] = 'N/A';
        }

        if ($lead->rideSegments && $lead->rideSegments->count() > 0) {
            $firstSegment = $lead->rideSegments->first();
            $lastSegment = $lead->rideSegments->last();

            $clientInfo['trip_from'] = date('Y-m-d', strtotime($firstSegment->from_date)) . ' - ' . $firstSegment->from_place;
            $clientInfo['trip_to'] = date('Y-m-d', strtotime($lastSegment->to_date)) . ' - ' . $lastSegment->to_place;
        }

        $followups = $lead->leadFollowups()
            ->with(['paymentAuditTrail', 'followedBy',
                // Display-only history including reversed originals (Add Follow-up history list).
                'paymentAuditHistory' => fn ($query) => $query->with(\App\Support\PaymentReversalPresenter::with())])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $latestFollowup = $followups->first();

        // Prefill from the authoritative booking-pricing snapshot. A later
        // informational/rejected follow-up with a zero total must not erase
        // the last valid booking price shown in the form.
        $lastFollowupWithAmount = LeadFollowup::latestPricingSnapshot((string) $lead->id);

        $selectedServices = [];
        $selectedExtraServices = [];
        $availableServiceIds = $services->pluck('id')->map(fn ($id) => (string) $id)->toArray();
        $availableExtraServiceIds = $allExtraServices->pluck('id')->map(fn ($id) => (string) $id)->toArray();

        // Restore the most recently saved service configuration, not just the last
        // follow-up that contained an amount.  A sales user can select an extra
        // service and save a normal follow-up before selecting a payment status;
        // the next payment breakdown must still include that saved extra.
        $latestConfiguredFollowup = $followups->first(function ($followup) {
            return !empty($this->normalizeIdList($followup->service_ids))
                || !empty($this->normalizeIdList($followup->extra_service_ids));
        });
        $selectionFollowup = $latestConfiguredFollowup ?: $lastFollowupWithAmount;

        if ($selectionFollowup) {
            $followupServiceIds = $this->normalizeIdList($selectionFollowup->service_ids);
            $selectedServices = !empty($followupServiceIds)
                ? array_values(array_intersect($followupServiceIds, $availableServiceIds))
                : $leadServiceIds;

            $followupExtraServiceIds = $this->normalizeIdList($selectionFollowup->extra_service_ids);
            $selectedExtraServices = array_values(array_intersect($followupExtraServiceIds, $availableExtraServiceIds));
        } else {
            $selectedServices = $leadServiceIds;
        }

        $selectedServices = array_values(array_filter($selectedServices));
        $selectedExtraServices = array_values(array_filter($selectedExtraServices));

        $mappedServiceIds = array_values(array_unique(array_merge($leadServiceIds, $selectedServices)));
        $mappedExtraServiceIds = [];

        if (!empty($mappedServiceIds)) {
            $mappedExtraServiceIds = Service::whereIn('id', $mappedServiceIds)
                ->with('extraServices:id')
                ->get()
                ->flatMap(function ($service) {
                    return $service->extraServices->pluck('id');
                })
                ->unique()
                ->values()
                ->all();
        }

        // Keep the customer-visible catalogue available to the workspace. The browser filters
        // it against the selected service, so a newly selected service can immediately expose
        // its own extras without requiring a second server-rendered list.
        $allowedExtraServiceIds = array_unique(array_merge($mappedExtraServiceIds, $selectedExtraServices));

        $selectedServiceModels = $services
            ->whereIn('id', $selectedServices)
            ->values();

        $selectedExtraServiceModels = $allExtraServices
            ->whereIn('id', $selectedExtraServices)
            ->values();

        $servicePrices = [];
        $serviceFeePercents = [];
        $extraServicePrices = [];

        foreach ($services as $service) {
            $servicePrices[$service->id] = $service->service_amount;
            $serviceFeePercents[$service->id] = (float) ($service->fees_percent ?? 0);
        }

        foreach ($allExtraServices as $extraService) {
            $extraServicePrices[$extraService->id] = $extraService->extra_service_amount;
        }

        $serviceExtraServicesMap = $services->mapWithKeys(function ($service) {
            return [
                $service->id => $service->extraServices->pluck('id')->values()->all(),
            ];
        })->toArray();

        $lastFollowupTotalAmount = $lastFollowupWithAmount ? $lastFollowupWithAmount->total_amount : null;
        $lastFollowupServiceAmount = $lastFollowupWithAmount ? $lastFollowupWithAmount->service_amount : null;
        $lastFollowupDiscountAmount = $lastFollowupWithAmount ? $lastFollowupWithAmount->discount_amount : null;
        $lastFollowupServiceDetails = $lastFollowupWithAmount && $lastFollowupWithAmount->service_details
            ? (is_string($lastFollowupWithAmount->service_details)
                ? json_decode($lastFollowupWithAmount->service_details, true)
                : $lastFollowupWithAmount->service_details)
            : [];

        $lastFollowupServiceIds = $lastFollowupWithAmount
            ? $this->normalizeIdList($lastFollowupWithAmount->service_ids)
            : [];

        // The browser uses this value to rebuild payment rows.  It must mirror the
        // saved selection above, including extras saved by a non-payment follow-up.
        $lastFollowupExtraServiceIds = $selectedExtraServices;

        $totalServiceAmount = $selectedServiceModels->sum('service_amount');
        $totalExtraServiceAmount = $selectedExtraServiceModels->sum('extra_service_amount');
        $totalAmount = 0;
        $isStoredAmount = false;
            if (
                $latestFollowup &&
                $latestFollowup->total_amount !== null &&
                (
                    $latestFollowup->pricing_revision !== null ||
                    (float) $latestFollowup->total_amount > 0
                )
            ) {
                $totalAmount = (float) $latestFollowup->total_amount;
                $isStoredAmount = true;
            } else {
                $pricingSnapshot = LeadFollowup::latestPricingSnapshot(
                    (string) $lead->id
                );

                if ($pricingSnapshot !== null) {
                    $totalAmount = (float) $pricingSnapshot->total_amount;
                    $isStoredAmount = true;
                } else {
                    $totalAmount =
                        $totalServiceAmount + $totalExtraServiceAmount;
                }
            }
        return [
            'clientInfo' => $clientInfo,
            'followups' => $followups,
            'latestFollowup' => $latestFollowup,
            'services' => $services,
            'allExtraServices' => $allExtraServices,
            'selectedServiceIds' => $selectedServices,
            'selectedExtraServiceIds' => $selectedExtraServices,
            'selectedServiceModels' => $selectedServiceModels,
            'selectedExtraServiceModels' => $selectedExtraServiceModels,
            'servicePrices' => $servicePrices,
            'serviceFeePercents' => $serviceFeePercents,
            'lastFollowupTotalAmount' => $lastFollowupTotalAmount,
            'lastFollowupServiceAmount' => $lastFollowupServiceAmount,
            'lastFollowupDiscountAmount' => $lastFollowupDiscountAmount,
            'lastFollowupServiceDetails' => $lastFollowupServiceDetails,
            'lastFollowupServiceIds' => $lastFollowupServiceIds,
            'lastFollowupExtraServiceIds' => $lastFollowupExtraServiceIds,
            'extraServicePrices' => $extraServicePrices,
            'serviceExtraServicesMap' => $serviceExtraServicesMap,
            'totalServiceAmount' => $totalServiceAmount,
            'totalExtraServiceAmount' => $totalExtraServiceAmount,
            'totalAmount' => $totalAmount,
            'isStoredAmount' => $isStoredAmount,
        ];
    }

    /**
     * Export DNP leads to Excel
     */
    public function exportDnpLeads(Request $request)
    {
        try {
            $filters = [
                'from_date' => $request->input('from_date'),
                'to_date' => $request->input('to_date'),
                'name' => $request->input('name'),
                'email' => $request->input('email'),
                'phone' => $request->input('phone'),
                'representative_user_id' => $request->input('representative_user_id'),
                // ids can be a comma separated string from datatable
                'ids' => $request->input('ids'),
            ];

            $fileName = 'dnp_leads_' . date('Y-m-d_H-i-s') . '.xlsx';

            return Excel::download(new \App\Exports\DnpLeadsExport($filters), $fileName);
        } catch (\Exception $e) {
            Log::error('Error exporting DNP leads: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error exporting DNP leads: ' . $e->getMessage());
        }
    }

    public function index(Request $request)
    {
        // $request->validate(['status' => ['nullable', Rule::in(array_merge(array_keys(LeadFollowup::statusLabels()), ['na', 'n/a']))]]);

    $dateGroups = [
            'service' => ['from_date', 'to_date'],
            'created' => ['from_created_date', 'to_created_date'],
            'followup' => [
                'from_followup_date',
                'to_followup_date',
                'followup_period',
            ],
        ];

        $dateKind = $request->input('date_kind');

        // Support older bookmarked URLs without date_kind.
        if (!array_key_exists((string) $dateKind, $dateGroups)) {
            if (
                $request->filled('from_followup_date') ||
                $request->filled('to_followup_date') ||
                $request->filled('followup_period')
            ) {
                $dateKind = 'followup';
            } elseif (
                $request->filled('from_created_date') ||
                $request->filled('to_created_date')
            ) {
                $dateKind = 'created';
            } else {
                $dateKind = 'service';
            }
        }

        $normalizedFilters = $request->all();
        $normalizedFilters['date_kind'] = $dateKind;

        foreach ($dateGroups as $kind => $fields) {
            if ($kind === $dateKind) {
                continue;
            }

            foreach ($fields as $field) {
                unset($normalizedFilters[$field]);
            }
        }

        $request->replace($normalizedFilters);


        $currentUser = auth()->user();

        $filterRole = $currentUser?->authorizationRole();

        $allowedStatusIds = in_array(
            $filterRole,
            UserType::SALES_ROLES,
            true
        )
            ? [0, 1, 2, 3, 4, 5, 10, 11]
            : array_keys(LeadFollowup::statusLabels());

        // Only View Leads filtering is affected.
        $request->validate([
            'status' => [
                'nullable',
                Rule::in($allowedStatusIds),
            ],
        ]);

        $isSuperAdmin = (bool) (
            $currentUser &&
            $currentUser->isSuperAdmin()
        );

        $representatives = getRepresentativeIds($currentUser);

        $canFilterUnassignedLeads =
        $representatives === null;

        $listFilter = app(LeadListFilter::class);
        $leadAiScoringSetting = $listFilter->setting();

        // Pagination settings
        $perPage = $request->input('per_page', 10);
        $perPage = min($perPage, 100); // Cap max per page

        // Cache key for metadata
        $cacheKey = 'leads_metadata_' . auth()->id();

        // Get "Call Not Connected" service id (cached)
        $dnpServiceId = \Illuminate\Support\Facades\Cache::remember('dnp_service_id', 3600, function () {
            $dnpService = Service::where('service', 'Call Not Connected')->first();
            return $dnpService ? $dnpService->id : null;
        });

        // Base query with selective eager loading
        $query = Lead::with([
            'client:id,name,company_name,gst_number,email,contact_number,country_id,city_id,status',
            'representative:id,name,email',
            'rideSegments:id,lead_id,from_date,to_date,from_place,to_place',
            'latestAiScore' => fn ($score) => $score->orderByDesc('id'),
        ])
            ->select('leads.id', 'leads.client_id', 'leads.representative_user_id', 'leads.service_ids', 'leads.product_ids', 'leads.created_at', 'leads.updated_at');

        if ($representatives) {
            $query->whereIn('representative_user_id', $representatives);
        }

        // Service Date filters
        if ($request->filled('from_date')) {
            $fromDate = Carbon::parse($request->from_date)->startOfDay();
            $query->whereHas('rideSegments', fn($q) => $q->where('from_date', '>=', $fromDate));
        }
        if ($request->filled('to_date')) {
            $toDate = Carbon::parse($request->to_date)->endOfDay();
            $query->whereHas('rideSegments', fn($q) => $q->where('to_date', '<=', $toDate));
        }

        // Client filters using JOIN for better performance
        foreach (['name', 'email', 'phone'] as $field) {
            if ($request->filled($field)) {
                $query->whereHas('client', fn($q) => $q->where($field === 'phone' ? 'contact_number' : $field, 'like', '%' . $request->$field . '%'));
            }
        }

    if ($request->filled('representative_user_id')) {
    $representativeId = $request->input('representative_user_id');

    if ($this->isUnassignedRepresentativeFilter($representativeId)) {
        $query->whereNull('representative_user_id');
    } else {
        $this->abortUnlessRepresentativeInScope($representativeId);
        $query->where('representative_user_id', $representativeId);
    }
}

        
        /*
        |--------------------------------------------------------------------------
        | View Leads - Status Filter
        |--------------------------------------------------------------------------
        | Role-wise validation is already performed above.
        | Filter only by the latest follow-up activity.
        |--------------------------------------------------------------------------
        */
        if ($request->filled('status')) {
            app(LeadStatusTransitionService::class)
                ->filterLatestActivity(
                    $query,
                    (int) $request->input('status')
                );
        }


/*
|--------------------------------------------------------------------------
| Allocation Queue Filter - Super Admin Only
|--------------------------------------------------------------------------
|
| Even if another user manually puts allocation_status in the URL,
| this filter is ignored unless they are Super Admin.
|
*/
if (
    $isSuperAdmin &&
    $request->filled('allocation_status')
) {

    $allocationStatus = strtolower(
        trim(
            (string) $request->input(
                'allocation_status'
            )
        )
    );

    if ($allocationStatus === 'queued') {

        /*
         * Waiting queue:
         *
         * - queue row is still "queued"
         * - lead has not yet been handed to a salesperson
         */
        $query
            ->whereNull(
                'leads.representative_user_id'
            )
            ->whereExists(
                function ($subQuery) {

                    $subQuery
                        ->select(DB::raw(1))
                        ->from(
                            'lead_allocation_queue as laq'
                        )
                        ->whereColumn(
                            'laq.lead_id',
                            'leads.id'
                        )
                        ->where(
                            'laq.status',
                            'queued'
                        );
                }
            );

    } elseif (
        $allocationStatus === 'not_queued'
    ) {

        /*
         * Any lead which is NOT currently waiting
         * in the active allocation queue.
         */
        $query->whereNotExists(
            function ($subQuery) {

                $subQuery
                    ->select(DB::raw(1))
                    ->from(
                        'lead_allocation_queue as laq'
                    )
                    ->whereColumn(
                        'laq.lead_id',
                        'leads.id'
                    )
                    ->where(
                        'laq.status',
                        'queued'
                    );
            }
        );
    }
}

        // Service filtering - move to DB where possible
        if ($request->filled('service_ids')) {
            $serviceIds = is_array($request->service_ids) ? $request->service_ids : [$request->service_ids];
            // Build LIKE pattern for array search in JSON
            $query->where(function ($q) use ($serviceIds) {
                foreach ($serviceIds as $serviceId) {
                    // Normalize stored JSON (trim surrounding quotes and remove backslashes) then match the id
                    $pattern = '%"' . $serviceId . '"%';
                    $quoted = DB::getPdo()->quote($pattern);
                    $q->orWhereRaw("replace(trim(both '\"' from service_ids::text), E'\\\\', '') LIKE $quoted");
                }
            });
        }

        // Product filtering - move to DB where possible
        if ($request->filled('product_ids')) {
            $productIds = is_array($request->product_ids) ? $request->product_ids : [$request->product_ids];
            $query->where(function ($q) use ($productIds) {
                foreach ($productIds as $productId) {
                    // Normalize stored JSON (trim surrounding quotes and remove backslashes) then match the id
                    $pattern = '%"' . $productId . '"%';
                    $quoted = DB::getPdo()->quote($pattern);
                    $q->orWhereRaw("replace(trim(both '\"' from product_ids::text), E'\\\\', '') LIKE $quoted");
                }
            });
        }

        // Count tabs within the same authorized, filtered scope, before selecting a tab.
        $listFilter->apply($query, $request, $isSuperAdmin, $leadAiScoringSetting, false);
        $leadQueueCounts = [];
        foreach (['all', 'hot', 'queued', 'unassigned', 'no_followup'] as $queue) {
            if ($queue === 'queued' && !$isSuperAdmin) {
                $leadQueueCounts[$queue] = 0;
                continue;
            }
            $countQuery = clone $query;
            $listFilter->queue($countQuery, $queue, $leadAiScoringSetting);
            $leadQueueCounts[$queue] = $countQuery->count();
        }
        
        $listFilter->queue(
            $query,
            (string) $request->input('lead_queue', 'all'),
            $leadAiScoringSetting
        );

        /*
        |--------------------------------------------------------------------------
        | MSG91 - Select All Filtered Leads
        |--------------------------------------------------------------------------
        | Reuse the existing permission scope and applied filters.
        | Return IDs before pagination.
        */
        if ($request->boolean('msg91_select_filtered')) {
            abort_unless(
                app(\App\Services\WhatsApp\Msg91\Msg91CampaignAccess::class)
                    ->canCompose($currentUser),
                403
            );

            $ids = (clone $query)
                ->reorder()
                ->orderByDesc('leads.created_at')
                ->orderByDesc('leads.id')
                ->limit(5001)
                ->pluck('leads.id')
                ->map(fn ($id) => (string) $id)
                ->values();

            if ($ids->count() > 5000) {
                return response()->json([
                    'message' => 'More than 5,000 leads match your filters. Please narrow your selection.',
                ], 422);
            }

            return response()->json([
                'lead_ids' => $ids,
                'selected_count' => $ids->count(),
            ]);
        }

        // Normal paginated Leads page remains unchanged.
        $leads = $query
            ->orderBy('leads.created_at', 'desc')
            ->paginate($perPage);

        // Fetch supporting data (cached)
        $services = \Illuminate\Support\Facades\Cache::remember('active_services', 3600, function () {
            return Service::where('status', 1)
                ->whereRaw("NOT (LOWER(service) LIKE ? OR LOWER(service) LIKE ?)", ['%call not connected%', '%no requirement%'])
                ->select('id', 'service', 'status')
                ->get();
        });

        $dnpService = Service::whereRaw("LOWER(service) = ?", ['call not connected'])->first();
        if ($dnpService && !$services->contains('id', $dnpService->id)) {
            $services->push($dnpService);
        }

        $products = \Illuminate\Support\Facades\Cache::remember('active_products', 3600, function () {
            return Product::where('status', 1)
                ->whereRaw("NOT (LOWER(product) LIKE ? OR LOWER(product) LIKE ?)", ['%call not connected%', '%no requirement%'])
                ->select('id', 'product', 'status')
                ->get();
        });

        
        $statusOptions = LeadFollowup::statusLabels();

        if (in_array($filterRole, UserType::SALES_ROLES, true)) {
            $statusOptions = array_intersect_key(
                $statusOptions,
                array_flip($allowedStatusIds)
            );
        }

        $staff = $this->getUsersInHierarchy() ?: auth()->user();

        /*
|--------------------------------------------------------------------------
| Direct Transfer Representatives - Super Admin Only
|--------------------------------------------------------------------------
|
| Only active Sales users can own leads through this
| Super Admin direct-transfer control.
|
*/
$transferRepresentatives =
    collect();

if ($isSuperAdmin) {

    $transferRepresentatives =
        User::query()
            ->where(
                'status',
                1
            )
            ->whereHas(
                'userType',
                function ($query) {

                    $query->whereIn(
                        'user_type',
                        UserType::SALES_ROLES
                    );
                }
            )
            ->orderBy(
                'name'
            )
            ->get([
                'id',
                'name',
                'user_type_id',
            ]);
}

        // Optimize approved payments query - use select and distinct
        $leadsWithApprovedPayments = \App\Models\PaymentAuditTrail::where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->where('paid_amount', '>', 0)
            ->join('lead_followups', 'payment_audit_trail.lead_followup_id', '=', 'lead_followups.id')
            ->whereIn('lead_followups.status', [
                LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
            ])
            ->select('lead_followups.lead_id')
            ->distinct()
            ->pluck('lead_followups.lead_id')
            ->toArray();

        // Load latest followup for each lead (single query)
        $leadIds = $leads->pluck('id')->toArray();
        // Effective approved payments for manual repeat leads.
// Limited to the current page to avoid per-row queries.
$repeatEligiblePaymentLeadIds =
    \App\Models\PaymentAuditTrail::query()
        ->where(
            'payment_audit_trail.payment_status',
            \App\Models\PaymentAuditTrail::STATUS_APPROVED
        )
        ->where('payment_audit_trail.paid_amount', '>', 0)
        ->join(
            'lead_followups',
            'payment_audit_trail.lead_followup_id',
            '=',
            'lead_followups.id'
        )
        ->whereIn('lead_followups.lead_id', $leadIds)
        ->distinct()
        ->pluck('lead_followups.lead_id')
        ->map(fn ($id) => (string) $id)
        ->all();
        $latestFollowups = LeadFollowup::whereIn('lead_id', $leadIds)
            ->select('id', 'lead_id', 'status', 'next_followup_date')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->unique('lead_id')
            ->keyBy('lead_id');
        // Sales/Close Follow-up are workflow actions.  The list status must keep
        // showing the latest commercial/payment state for the lead.
        $displayedStatusFollowups = LeadFollowup::whereIn('lead_id', $leadIds)
            ->whereNotIn('status', LeadFollowup::FOLLOWUP_ONLY_STATUSES)
            ->select('id', 'lead_id', 'status')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->unique('lead_id')
            ->keyBy('lead_id');

            /*
|--------------------------------------------------------------------------
| Current Waiting Queue Count - Super Admin Only
|--------------------------------------------------------------------------
|
| Count only genuinely waiting leads:
| - active queue status = queued
| - no representative assigned yet
|
*/
$queuedLeadCount = 0;

if ($isSuperAdmin) {

    $queuedLeadCount =
        LeadAllocationQueue::query()
            ->where('status', 'queued')
            ->whereHas(
                'lead',
                function ($leadQuery) {

                    $leadQuery->whereNull(
                        'representative_user_id'
                    );
                }
            )
            ->count();
}

       return view(
        'admin.pages.leads.index-lead',
        compact(
            'leads',
            'services',
            'products',
            'statusOptions',
            'staff',
            'canFilterUnassignedLeads',
            'leadsWithApprovedPayments',
            'repeatEligiblePaymentLeadIds',
            'latestFollowups',
            'displayedStatusFollowups',
            'isSuperAdmin',
            'queuedLeadCount',
            'leadQueueCounts',
            'leadAiScoringSetting',
            'transferRepresentatives'
        )
    );
    }

    public function create(Request $request)
    {
        $products = Product::where('status', 1)->get();
        // Get staff based on logged-in user hierarchy
        $staff = $this->getUsersInHierarchy();
        $countries = app(\App\Services\MasterDataCacheService::class)->countries();
        $cities = collect();
        $outreachAssignment = null;
        $repeatLead = $this->resolveManualRepeatLead($request);
        $repeatClient = $repeatLead ? $repeatLead->client : null;
        $repeatClientId = $repeatClient ? $repeatClient->id : null;

        if ($request->filled('outreach_assignment')) {
            $outreachAssignment = KpiOutreachAssignment::with('pool')
                ->where('id', $request->input('outreach_assignment'))
                ->where('user_id', auth()->id())
                ->where('status', 'pending')
                ->first();
        }

        // C-014: the client directory is fetched on search (searchClients), not
        // preloaded. Only an already-selected client (repeat lead or old input
        // after a validation error) is rendered so the form can be restored.
        $preselectedClientIds = collect([old('client_id'), $repeatClientId])
            ->filter(fn ($id) => is_string($id) && Str::isUuid($id))
            ->unique()
            ->values();

        $existingClients = $preselectedClientIds->isEmpty()
            ? collect()
            : $this->applyClientDirectoryScope(Client::with('country'))
                ->where('status', 1)
                ->whereIn('id', $preselectedClientIds->all())
                ->orderBy('name')
                ->get(self::ADD_LEAD_CLIENT_COLUMNS);

        $selectedCountryId = old(
            'country_id',
            $repeatClient ? $repeatClient->country_id : null
        );

        if ($selectedCountryId) {
            $cities = City::where('country_id', $selectedCountryId)
                ->where('status', 1)
                ->get();
        }
        return view('admin.pages.leads.add-lead', compact('products', 'staff', 'countries', 'cities', 'existingClients', 'outreachAssignment', 'repeatLead', 'repeatClient', 'repeatClientId'));
    }

    private function resolveManualRepeatLead(Request $request): ?Lead
    {
        if (!$request->filled('repeat_from_lead')) {
            return null;
        }

        $lead = Lead::with(['client', 'leadFollowups'])
            ->find($request->input('repeat_from_lead'));

        if (!$lead || !$lead->client) {
            return null;
        }

        return $lead->canStartManualRepeatLead()
            ? $lead
            : null;
    }

    public function store(Request $request)
    {

        // Optional services: ignore empty select placeholders.
        $serviceIds = $request->input('service_ids', []);

        if (is_array($serviceIds)) {
            $request->merge([
                'service_ids' => array_values(array_filter(
                    $serviceIds,
                    static fn ($id) => $id !== null
                        && (!is_string($id) || trim($id) !== '')
                )),
            ]);
        }
        // Determine if we're using an existing client or creating a new one
        $usingExistingClient = $request->client_id && $request->client_id !== 'new';
        // Determine if product/service indicates "Call Not Connected" and make travel fields optional in that case
        $isCallNotConnected = false;
        try {
            // Check products and services for "Call Not Connected"
            // Prefer checking provided product_ids (array) first, then fallback to single product_id
            if ($request->filled('product_ids')) {
                $pids = is_array($request->product_ids) ? $request->product_ids : json_decode($request->product_ids, true);
                if (is_array($pids) && count($pids) > 0) {
                    $exists = Product::whereIn('id', $pids)
                        ->where(function ($q) {
                            $q->whereRaw('LOWER(product) LIKE ?', ['%call not connected%'])
                                ->orWhereRaw('LOWER(product) LIKE ?', ['%no requirement%']);
                        })->exists();
                    if ($exists) $isCallNotConnected = true;
                }
            }

            // no longer check single product_id; product selection should come via product_ids only

            // Also check selected services (service can be named "Call Not Connected")
            if (!$isCallNotConnected && $request->filled('service_ids')) {
                $serviceIds = is_array($request->service_ids) ? $request->service_ids : json_decode($request->service_ids, true);
                if (is_array($serviceIds) && count($serviceIds) > 0) {
                    $exists = Service::whereIn('id', $serviceIds)
                        ->where(function ($q) {
                            $q->whereRaw('LOWER(service) LIKE ?', ['%call not connected%'])
                                ->orWhereRaw('LOWER(service) LIKE ?', ['%no requirement%']);
                        })->exists();
                    if ($exists) $isCallNotConnected = true;
                }
            }
        } catch (\Exception $e) {
            // If any error occurs, default to normal validation (do nothing special)
            Log::warning('Error checking Call Not Connected flag: ' . $e->getMessage());
        }
        // Common validation rules for both cases
        $commonRules = [
            'number_of_passengers' => ($isCallNotConnected ? 'nullable|integer|min:1|max:100' : 'required|integer|min:1|max:100'),
            'occasion' => ['nullable', 'string', 'max:255'],

            // Trips Validation
            'trips' => ($isCallNotConnected ? 'nullable|array' : 'required|array|min:1'),
            'trips.*.from_date' => ($isCallNotConnected ? 'nullable|date_format:Y-m-d H:i' : 'required|date_format:Y-m-d H:i'),
            'trips.*.to_date' => ($isCallNotConnected ? 'nullable|date_format:Y-m-d H:i' : 'required|date_format:Y-m-d H:i|after_or_equal:trips.*.from_date'),
            'trips.*.from_place' => ($isCallNotConnected ? ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z\s\-\.]+$/'] : ['required', 'string', 'max:255', 'regex:/^[A-Za-z\s\-\.]+$/']),
            'trips.*.to_place' => ($isCallNotConnected ? ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z\s\-\.]+$/'] : ['required', 'string', 'max:255', 'regex:/^[A-Za-z\s\-\.]+$/']),

            // Address: require at least one letter and allow only letters, numbers and spaces
            'address' => ['nullable', 'string', 'max:500', 'regex:/^(?=.*[A-Za-z])[A-Za-z0-9\\s]+$/'],

            'product_ids' => 'required|array',
            'product_ids.*' => 'exists:products,id',

            // Service Validation
            'service_ids' => 'nullable|array',
            'service_ids.*' => 'exists:services,id',

            // Follow-up Validation
            // next follow-up must be present and not in the past (optional for cancelled leads)
            'next_follow_up' => ['nullable', 'date_format:Y-m-d H:i', function ($attr, $value, $fail) use ($request) {
                // Skip validation if lead is cancelled and no follow-up date provided
                if ($request->status == 2 && empty($value)) {
                    return;
                }

                try {
                    $dt = Carbon::createFromFormat('Y-m-d H:i', $value);
                    if ($dt->lt(Carbon::now())) {
                        $fail('Next follow-up date must be present or a future date.');
                    }
                } catch (\Exception $e) {
                    $fail('Invalid date format for next follow-up.');
                }
            }],
            'representative_user_id' => 'nullable|uuid|exists:users,id',
            // Call Notes: require at least one letter and allow only letters, numbers and spaces
            'requirement_description' => ['nullable', 'string', 'max:1000'],
            // Status validation
            'status' => 'required|integer|in:0,2', // 0=Initiated, 2=Cancelled
            'outreach_assignment' => 'nullable|uuid|exists:kpi_outreach_assignments,id',
            'repeat_from_lead' => 'nullable|uuid|exists:leads,id',
        ];

        // Client-specific validation rules
        $clientRules = [
            // Name: only alphabetic characters and spaces
            'name' => ['required', 'string', 'max:255'],

            // Email: optional but if present must be a valid email
            'email' => ['nullable', 'email:rfc,dns', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'gst_number' => ['nullable', 'string', 'max:255'],

            // Phone numbers: digits only (5-20)
            'contact_number' => ['required', 'string', 'regex:/^[0-9]{5,20}$/'],
            'alternate_number' => ['nullable', 'string', 'regex:/^[0-9]{5,20}$/'],

            // Country codes (e.g. +1, +91)
            'contact_country_code' => ['required', 'string', 'max:5', 'regex:/^\+\d{1,4}$/'],
            'whatsapp_country_code' => ['nullable', 'string', 'max:5', 'regex:/^\+\d{1,4}$/'],

            'country_id' => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    if (!Str::isUuid($value)) {
                        $fail('The ' . $attribute . ' must be a valid UUID.');
                    }
                },
                Rule::exists('countries', 'id')
            ],


            'city' => ['nullable', 'string', 'max:100'],
            'date_of_birth' => [
                'nullable',
                'date',
                'before_or_equal:today',
                function ($attribute, $value, $fail) {
                    $birthDate = \Carbon\Carbon::parse($value);
                    $age = $birthDate->diffInYears(\Carbon\Carbon::now());
                    if ($birthDate->isFuture()) {
                        $fail('Date cannot be in future');
                    }
                }
            ],
            'description' => ['nullable', 'string', 'max:1000'],
        ];

        // Merge rules based on whether we're using an existing client
        // For existing clients, we still need client validation rules because user can edit them
        $validationRules = $usingExistingClient
            ? array_merge(['client_id' => 'required|uuid|exists:clients,id'], $clientRules, $commonRules)
            : array_merge($clientRules, $commonRules);

        $validator = Validator::make($request->all(), $validationRules, [
            'trips.required' => 'At least one trip segment is required.',
            'trips.*.from_date.required' => 'The departure date is required for all trip segments.',
            'trips.*.from_date.date_format' => 'The departure date must be a valid date and time format.',
            'trips.*.to_date.required' => 'The arrival date is required for all trip segments.',
            'trips.*.to_date.date_format' => 'The arrival date must be a valid date and time format.',
            'trips.*.to_date.after_or_equal' => 'The arrival date must be after or equal to the departure date.',
            'trips.*.from_place.required' => 'The departure location is required for all trip segments.',
            'trips.*.from_place.regex' => 'From Place should contain only letters, spaces, hyphens or dots.',
            'trips.*.to_place.required' => 'The arrival location is required for all trip segments.',
            'trips.*.to_place.regex' => 'To Place should contain only letters, spaces, hyphens or dots.',
            'service_ids.required' => 'At least one service must be selected.',
            'product_ids.required' => 'At least one product must be selected.',
            //'product_ids.*.exists' => 'One or more selected products are invalid.',
            'email.unique' => 'This email is already associated with another client.',
            'contact_country_code.required' => 'Country code is required',
            'contact_country_code.max' => 'Country code cannot exceed 5 characters',
            'contact_country_code.regex' => 'Country code must be in format +XXX',
            'whatsapp_country_code.max' => 'WhatsApp country code cannot exceed 5 characters',
            'whatsapp_country_code.regex' => 'WhatsApp country code must be in format +XXX',
            'next_follow_up.required' => 'The next follow-up date is required.',
            'next_follow_up.date_format' => 'Next follow-up must be in format YYYY-MM-DD HH:MM',
            'status.required' => 'Status is required.',
            'status.in' => 'Please select a valid status (Initiated or Cancelled).',

            // New client-specific messages
            'name.required' => 'Full Name is required',
            //'name.regex' => 'Full Name should contain only letters and spaces.',
            'name.max' => 'Full Name cannot exceed 255 characters.',

            'email.email' => 'Please enter a valid email address (e.g., example@domain.com).',
            // 'email.unique' => 'This email is already associated with another client.',
            'email.max' => 'Email cannot exceed 255 characters.',

            'contact_number.required' => 'Phone number is required.',
            'contact_number.regex' => 'Phone number must contain only digits and be 5 to 20 characters long.',

            'alternate_number.regex' => 'Alternate phone number must contain only digits and be 5 to 20 characters long.',

            'address.regex' => 'Address must contain letters and may only include letters, numbers and spaces',
            'address.max' => 'Address cannot exceed 500 characters.',
            // 'requirement_description.regex' => 'Call Notes must contain at least one letter and may only include letters, numbers and spaces',
            'requirement_description.max' => 'Call Notes cannot exceed 1000 characters',
            // 'description.regex' => 'Description should be alphanumeric and can include basic punctuation. Special characters only are not allowed.',
            'date_of_birth.date' => 'Please enter a valid date',
            'date_of_birth.before_or_equal' => 'Date of birth cannot be in the future',

        ]);

        if ($validator->fails()) {
        return back()
            ->withErrors($validator)
            ->withInput();
            }

            $matchedClients = $this->findClientsByPhone(
                $request->contact_country_code,
                $request->contact_number
            );

            if ($matchedClients->count() > 1 && !$usingExistingClient) {
                return back()
                    ->withInput()
                    ->withErrors([
                        'contact_number' =>
                            'Multiple clients match this phone number. Select the intended existing client before creating the lead.',
                    ]);
            }

            $matchedClient = $usingExistingClient
                ? $matchedClients->firstWhere('id', $request->client_id)
                : $matchedClients->first();
            if ($matchedClient) {
                $this->abortUnlessCanAccessClient($matchedClient);
            }

            if ($matchedClient && $request->filled('client_id')
                && $request->client_id !== 'new'
                && (string) $request->client_id !== (string) $matchedClient->id
            ) {
                return back()
                    ->withInput()
                    ->withErrors([
                        'client_id' =>
                            'The selected client does not match the entered phone number.',
                    ]);
            }

/*
|--------------------------------------------------------------------------
| Check existing active lead
|--------------------------------------------------------------------------
|
| This check only prevents duplicate active leads.
| It does NOT change manual representative selection or allocation.
|
*/
try {

    $activeLeadService = app(ActiveLeadService::class);
    $manualRepeatLead = $this->resolveManualRepeatLead($request);
    $excludedActiveLeadIds = (
        $manualRepeatLead
        && (string) $manualRepeatLead->client_id === (string) $request->client_id
    )
        ? [$manualRepeatLead->id]
        : [];

    $fullPhone =
        $request->contact_country_code .
        '-' .
        $request->contact_number;

    $existingActiveLead =
        $activeLeadService->findByPhone(
            $fullPhone,
            $excludedActiveLeadIds
        );

    if ($existingActiveLead) {

        return back()
            ->withInput()
            ->with(
                'error',
                'An active lead already exists for this customer. Please open the existing lead instead of creating a duplicate.'
            )
            ->with(
                'existing_lead_id',
                $existingActiveLead->id
            );
    }

        } catch (\Throwable $e) {

            Log::error(
                'Active duplicate lead check failed',
                [
                    'phone' => $request->contact_number,
                    'error' => $e->getMessage(),
                ]
            );

            return back()
                ->withInput()
                ->with(
                    'error',
                    'We could not verify whether this customer already has an active lead. Please try again.'
                );
        }

        DB::beginTransaction();

        try {
            // Handle client creation/selection
           $client = null;

            if ($matchedClient) {
                // Reuse existing client without changing its profile.
                $client = Client::whereKey($matchedClient->id)
                    ->lockForUpdate()
                    ->firstOrFail();

            } elseif ($usingExistingClient) {
                $this->abortUnlessCanAccessClient(Client::findOrFail($request->client_id));
                // Explicitly selected client. Do not silently overwrite profile.
                $client = Client::whereKey($request->client_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $submittedPhone = preg_replace(
                    '/\D+/',
                    '',
                    $request->contact_country_code . $request->contact_number
                );

                $savedPhone = preg_replace(
                    '/\D+/',
                    '',
                    (string) $client->contact_number
                );

                if ($submittedPhone !== $savedPhone) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'contact_number' =>
                            'The phone number does not match the selected client.',
                    ]);
                }

            } else {
                $strContactNumber =
                    $request->contact_country_code
                    . '-'
                    . $request->contact_number;

                $strAlternateNumber = $request->filled('alternate_number')
                    ? $request->whatsapp_country_code
                        . '-'
                        . $request->alternate_number
                    : null;

                $client = Client::create([
                    'id' => Str::uuid(),
                    'name' => $request->name,
                    'company_name' => $request->company_name,
                    'gst_number' => $request->gst_number,
                    'email' => $request->email,
                    'contact_number' => $strContactNumber,
                    'alternate_number' => $strAlternateNumber,
                    'date_of_birth' => $request->date_of_birth,
                    'city_id' => $this->resolveCityId($request->input('country_id'), $request->input('city')),
                    'country_id' => $request->country_id,
                    'address' => $request->address,
                    'description' => $request->description,
                    'status' => 1,
                    'created_by' => auth()->id(),
                ]);
            }

            // Create enquiry
            // Use only product_ids (array) and never save product_id
            $leadProductIds = null;
            if ($request->filled('product_ids')) {
                $leadProductIds = is_array($request->product_ids) ? $request->product_ids : json_decode($request->product_ids, true);
                $leadProductIds = is_array($leadProductIds) ? array_values($leadProductIds) : null;
            }

            $manualRepresentativeId = $request->input('representative_user_id');

            $enquiry = Lead::create([
                'id' => Str::uuid(),
                'client_id' => $client->id,
                'representative_user_id' => $manualRepresentativeId,
                // 'product_ids' => !empty($leadProductIds) ? json_encode($leadProductIds) : null,
                // 'service_ids' => json_encode($request->service_ids),
                'product_ids' => !empty($leadProductIds)
                ? array_values($leadProductIds)
                : null,

                'service_ids' => !empty($serviceIds)
                ? array_values($serviceIds)
                : null,
                'number_of_passengers' => $request->number_of_passengers,
                'description' => $request->requirement_description,
                'occasion' => $request->occasion,
            ]);

            if (empty($manualRepresentativeId)) {
                app(LeadAllocationService::class)->queueLead($enquiry, 'new_lead');
            }

            // Create trip segments if provided (may be omitted for Call Not Connected)
            if (!empty($request->trips) && is_array($request->trips)) {
                foreach ($request->trips as $trip) {
                    // skip empty trip rows
                    if (empty(array_filter($trip))) continue;

                    LeadRide::create([
                        'id' => Str::uuid(),
                        'lead_id' => $enquiry->id,
                        'from_date' => $trip['from_date'] ?? null,
                        'to_date' => $trip['to_date'] ?? null,
                        'from_place' => $trip['from_place'] ?? null,
                        'to_place' => $trip['to_place'] ?? null,
                    ]);
                }
            }

            // Determine follow-up note based on status — prefer requirement_description when present
            $followupNote = trim((string)($request->requirement_description ?? '')) !== ''
                ? $request->requirement_description
                : ($request->status == 2 ? 'Lead cancelled during creation' : 'Initial lead created');

        $followupStatus =
    (int) $request->status;

$nextFollowupDate =
    LeadFollowup::hiddenFromTodayFollowups(
        $followupStatus
    )
        ? null
        : $request->next_follow_up;

if (
    !LeadFollowup::hiddenFromTodayFollowups($followupStatus)
    && empty($nextFollowupDate)
    && !empty($manualRepresentativeId)
) {
    $nextFollowupDate = now();
}


$leadFollowUp = LeadFollowUp::create([
    'id' =>
        Str::uuid(),

    'lead_id' =>
        $enquiry->id,

    'next_followup_date' =>
        $nextFollowupDate,

    'followup_note' =>
        $followupNote,

    'followed_by' =>
        auth()->id(),

    'status' =>
        $followupStatus,
]);

            if ($request->filled('outreach_assignment')) {
                $assignment = KpiOutreachAssignment::query()
                    ->where('id', $request->input('outreach_assignment'))
                    ->where('user_id', auth()->id())
                    ->where('status', 'pending')
                    ->firstOrFail();

                app(KpiOutreachService::class)->completeWithLead(
                    $assignment,
                    $request->user(),
                    $enquiry
                );
            }

            DB::commit();

            $statusMessage = $request->status == 2 ? 'Lead cancelled and' : 'Lead created successfully.';
            $clientMessage = $usingExistingClient ? 'Client information has been updated.' : 'New client has been created.';

            if ($request->filled('outreach_assignment')) {
                return redirect()
                    ->route('admin.kpi.outreach.index')
                    ->with('success', $statusMessage . ' ' . $clientMessage . ' KPI outreach action completed.');
            }

            return redirect()
                ->route('admin.clients.create')
                ->with('success', $statusMessage . ' ' . $clientMessage);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating lead: ' . $e->getMessage());
            Log::error($e->getTraceAsString());

            return back()
                ->withInput()
                ->with('error', 'Error creating lead: ' . $e->getMessage());
        }
    }
    public function getCitiesByCountry($countryId)
    {
        try {
            if (is_null($countryId) || $countryId === '' || $countryId === 'null') {
                return response()->json([]);
            }
            $cities = City::where('country_id', $countryId)
                ->where('status', 1)
                ->select('id', 'name')
                ->get();

            return response()->json($cities);
        } catch (\Exception $e) {
            Log::error("Error fetching cities: " . $e->getMessage());
            return response()->json(['error' => 'Server error'], 500);
        }
    }

    public function edit(Client $client)
    {
        // Fetch only the latest lead and its ride segments (avoid loading all leads)
        $latestLead = $client->leads()->with('rideSegments')->latest('created_at')->first();

        // Load reference data with minimal columns where possible
        $services = Service::where('status', 1)->select('id', 'service')->get();
        $products = Product::where('status', 1)->select('id', 'product')->get();

        // Staff (may be scoped by hierarchy inside helper)
        $staff = $this->getUsersInHierarchy();

        $countries = Country::where('status', 1)->select('id', 'name')->get();

        // Get cities for the client's country (only if needed)
        $cities = collect();
        if ($client->country_id) {
            $cities = City::where('country_id', $client->country_id)
                ->where('status', 1)
                ->select('id', 'name')
                ->get();
        }

        // Latest follow-up for this lead (single query)
        $followups = null;
        if ($latestLead) {
            $followups = $latestLead->leadFollowups()->latest('next_followup_date')->first();
        }

        // Prepare trips for the edit view. Prefer old input if available (validation redirect)
        if (old('trips')) {
            $trips = old('trips');
        } elseif ($latestLead && $latestLead->rideSegments && $latestLead->rideSegments->isNotEmpty()) {
            $trips = $latestLead->rideSegments->map(function ($seg) {
                return [
                    'id' => $seg->id ?? '',
                    'from_date' => $seg->from_date ?? '',
                    'to_date' => $seg->to_date ?? '',
                    'from_place' => $seg->from_place ?? '',
                    'to_place' => $seg->to_place ?? '',
                ];
            })->toArray();
        } else {
            // No existing ride segments. Detect "Call Not Connected" from the lead's service_ids
            $isCallNotConnected = false;
            if ($latestLead && !empty($latestLead->service_ids)) {
                try {
                    $serviceIds = is_string($latestLead->service_ids) ? json_decode($latestLead->service_ids, true) : $latestLead->service_ids;
                    if (is_array($serviceIds) && count($serviceIds) > 0) {
                        // Check in-memory using the loaded $services collection to avoid an extra DB query
                        $serviceNames = $services->whereIn('id', $serviceIds)->pluck('service')->map(fn($s) => strtolower($s))->toArray();
                        $isCallNotConnected = in_array('call not connected', $serviceNames, true);
                    }
                } catch (\Exception $e) {
                    Log::warning('Error detecting Call Not Connected in edit: ' . $e->getMessage());
                }
            }

            $trips = [[
                'id' => '',
                'from_date' => '',
                'to_date' => '',
                'from_place' => '',
                'to_place' => '',
            ]];
        }

        return view('admin.pages.leads.edit-lead', compact(
            'client',
            'products',
            'services',
            'staff',
            'followups',
            'countries',
            'cities',
            'latestLead',
            'trips'
        ));
    }

    // public function update(Request $request, Client $client)
    // {
    //     // Detect Call Not Connected similarly to store()
    //     $isCallNotConnected = false;
    //     try {
    //         // product selection should come via product_ids only
    //         if ($request->filled('product_ids')) {
    //             $pids = is_array($request->product_ids) ? $request->product_ids : json_decode($request->product_ids, true);
    //             if (is_array($pids) && count($pids) > 0) {
    //                 $exists = Product::whereIn('id', $pids)
    //                     ->where(function($q) {
    //                         $q->whereRaw('LOWER(product) LIKE ?', ['%call not connected%'])
    //                           ->orWhereRaw('LOWER(product) LIKE ?', ['%no requirement%']);
    //                     })->exists();
    //                 if ($exists) $isCallNotConnected = true;
    //             }
    //         }

    //         if (!$isCallNotConnected && $request->filled('service_ids')) {
    //             $serviceIds = is_array($request->service_ids) ? $request->service_ids : json_decode($request->service_ids, true);
    //             if (is_array($serviceIds) && count($serviceIds) > 0) {
    //                 $exists = Service::whereIn('id', $serviceIds)
    //                     ->where(function($q) {
    //                         $q->whereRaw('LOWER(service) LIKE ?', ['%call not connected%'])
    //                           ->orWhereRaw('LOWER(service) LIKE ?', ['%no requirement%']);
    //                     })->exists();
    //                 if ($exists) $isCallNotConnected = true;
    //             }
    //         }
    //     } catch (\Exception $e) {
    //         Log::warning('Error checking Call Not Connected flag in update: ' . $e->getMessage());
    //     }

    //     $validator = Validator::make($request->all(), [
    //         'name' => 'required|string|max:255',
    //         'email' => [
    //             'nullable',
    //             'email',
    //             'max:255',
    //             //'email:rfc,dns'
    //            // Rule::unique('clients', 'email')->ignore($client->id),
    //         ],
    //         'contact_number' => 'required|numeric|digits_between:5,20',
    //         'alternate_number' => 'nullable|numeric|digits_between:5,20',
    //         'contact_country_code' => 'required|string|max:5|regex:/^\+\d{1,4}$/',
    //         'whatsapp_country_code' => 'nullable|string|max:5|regex:/^\+\d{1,4}$/',
    //         'country_id' => [
    //             'nullable',
    //             Rule::exists('countries', 'id')->where(function ($query) {
    //                 $query->where('status', 1);
    //             }),
    //         ],
    //         // Require at least one letter and allow only letters, numbers and spaces
    //         'address' => ['nullable', 'string', 'max:500'],
    //         'city' => 'nullable|string|max:100',
    //         'date_of_birth' => [
    //             'nullable',
    //             'date',
    //             'before_or_equal:today',
    //             function ($attribute, $value, $fail) {
    //                 $birthDate = \Carbon\Carbon::parse($value);
    //                 $age = $birthDate->diffInYears(\Carbon\Carbon::now());
    //                 if ($birthDate->isFuture()) {
    //                     $fail('Date cannot be in future');
    //                 }
    //             }
    //         ],

    //         // Travel Details Validation
    //         'number_of_passengers' => ($isCallNotConnected ? 'nullable|integer|min:1|max:100' : 'required|integer|min:1|max:100'),
    //         'occasion' => 'nullable|string|max:255',

    //         // Trips Validation
    //         'trips' => ($isCallNotConnected ? 'nullable|array' : 'required|array|min:1'),
    //         'trips.*.from_date' => ($isCallNotConnected ? 'nullable|date_format:Y-m-d H:i|after_or_equal:today' : 'required|date_format:Y-m-d H:i|after_or_equal:today'),
    //         'trips.*.to_date' => ($isCallNotConnected ? 'nullable|date_format:Y-m-d H:i|after_or_equal:trips.*.from_date' : 'required|date_format:Y-m-d H:i|after_or_equal:trips.*.from_date'),
    //         'trips.*.from_place' => ($isCallNotConnected ? 'nullable|string|max:255|regex:/^[A-Za-z ]+$/' : 'required|string|max:255|regex:/^[A-Za-z ]+$/'),
    //         'trips.*.to_place' => ($isCallNotConnected ? 'nullable|string|max:255|regex:/^[A-Za-z ]+$/' : 'required|string|max:255|regex:/^[A-Za-z ]+$/'),

    //         'product_ids' => 'required|array',
    //         'product_ids.*' => 'exists:products,id',

    //         // Service Validation
    //         'service_ids' => 'nullable|array',
    //         'service_ids.*' => 'exists:services,id',

    //         // Follow-up Validation
    //         'next_followup_date' => 'nullable|date_format:Y-m-d H:i',
    //         'representative_user_id' => 'required|uuid|exists:users,id',
    //         'requirement_description' => 'nullable|string',
    //         'date_of_birth.date' => 'Please enter a valid date',
    //         'date_of_birth.before_or_equal' => 'Date of birth cannot be in the future',

    //     ], [
    //         //'name.regex' => 'Full Name should contain only letters and spaces.',
    //        // 'occasion.regex' => 'Occasion should contain only letters and spaces.',
    //         'trips.required' => 'At least one trip segment is required.',
    //         'trips.*.from_date.required' => 'The departure date is required for all trip segments.',
    //         'trips.*.from_date.date_format' => 'The departure date must be a valid date and time format.',
    //         'trips.*.to_date.required' => 'The arrival date is required for all trip segments.',
    //         'trips.*.to_date.date_format' => 'The arrival date must be a valid date and time format.',
    //         'trips.*.to_date.after_or_equal' => 'The arrival date must be after or equal to the departure date.',
    //         'trips.*.from_place.required' => 'The departure location is required for all trip segments.',
    //         'trips.*.to_place.required' => 'The arrival location is required for all trip segments.',
    //         'trips.*.from_place.regex' => 'From Place should contain only letters and spaces.',
    //         'trips.*.to_place.regex' => 'To Place should contain only letters and spaces.',
    //         'service_ids.required' => 'At least one service must be selected.',
    //         'product_ids.required' => 'At least one product must be selected.',
    //        // 'product_ids.*.exists' => 'One or more selected products are invalid.',
    //         'representative_user_id.required' => 'A staff representative is required.',
    //         'contact_number.required' => 'Primary contact number is required',
    //         'contact_number.numeric' => 'Primary contact must contain only numbers',
    //         'contact_number.digits_between' => 'Primary contact must be 5-20 digits long',
    //         'alternate_number.numeric' => 'Alternate contact must contain only numbers',
    //         'alternate_number.digits_between' => 'Alternate contact must be 5-20 digits long',
    //         'contact_country_code.required' => 'Primary country code is required',
    //         'contact_country_code.max' => 'Primary country code cannot exceed 5 characters',
    //         'contact_country_code.regex' => 'Primary country code must be in format +XXX (e.g. +91)',
    //         'whatsapp_country_code.max' => 'WhatsApp country code cannot exceed 5 characters',
    //         'whatsapp_country_code.regex' => 'WhatsApp country code must be in format +XXX (e.g. +91)',
    //         'address.regex' => 'Address must contain letters and may only include letters, numbers and spaces',
    //     ]);
    //     if ($validator->fails()) {

    //         return back()->withErrors($validator)->withInput();
    //     }
    //     DB::beginTransaction();

    //     try {
    //         // Update client
    //         $strContactNumber = $request->contact_country_code . '-' . $request->contact_number;
    //         $strAlternateNumber = $request->alternate_number
    //             ? $request->whatsapp_country_code . '-' . $request->alternate_number : null;
    //         $client->update([
    //             'name' => $request->name,
    //             'email' => $request->email,
    //             'contact_number' => $strContactNumber,
    //             'alternate_number' => $strAlternateNumber,
    //             'date_of_birth' => $request->date_of_birth,
    //             'city_id' => $request->city ?: null,
    //             'country_id' => $request->country_id ?: null,
    //             'address' => $request->address,
    //             'description' => $request->description,
    //             'status' => $request->status ?? 1,
    //         ]);
    //         // Get or create the latest enquiry
    //         $enquiry = $client->leads()->latest()->first();

    //         if (!$enquiry) {
    //             $enquiry = new Lead([
    //                 'id' => Str::uuid(),
    //                 'client_id' => $client->id,
    //             ]);
    //         }

    //         // Update enquiry
    //         // Expect product_ids array only (no single product_id fallback)
    //         $leadProductIds = null;
    //         if ($request->filled('product_ids')) {
    //             $leadProductIds = is_array($request->product_ids) ? $request->product_ids : json_decode($request->product_ids, true);
    //             $leadProductIds = is_array($leadProductIds) ? array_values($leadProductIds) : null;
    //         }

    //         $enquiry->fill([
    //             'representative_user_id' => $request->representative_user_id,
    //             // Use product_ids JSON array only.
    //             'product_ids' => !empty($leadProductIds) ? json_encode($leadProductIds) : null,
    //             'service_ids' => json_encode($request->service_ids),
    //             'number_of_passengers' => $request->number_of_passengers,
    //             'description' => $request->requirement_description,
    //             'occasion' => $request->occasion,
    //         ])->save();

    //         if (trim((string)($request->requirement_description ?? '')) !== '') {
    //             try {
    //                 $firstFollowup = LeadFollowUp::where('lead_id', $enquiry->id)
    //                     ->orderBy('created_at', 'asc')
    //                     ->first();

    //                 if ($firstFollowup) {
    //                     $firstFollowup->update([
    //                         'followup_note' => $request->requirement_description,
    //                     ]);
    //                 } else {
    //                     Log::info('No existing LeadFollowUp found for lead ' . $enquiry->id . ' — skipping followup note sync as creation is disabled.');
    //                 }
    //             } catch (\Exception $e) {
    //                 Log::error('Error syncing call note to first followup: ' . $e->getMessage());
    //             }
    //         }

    //         // Sync trip segments
    //         $existingTripIds = $enquiry->rideSegments->pluck('id')->toArray();
    //         $updatedTripIds = [];

    //         // If trips are missing or empty and Call Not Connected, remove all existing trip segments
    //         if (empty($request->trips) || !is_array($request->trips)) {
    //             // Delete all existing segments if any
    //             if (!empty($existingTripIds)) {
    //                 LeadRide::whereIn('id', $existingTripIds)->delete();
    //             }
    //         } else {
    //             foreach ($request->trips as $tripData) {
    //                 // Skip entirely empty rows
    //                 if (empty(array_filter($tripData))) continue;

    //                 // If no ID is provided or it's empty, create a new segment
    //                 if (empty($tripData['id'])) {
    //                     $tripId = Str::uuid();
    //                     $tripSegment = new LeadRide([
    //                         'id' => $tripId,
    //                         'lead_id' => $enquiry->id,
    //                         'from_date' => $tripData['from_date'] ?? null,
    //                         'to_date' => $tripData['to_date'] ?? null,
    //                         'from_place' => $tripData['from_place'] ?? null,
    //                         'to_place' => $tripData['to_place'] ?? null,
    //                     ]);
    //                     $tripSegment->save();
    //                 } else {
    //                     // Update existing segment
    //                     $tripSegment = LeadRide::updateOrCreate(
    //                         ['id' => $tripData['id']],
    //                         [
    //                             'lead_id' => $enquiry->id,
    //                             'from_date' => $tripData['from_date'] ?? null,
    //                             'to_date' => $tripData['to_date'] ?? null,
    //                             'from_place' => $tripData['from_place'] ?? null,
    //                             'to_place' => $tripData['to_place'] ?? null,
    //                         ]
    //                     );
    //                 }

    //                 $updatedTripIds[] = $tripSegment->id;
    //             }

    //             // Delete removed trip segments
    //             $tripsToDelete = array_diff($existingTripIds, $updatedTripIds);
    //             if (!empty($tripsToDelete)) {
    //                 LeadRide::whereIn('id', $tripsToDelete)->delete();
    //             }
    //         }
    //         // Persist next follow-up date if provided in the form. Support both
    //         // `next_followup_date` and legacy `next_follow_up` input names.
    //         $nextFollowupInput = $request->input('next_followup_date', $request->input('next_follow_up', null));
    //         if (!empty($nextFollowupInput)) {
    //             // Normalize various possible input formats (e.g. 'Y-m-d\TH:i' from datetime-local
    //             // or 'Y-m-d H:i' from text inputs) into a DB-friendly format using Carbon.
    //             $normalized = null;
    //             try {
    //                 if (strpos($nextFollowupInput, 'T') !== false) {
    //                     $dt = Carbon::createFromFormat('Y-m-d\TH:i', $nextFollowupInput);
    //                 } else {
    //                     $dt = Carbon::createFromFormat('Y-m-d H:i', $nextFollowupInput);
    //                 }
    //                 $normalized = $dt->format('Y-m-d H:i');
    //             } catch (\Exception $e) {
    //                 try {
    //                     // Last resort: let Carbon attempt to parse and reformat
    //                     $dt = Carbon::parse($nextFollowupInput);
    //                     $normalized = $dt->format('Y-m-d H:i');
    //                 } catch (\Exception $e2) {
    //                     Log::warning('Unable to parse next_followup input: ' . $nextFollowupInput);
    //                     $normalized = $nextFollowupInput; // save raw as fallback
    //                 }
    //             }

    //             try {
    //                 $existingFollowup = LeadFollowUp::where('lead_id', $enquiry->id)->latest()->first();
    //                 if ($existingFollowup) {
    //                     $existingFollowup->update(['next_followup_date' => $normalized]);
    //                 } else {
    //                     Log::info('No existing LeadFollowUp found for lead ' . $enquiry->id . ' — skipping create as requested.');
    //                 }
    //             } catch (\Exception $e) {
    //                 Log::error('Error updating lead followup from edit: ' . $e->getMessage());
    //             }
    //         }

    //         // Persist status if provided in the form (update latest followup status)
    //         $statusInput = $request->input('status', null);
    //         if (!is_null($statusInput)) {
    //             try {
    //                 $existingFollowup = LeadFollowUp::where('lead_id', $enquiry->id)->latest()->first();
    //                 if ($existingFollowup) {
    //                     $existingFollowup->update(['status' => (int) $statusInput]);
    //                 } else {
    //                     Log::info('No existing LeadFollowUp found for lead ' . $enquiry->id . ' — skipping status update.');
    //                 }
    //             } catch (\Exception $e) {
    //                 Log::error('Error updating lead followup status from edit: ' . $e->getMessage());
    //             }
    //         }
    //         DB::commit();
    //         return redirect()->route('admin.clients.edit', $client)->with('success', 'Lead updated successfully.');
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         return back()->withInput()->with('error', 'Error updating client: ' . $e->getMessage());
    //     }
    // }
  public function destroy(Client $client)
{
    $this->abortUnlessCanAccessClient($client);

    if (!auth()->check() || !auth()->user()->isSuperAdmin()) {
        abort(403, 'Only Super Admin can delete.');
    }

    try {
        $client->update(['status' => 0]);

        return response()->json([
            'success' => true,
            'message' => 'Client Deleted successfully'
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'message' => 'Failed to delete client'
        ], 500);
    }
}
    public function view(Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        // Remove the UUID check since we're using route model binding
        $client->load(['leads.rideSegments', 'leads.representative']);

        // Get all leads with their services
        $leads = $client->leads->map(function ($enquiry) {
            $serviceIds = $this->normalizeIdList($enquiry->service_ids);
            $enquiry->services = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
            return $enquiry;
        });
        $latestLead = $client->leads->sortByDesc('created_at')->first();
        if ($latestLead) {
            $latestLead->load([
                'pendingTransfers.fromUser',
                'pendingTransfers.toUser',
                'pendingTransfers.requestedBy',
            ]);
        }
        $clientInfo = [
            'name' => $client->name ?? 'N/A',
            'email' => $client->email ?? 'N/A',
            'phone' => $client->contact_number ?? 'N/A',
            'services' => 'N/A',
            'products' => 'N/A',
            'trip_from' => 'N/A',
            'trip_to' => 'N/A',
            'passengers' => 'N/A',
            'occasion' => 'N/A',
        ];
        $followups = collect();
        $latestFollowup = null;
        $selectedServices = collect();
        $selectedExtraServices = collect();
        $totalServiceAmount = 0;
        $totalExtraServiceAmount = 0;
        $totalAmount = 0;
        $isStoredAmount = false;
        $services = Service::all();

        if ($latestLead) {
            $leadFollowupData = $this->buildLeadFollowupViewData($latestLead);

            $clientInfo = $leadFollowupData['clientInfo'];
            $followups = $leadFollowupData['followups'];
            $latestFollowup = $leadFollowupData['latestFollowup'];
            $services = $leadFollowupData['services'];
            $selectedServices = $leadFollowupData['selectedServiceModels'];
            $selectedExtraServices = $leadFollowupData['selectedExtraServiceModels'];
            $totalServiceAmount = $leadFollowupData['totalServiceAmount'];
            $totalExtraServiceAmount = $leadFollowupData['totalExtraServiceAmount'];
            $totalAmount = $leadFollowupData['totalAmount'];
            $isStoredAmount = $leadFollowupData['isStoredAmount'];
        }

        $cityName = null;
        if ($client->city_id) {
            $cityName = DB::table('cities')
                ->where('id', $client->city_id)
                ->value('name');
        }
        // Get staff based on logged-in user hierarchy
        $staff = $this->getUsersInHierarchy();

        $country = DB::table('countries')
            ->where('id', $client->country_id)
            ->value('name');
        return view('admin.pages.leads.view-lead', compact(
            'client',
            'leads',
            'latestLead',
            'latestFollowup',
            'cityName',
            'services',
            'country',
            'staff',
            'selectedServices',
            'selectedExtraServices',
            'totalServiceAmount',
            'totalExtraServiceAmount',
            'totalAmount',
            'isStoredAmount',
            'followups',
            'clientInfo'
        ));
    }
    public function toggleStatus(Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        try {
            $client->update(['status' => !$client->status]);
            return response()->json([
                'success' => true,
                'message' => 'Client status updated successfully.',
                'new_status' => $client->status
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update client status: ' . $e->getMessage()
            ], 500);
        }
    }

    public function update(Request $request, Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        return $this->updateClient($request, $client);
    }

    public function createFollowUp(Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        $lead = $client->latestLead;

        if (!$lead) {
            return redirect()->route('admin.clients.view', $client->id)
                ->with('error', 'No lead found for this client.');
        }

        return $this->createLeadFollowUp($lead);
    }

    public function storeFollowUp(Request $request, Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        $lead = $client->latestLead;

        if (!$lead) {
            return redirect()->route('admin.clients.view', $client->id)
                ->with('error', 'No lead found for this client.');
        }

        return $this->storeLeadFollowUp($request, $lead);
    }

    // public function createFollowUp(Client $client)
    // {
    //     // Load the latest lead with its relationships
    //     $latestLead = $client->leads()->with('rideSegments')->latest('created_at')->first();

    //     // Get basic client info
    //     $clientInfo = [
    //         'name' => $client->name,
    //         'email' => $client->email,
    //         'phone' => $client->contact_number,
    //         'services' => 'N/A', // Default value
    //         'trip_from' => 'N/A',
    //         'trip_to' => 'N/A'
    //     ];

    //     // Get ALL available services
    //     $services = Service::get();

    //     // Get distinct extra services with their amounts
    //     $allExtraServices = ExtraService::select('id', 'extra_service', 'extra_service_amount')
    //         // ->distinct('extra_service_amount')
    //         ->get();

    //     // Get service IDs from the latest lead
    //     $leadServiceIds = [];
    //     if ($latestLead && !empty($latestLead->service_ids)) {
    //         try {
    //             $leadServiceIds = is_array($latestLead->service_ids) ?
    //                 $latestLead->service_ids :
    //                 json_decode($latestLead->service_ids, true) ?? [];
    //             $clientInfo['services'] = Service::whereIn('id', $leadServiceIds)
    //                 ->pluck('service')
    //                 ->implode(', ');
    //         } catch (\Exception $e) {
    //             Log::error("Error processing product IDs: " . $e->getMessage());
    //         }
    //     } else {
    //         Log::warning('No service IDs found in latest lead', [
    //             'lead_id' => $latestLead ? $latestLead->id : 'No lead found',
    //             'service_ids' => $latestLead ? $latestLead->service_ids : 'N/A'
    //         ]);
    //     }

    //     // Include product names from latest lead into client info
    //     if ($latestLead) {
    //         try {
    //             $productNames = $latestLead->product_names ?? [];
    //             $clientInfo['products'] = is_array($productNames) ? implode(', ', $productNames) : ($productNames ?: 'N/A');
    //         } catch (\Exception $e) {
    //             Log::error('Error retrieving product names for latest lead: ' . $e->getMessage());
    //             $clientInfo['products'] = 'N/A';
    //         }
    //     } else {
    //         $clientInfo['products'] = 'N/A';
    //     }

    //     // Get trip details if available
    //     if ($latestLead && $latestLead->rideSegments->count() > 0) {
    //         $firstSegment = $latestLead->rideSegments->first();
    //         $lastSegment = $latestLead->rideSegments->last();

    //         $clientInfo['trip_from'] = date('Y-m-d', strtotime($firstSegment->from_date)) . ' - ' . $firstSegment->from_place;
    //         $clientInfo['trip_to'] = date('Y-m-d', strtotime($lastSegment->to_date)) . ' - ' . $lastSegment->to_place;
    //     }

    //     // Eager-load paymentAuditTrail to allow view to check audit entries without extra queries
    //     // Use the latest lead's followups to avoid mixing followups across multiple leads for the same client
    //     if ($latestLead) {
    //         $followups = $latestLead->leadFollowups()->with('paymentAuditTrail')->latest()->get();
    //         $latestFollowup = $followups->first();
    //     } else {
    //         $followups = collect();
    //         $latestFollowup = null;
    //     }

    //     // Determine which services and extra services to pre-select
    //     $selectedServices = [];
    //     $selectedExtraServices = [];

    //     if ($latestFollowup) {
    //         // If there's a previous followup, use its selections
    //         if ($latestFollowup->service_ids && !empty(trim($latestFollowup->service_ids))) {
    //             $decodedServices = json_decode($latestFollowup->service_ids, true) ?? [];
    //             $selectedServices = array_values(array_intersect($decodedServices, $services->pluck('id')->toArray()));
    //         } else {
    //             // If followup exists but no services selected, fall back to lead services
    //             $selectedServices = $leadServiceIds;
    //         }

    //         if ($latestFollowup->extra_service_ids && !empty(trim($latestFollowup->extra_service_ids))) {
    //             $decodedExtraServices = json_decode($latestFollowup->extra_service_ids, true) ?? [];
    //             $selectedExtraServices = array_values(array_intersect($decodedExtraServices, $allExtraServices->pluck('id')->toArray()));
    //         }
    //         // else {
    //         // // If no extra services in followup, auto-select all for current services
    //         // $selectedExtraServices = $services->whereIn('id', $selectedServices)
    //         //     ->flatMap(function($service) {
    //         //         return $service->extraServices->pluck('id');
    //         //     })->toArray();

    //         // }
    //     } else {
    //         // If no previous followup, use services from the lead
    //         $selectedServices = $leadServiceIds;

    //         // // Auto-select all extra services for the lead's services
    //         // $selectedExtraServices = $allExtraServices->whereIn('id', $leadServiceIds)
    //         //     ->flatMap(function($service) {
    //         //         return $service->extraServices->pluck('id');
    //         //     })->toArray();
    //     }

    //     // Ensure selectedServices contains valid service IDs
    //     $selectedServices = array_values(array_filter($selectedServices));
    //     $selectedExtraServices = array_values(array_filter($selectedExtraServices));

    //     // Debug log the final selections
    //     Log::info('Final service selections for follow-up:', [
    //         'client_id' => $client->id,
    //         'latest_lead_id' => $latestLead ? $latestLead->id : null,
    //         'lead_service_ids' => $leadServiceIds,
    //         'has_latest_followup' => $latestFollowup ? true : false,
    //         'selected_services' => $selectedServices,
    //         'selected_extra_services' => $selectedExtraServices
    //     ]);

    //     // Create service-to-extra-service mapping for frontend JavaScript
    //     // $serviceExtraServiceMap = [];
    //     $servicePrices = [];
    //     $extraServicePrices = [];

    //     foreach ($services as $service) {
    //         // $serviceExtraServiceMap[$service->id] = $service->extraServices->pluck('id')->toArray();
    //         $servicePrices[$service->id] = $service->service_amount;

    //         // foreach ($service->extraServices as $extraService) {
    //         //     $extraServicePrices[$extraService->id] = $extraService->extra_service_amount;
    //         // }
    //     }

    //     // Also add all extra services to the prices array
    //     foreach ($allExtraServices as $extraService) {
    //         $extraServicePrices[$extraService->id] = $extraService->extra_service_amount;
    //     }

    //     $lastFollowupWithAmount = $latestLead
    //         ? $latestLead->leadFollowups()->whereNotNull('total_amount')->latest('created_at')->first()
    //         : null;

    //     $lastFollowupTotalAmount = $lastFollowupWithAmount ? $lastFollowupWithAmount->total_amount : null;
    //     return view('admin.pages.follow-ups.add-follow-up', [
    //         'clientInfo' => $clientInfo,
    //         'followups' => $followups,
    //         'client' => $client,
    //         'services' => $services,
    //         'allExtraServices' => $allExtraServices,
    //         'selectedServices' => $selectedServices,
    //         'selectedExtraServices' => $selectedExtraServices,
    //         // 'serviceExtraServiceMap' => $serviceExtraServiceMap,
    //         'servicePrices' => $servicePrices,
    //         'lastFollowupTotalAmount' => $lastFollowupTotalAmount,
    //         'extraServicePrices' => $extraServicePrices
    //     ]);
    // }
    // public function storeFollowUp(Request $request, Client $client)
    // {
    //     $messages = [
    //         // 'notes.regex' => 'Follow-up notes must contain at least one letter and may only include letters, numbers and spaces',
    //         'notes.max' => 'Follow-up notes cannot exceed 1000 characters',
    //         'image.required_if' => 'Upload Receipt is required when status is Full or Partial payment received',
    //         'image.mimes' => 'Only PDF, JPG, or PNG formats are allowed',
    //         'image.max' => 'File size must not exceed 2MB',
    //         'image.image' => 'Uploaded file must be a valid image or PDF',
    //         'services.required_if' => 'At least one service must be selected when status is Full or Partial payment received',
    //         'received_amount.required_if' => 'Received amount is required when status is Full or Partial payment received',
    //         'payment_method.required_if' => 'Payment method is required when status is Full or Partial payment received',
    //         'paid_date.required_if' => 'Paid date is required when status is Full or Partial payment received',
    //     ];

    //     $validator = Validator::make($request->all(), [
    //         // notes must contain at least one letter and may only include letters, numbers and spaces
    //         'notes' => ['nullable', 'string', 'max:1000'],
    //         'status' => 'required|integer|in:0,1,2,3,4,5,6,7', //0=Initiated, 1=Active, 2=Cancelled, 3=Full payment received, 4=Partial payment received, 5=Completed, 6=pending, 7=rescheduled
    //         'next_followup_date' => ['nullable', 'date_format:Y-m-d\TH:i', function ($attr, $value, $fail) {
    //             // try {
    //             //     $dt = Carbon::createFromFormat('Y-m-d\TH:i', $value);
    //             //     if ($dt->lt(Carbon::now())) {
    //             //         $fail('Next follow-up date must be present or a future date.');
    //             //     }
    //             // } catch (\Exception $e) {
    //             //     $fail('Invalid date format for next follow-up.');
    //             // }
    //         }],
    //         // allow jpg, jpeg, png and pdf; max 2048 KB (2MB)
    //         // Make upload required when status is 3 (Full payment) or 4 (Partial payment)
    //         'image' => 'required_if:status,3,4|mimes:jpeg,png,jpg,pdf|max:2048',
    //         // require services when status is Full(3) or Partial(4) payment received
    //         'services' => 'required_if:status,3,4|array',
    //         'services.*' => 'exists:services,id',
    //         'extra_services' => 'nullable|array',
    //         'extra_services.*' => 'exists:extra_services,id',
    //         'total_amount' => 'nullable|numeric|min:0',
    //         'received_amount' => [
    //             'required_if:status,3,4',
    //             'nullable',
    //             'numeric',
    //             'min:0',
    //             function ($attribute, $value, $fail) use ($request) {
    //                 $total = $request->input('total_amount');
    //                 if (!is_null($total) && !is_null($value) && $value > $total) {
    //                     $fail('Received amount cannot be greater than Total amount.');
    //                 }
    //             }
    //         ],
    //         'payment_method' => 'required_if:status,3,4|nullable|string',
    //         'paid_date' => 'required_if:status,3,4|nullable|date|before_or_equal:today',
    //      ], $messages);

    //     if ($validator->fails()) {
    //        // dd($validator->errors()->all());
    //         return back()->withErrors($validator)->withInput();
    //     }

    //     DB::beginTransaction();
    //     try {
    //         $imagePath = null;
    //         if ($request->hasFile('image')) {
    //             $imagePath = $request->file('image')->store('followups', 'public');
    //         }

    //         $followedById = auth()->id();
    //         if (!Str::isUuid($followedById)) {
    //             throw new \Exception('Invalid user ID format');
    //         }

    //         // Validate that client has a latest lead
    //         if (!$client->latestLead) {
    //             throw new \Exception('No lead found for this client');
    //         }

    //         // Ensure services and extra_services are arrays and filter out invalid values
    //         $services = $request->services ? array_filter($request->services) : [];
    //         $extraServices = $request->extra_services ? array_filter($request->extra_services) : [];

    //         if (!empty($services)) {
    //             $client->latestLead->update([
    //                 'service_ids' => json_encode(array_values($services)),
    //                 'updated_at' => now()
    //             ]);
    //         }

    //         // Calculate total amount if not provided
    //         $totalAmount = $request->total_amount;
    //         if (empty($totalAmount)) {
    //             $serviceAmount = Service::whereIn('id', $services)->sum('service_amount');
    //             $extraServiceAmount = ExtraService::whereIn('id', $extraServices)->sum('extra_service_amount');
    //             $totalAmount = $serviceAmount + $extraServiceAmount;
    //         }

    //         $followup = LeadFollowup::create([
    //             'id' => Str::uuid(),
    //             'lead_id' => $client->latestLead->id,
    //             'next_followup_date' => $request->next_followup_date,
    //             'followup_note' => $request->notes,
    //             'status' => $request->status,
    //             'followed_by' =>  $followedById,
    //             'file' => $imagePath,
    //             'service_ids' => !empty($services) ? json_encode(array_values($services)) : null,
    //             'extra_service_ids' => !empty($extraServices) ? json_encode(array_values($extraServices)) : null,
    //             'total_amount' => $totalAmount,
    //             'received_amount' => $request->received_amount,
    //             'payment_method' => $request->payment_method,
    //             'paid_date' => $request->paid_date,
    //             'created_at' => now(),
    //             'updated_at' => now(),
    //         ]);
    //         // Status 3 = Full Payment Received, 4 = Partial Payment Received
    //         if (in_array((int)$request->status, [3, 4]) && $request->filled('received_amount') && $request->received_amount > 0) {
    //             PaymentAuditTrail::create([
    //                 'id' => Str::uuid(),
    //                 'lead_followup_id' => $followup->id,
    //                 'paid_amount' => $request->received_amount,
    //                 'paid_date' => $request->paid_date ? \Carbon\Carbon::parse($request->paid_date)->format('Y-m-d H:i:s') : now(),
    //                 'payment_method' => $request->payment_method,
    //                 'narration' => 'Payment received in follow-up',
    //                 'payment_status' => $request->status, // 3 for full, 4 for partial
    //                 'created_by' => auth()->id(),
    //             ]);
    //         }

    //         // Update the enquiry's next follow-up date
    //         if ($request->status == 2) { // Completed
    //             $client->latestLead->update([
    //                 'next_follow_up' => $request->next_followup_date
    //             ]);
    //         }

    //         DB::commit();

    //         return redirect()->route('admin.clients.follow-up.create', $client->id)
    //             ->with('success', 'Follow-up added successfully!');
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         return back()->withInput()->with('error', 'Error adding follow-up: ' . $e->getMessage());
    //     }
    // }

    /**
     * Generate passenger registration token for a client's lead
     */
    public function generatePassengerRegistrationLink(Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        try {
            $lead = $this->resolvePassengerRegistrationLeadForClient($client);
            if (!$lead) {
                return response()->json(['success' => false, 'message' => 'No lead found for this client']);
            }

            return response()->json($this->generatePassengerRegistrationLinkPayload($lead));
        } catch (\Exception $e) {
            Log::error('Error generating passenger registration link: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error generating registration link']);
        }
    }

    /**
     * Generate passenger registration token for an exact lead.
     */
    public function generateLeadPassengerRegistrationLink(Lead $lead)
    {
         $this->abortUnlessCanAccessLead($lead);
        try {
            return response()->json($this->generatePassengerRegistrationLinkPayload($lead));
        } catch (\Exception $e) {
            Log::error('Error generating lead passenger registration link: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error generating registration link']);
        }
    }

    /**
     * Get existing passenger registration link for a client's lead
     */
    public function getPassengerRegistrationLink(Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        try {
            $lead = $this->resolvePassengerRegistrationLeadForClient($client);
            if (!$lead) {
                return response()->json(['success' => false, 'message' => 'No lead found for this client']);
            }

            return response()->json($this->getPassengerRegistrationLinkPayload($lead));
        } catch (\Exception $e) {
            Log::error('Error retrieving passenger registration link: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error retrieving registration link']);
        }
    }

    /**
     * Get existing passenger registration link for an exact lead.
     */
    public function getLeadPassengerRegistrationLink(Lead $lead)
    {
         $this->abortUnlessCanAccessLead($lead);
        try {
            return response()->json($this->getPassengerRegistrationLinkPayload($lead));
        } catch (\Exception $e) {
            Log::error('Error retrieving lead passenger registration link: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error retrieving registration link']);
        }
    }

    private function resolvePassengerRegistrationLeadForClient(Client $client)
    {
        return $client->leads()->latest('created_at')->first();
    }

    private function generatePassengerRegistrationLinkPayload(Lead $lead): array
    {
        $token = $lead->generatePassengerRegistrationToken();
        $passenger = $lead->passengers()->whereNull('voucher_id')->first();

        if ($passenger && empty($passenger->registration_slug)) {
            $passenger->generateRegistrationSlug();
        }

        return [
            'success' => true,
            'message' => 'Registration link generated successfully',
            'link' => route('lead.register.form', ['lead' => $lead->id, 'token' => $token]),
            'short_link' => $passenger ? $passenger->getShortRegistrationLink() : null,
        ];
    }

    private function getPassengerRegistrationLinkPayload(Lead $lead): array
    {
        $passenger = $lead->passengers()
            ->whereNull('voucher_id')
            ->whereNotNull('registration_token')
            ->first();

        if ($passenger && $passenger->isTokenValid()) {
            return [
                'success' => true,
                'message' => 'Registration link retrieved successfully',
                'link' => $passenger->getRegistrationLink(),
                'short_link' => $passenger->getShortRegistrationLink(),
            ];
        }

        return ['success' => false, 'message' => 'No active registration link found'];
    }

    public function indexClient(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        // Apply the identical ownership boundary to summary cards and rows.
        // Without this, a restricted user could infer other teams' client totals.
        $statsQuery = $this->applyClientDirectoryScope(Client::query());
        $currentMonth = now();

        $clientStats = [
            'total' => (clone $statsQuery)->count(),
            'active' => (clone $statsQuery)->where('status', 1)->count(),
            'incomplete' => (clone $statsQuery)
                ->where(function ($incompleteQuery) {
                    $incompleteQuery->whereNull('email')
                        ->orWhere('email', '')
                        ->orWhereNull('gst_number')
                        ->orWhere('gst_number', '');
                })
                ->count(),
            'added_this_month' => (clone $statsQuery)
                ->whereBetween('created_at', [$currentMonth->copy()->startOfMonth(), $currentMonth->copy()->endOfMonth()])
                ->count(),
        ];

        $query = $this->applyClientDirectoryScope(Client::with(['city', 'country']));

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', '%' . $search . '%')
                    ->orWhere('company_name', 'ilike', '%' . $search . '%')
                    ->orWhere('gst_number', 'ilike', '%' . $search . '%')
                    ->orWhere('email', 'ilike', '%' . $search . '%')
                    ->orWhere('contact_number', 'ilike', '%' . $search . '%')
                    ->orWhere('alternate_number', 'ilike', '%' . $search . '%')
                    ->orWhere('address', 'ilike', '%' . $search . '%')
                    ->orWhereHas('city', function ($cityQuery) use ($search) {
                        $cityQuery->where('name', 'ilike', '%' . $search . '%');
                    })
                    ->orWhereHas('country', function ($countryQuery) use ($search) {
                        $countryQuery->where('name', 'ilike', '%' . $search . '%');
                    });
            });
        }

        if (in_array($request->input('status'), ['active', 'inactive'], true)) {
            $query->where('status', $request->input('status') === 'active' ? 1 : 0);
        }

        if (in_array($request->input('profile'), ['complete', 'incomplete'], true)) {
            $query->where(function ($profileQuery) use ($request) {
                $isIncomplete = $request->input('profile') === 'incomplete';

                if ($isIncomplete) {
                    $profileQuery->whereNull('email')
                        ->orWhere('email', '')
                        ->orWhereNull('gst_number')
                        ->orWhere('gst_number', '');
                } else {
                    $profileQuery->whereNotNull('email')
                        ->where('email', '!=', '')
                        ->whereNotNull('gst_number')
                        ->where('gst_number', '!=', '');
                }
            });
        }

        $clients = $query->orderBy('created_at', 'desc')
            ->paginate($perPage)
            ->appends($request->query());
        $countries = app(\App\Services\MasterDataCacheService::class)->countries();
        $cities = collect();
        if (old('country_id')) {
            $cities = City::where('country_id', old('country_id'))
                ->where('status', 1)
                ->get();
        }
        return view('admin.pages.clients.index-client', compact('clients', 'countries', 'cities', 'clientStats'));
    }

    public function createClient()
    {
        $countries = app(\App\Services\MasterDataCacheService::class)->countries();
        $cities = collect();
        if (old('country_id')) {
            $cities = City::where('country_id', old('country_id'))
                ->where('status', 1)
                ->get();
        }
        return view('admin.pages.clients.add-client', compact('countries', 'cities'));
    }

    public function storeClient(Request $request)
    {
        // Trim whitespace from email input
        $request->merge([
            'email' => trim($request->input('email')),
            'name' => trim($request->input('name')),
            'address' => trim($request->input('address')),
            'city' => trim($request->input('city')),
        ]);

        $validator = Validator::make($request->all(), [
            'name' => [
                'required',
                'string',
                'max:255',
                //'regex:/^[A-Za-z ]+$/',
            ],
            'email' => [
                'nullable',
                'email:rfc,dns',  // Enhanced email validation with DNS checking
                'max:254',  // RFC compliant email length limit
                // 'unique:clients,email',
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',  // Additional format validation
                function ($attribute, $value, $fail) {
                    // Check for valid domain extension
                    $domain = substr(strrchr($value, "@"), 1);
                    if (!filter_var("test@" . $domain, FILTER_VALIDATE_EMAIL)) {
                        $fail('Invalid domain extension');
                    }

                    // Block suspicious or invalid email formats
                    if (preg_match('/\s/', $value)) {
                        $fail('Email cannot contain spaces');
                    }

                    // Additional domain validation
                    $validExtensions = ['com', 'org', 'net', 'edu', 'gov', 'mil', 'int', 'co', 'in', 'uk', 'de', 'fr', 'it', 'es', 'au', 'ca', 'jp', 'br', 'ru', 'cn'];
                    $extension = strtolower(substr($domain, strrpos($domain, '.') + 1));
                    if (strlen($extension) < 2 || strlen($extension) > 6) {
                        $fail('Invalid domain extension');
                    }
                }
            ],
            'company_name' => ['nullable', 'string', 'max:255'],
            'gst_number' => ['nullable', 'string', 'max:255'],
            'contact_number' => [
                'required',
                'string',
                'unique:clients,contact_number',
                'regex:/^[0-9]{5,15}$/',  // Only digits, 5-15 length
                function ($attribute, $value, $fail) use ($request) {
                    $cleanNumber = preg_replace('/[^0-9]/', '', $value);
                    $countryCode = $request->contact_country_code ?? '';
                    $full = $countryCode . '-' . $cleanNumber;
                    if (strlen($cleanNumber) < 5) {
                        $fail('Phone number too short');
                    }
                    if (strlen($full) > 20) {
                        $fail('Phone number (with country code) too long');
                    }
                    if (preg_match('/[^0-9]/', $value)) {
                        $fail('Invalid characters in phone number');
                    }
                }
            ],
            'alternate_number' => [
                'nullable',
                'string',
                'regex:/^[0-9]{5,15}$/',  // Only digits, 5-15 length
                function ($attribute, $value, $fail) use ($request) {
                    if (empty($value)) {
                        $fail('WhatsApp number is required');
                        return;
                    }
                    $cleanNumber = preg_replace('/[^0-9]/', '', $value);
                    $countryCode = $request->whatsapp_country_code ?? '';
                    $full = $countryCode . '-' . $cleanNumber;
                    if (strlen($cleanNumber) < 5) {
                        $fail('Phone number too short');
                    }
                    if (strlen($full) > 20) {
                        $fail('WhatsApp number (with country code) too long');
                    }
                    if (preg_match('/[^0-9]/', $value)) {
                        $fail('Invalid characters in phone number');
                    }
                }
            ],
            'contact_country_code' => 'required|string|max:5|regex:/^\+\d{1,4}$/',
            'whatsapp_country_code' => 'nullable|string|max:5|regex:/^\+\d{1,4}$/',

            'country_id' => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    if (!Str::isUuid($value)) {
                        $fail('The ' . $attribute . ' must be a valid UUID.');
                    }
                },
                Rule::exists('countries', 'id')
            ],
            'address' => [
                'nullable',
                'string',
                'max:500',  // Added character limit
                //'regex:/^[a-zA-Z0-9\s,.\-#\/()]+$/',  // Valid address characters
                function ($attribute, $value, $fail) {
                    if (empty(trim($value))) {
                        $fail('Address is required');
                    }
                    if (strlen(trim($value)) < 10) {
                        $fail('Address is too short - please provide a complete address');
                    }
                }
            ],
            'city' => [
                'nullable',  // Made mandatory
                'string',
                'max:100',

            ],
            'date_of_birth' => [
                'nullable',
                'date',
                'before_or_equal:today',
                function ($attribute, $value, $fail) {
                    $birthDate = \Carbon\Carbon::parse($value);
                    $age = $birthDate->diffInYears(\Carbon\Carbon::now());
                    if ($birthDate->isFuture()) {
                        $fail('Date cannot be in future');
                    }
                }
            ],
        ], [
            // Name validation messages
            'name.required' => 'Client Name is required',
            // 'name.regex' => 'Invalid name. Only letters and spaces are allowed.',
            'name.max' => 'Client Name cannot exceed 255 characters',

            // Email validation messages
            // 'email.required' => 'Email Address is required',
            'email.email' => 'Invalid email format',
            // 'email.unique' => 'This email is already registered',
            'email.max' => 'Email too long - maximum 254 characters allowed',
            'email.regex' => 'Invalid email format',

            // Contact number validation messages
            'contact_number.required' => 'Phone number is required',
            'contact_number.string' => 'Enter numeric value',
            'contact_number.regex' => 'Enter numeric value - invalid characters in phone number',

            // WhatsApp number validation messages
            'alternate_number.required' => 'WhatsApp number is required',
            'alternate_number.string' => 'Enter numeric value',
            'alternate_number.regex' => 'Enter numeric value - invalid characters in phone number',

            // Country code validation messages
            'contact_country_code.required' => 'Country code is required',
            'contact_country_code.max' => 'Country code cannot exceed 5 characters',
            'contact_country_code.regex' => 'Country code must be in format +XXX',
            'whatsapp_country_code.max' => 'WhatsApp country code cannot exceed 5 characters',
            'whatsapp_country_code.regex' => 'WhatsApp country code must be in format +XXX',

            // Country validation messages
            // 'country_id.required' => 'Country is required',
            'country_id.exists' => 'Selected country is invalid',

            // Address validation messages
            'address.required' => 'Address is required',
            'address.max' => 'Address cannot exceed 500 characters',
            // 'address.regex' => 'Address must contain letters and may only include letters, numbers and spaces',

            // City validation messages
            //'city.required' => 'City is required',
            'city.max' => 'City name cannot exceed 100 characters',
            'city.regex' => 'Invalid city name - only letters, spaces, hyphens, and dots allowed',

            // Date of birth validation messages
            'date_of_birth.date' => 'Please enter a valid date',
            'date_of_birth.before_or_equal' => 'Date of birth cannot be in the future',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator, 'add')->withInput();
        }

        DB::beginTransaction();

        try {
            // Clean and format phone numbers (remove any spaces or formatting)
            $cleanContactNumber = preg_replace('/[^0-9]/', '', $request->contact_number);
            $cleanAlternateNumber = preg_replace('/[^0-9]/', '', $request->alternate_number);

            // basically concatenates the country phone code and contact number
            $strContactNumber = $request->contact_country_code . '-' . $request->contact_number;
            $strAlternateNumber = $request->alternate_number
                ? $request->whatsapp_country_code . '-' . $request->alternate_number
                : null;
            if ($strAlternateNumber && strlen($strAlternateNumber) > 20) {
                $strAlternateNumber = substr($strAlternateNumber, 0, 20);
            }

            $client = Client::create([
                'id' => Str::uuid(),
                'name' => $request->name,
                'company_name' => $request->company_name,
                'gst_number' => $request->gst_number,
                'email' => $request->email,
                'contact_number' => $strContactNumber,
                'alternate_number' => $strAlternateNumber,
                'date_of_birth' => $request->date_of_birth,
                'city_id' => $this->resolveCityId(
                $request->input('country_id'),
                $request->input('city')
                ),
                'country_id' => $request->country_id,
                'address' => $request->address,
                'description' => $request->description,
                'status' => $request->status ?? 1,
                'created_by' => auth()->id(),
            ]);

            DB::commit();
            return redirect()->back()->with('success', 'Client added successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Error creating client: ' . $e->getMessage());
        }
    }



    public function updateClient(Request $request, Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        // Trim whitespace from inputs
        $request->merge([
            'email' => trim($request->input('email')),
            'name' => trim($request->input('name')),
            'address' => trim($request->input('address')),
            'city' => trim($request->input('city')),
        ]);

        // Debug: log incoming email and contact fields to help trace update issues
        try {
            Log::info('updateClient request payload', [
                'client_id' => $client->id,
                'email' => $request->input('email'),
                'contact_number' => $request->input('contact_number'),
                'contact_country_code' => $request->input('contact_country_code'),
                'alternate_number' => $request->input('alternate_number'),
                'whatsapp_country_code' => $request->input('whatsapp_country_code'),
            ]);
        } catch (\Exception $e) {
            // swallow logging errors
        }

        $validator = Validator::make($request->all(), [
            'name' => [
                'required',
                'string',
                'max:255',
                //'regex:/^[A-Za-z ]+$/',
            ],
            'email' => [
                'nullable',
                'email:rfc,dns',  // Enhanced email validation with DNS checking
                'max:254',  // RFC compliant email length limit
                // Rule::unique('clients', 'email')->ignore($client->id),
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',  // Additional format validation
                function ($attribute, $value, $fail) {
                    // Check for valid domain extension
                    $domain = substr(strrchr($value, "@"), 1);
                    if (!filter_var("test@" . $domain, FILTER_VALIDATE_EMAIL)) {
                        $fail('Invalid domain extension');
                    }

                    // Block suspicious or invalid email formats
                    if (preg_match('/\s/', $value)) {
                        $fail('Email cannot contain spaces');
                    }

                    // Additional domain validation
                    $validExtensions = ['com', 'org', 'net', 'edu', 'gov', 'mil', 'int', 'co', 'in', 'uk', 'de', 'fr', 'it', 'es', 'au', 'ca', 'jp', 'br', 'ru', 'cn'];
                    $extension = strtolower(substr($domain, strrpos($domain, '.') + 1));
                    if (strlen($extension) < 2 || strlen($extension) > 6) {
                        $fail('Invalid domain extension');
                    }
                }
            ],
            'company_name' => ['nullable', 'string', 'max:255'],
            'gst_number' => ['nullable', 'string', 'max:255'],
            'contact_number' => [
                'required',
                'string',
                'regex:/^[0-9]{5,20}$/',  // Only digits, 5-20 length
                function ($attribute, $value, $fail) {
                    // Remove any spaces or formatting
                    $cleanNumber = preg_replace('/[^0-9]/', '', $value);
                    if (strlen($cleanNumber) < 5) {
                        $fail('Phone number too short');
                    }
                    if (strlen($cleanNumber) > 20) {
                        $fail('Phone number too long');
                    }
                    if (preg_match('/[^0-9]/', $value)) {
                        $fail('Invalid characters in phone number');
                    }
                }
            ],
            'alternate_number' => [
                'nullable',  // Made mandatory as per requirements
                'string',
                'regex:/^[0-9]{5,20}$/',  // Only digits, 5-20 length
                function ($attribute, $value, $fail) {
                    if (empty($value)) {
                        $fail('WhatsApp number is required');
                        return;
                    }
                    // Remove any spaces or formatting
                    $cleanNumber = preg_replace('/[^0-9]/', '', $value);
                    if (strlen($cleanNumber) < 5) {
                        $fail('Phone number too short');
                    }
                    if (strlen($cleanNumber) > 20) {
                        $fail('Phone number too long');
                    }
                    if (preg_match('/[^0-9]/', $value)) {
                        $fail('Invalid characters in phone number');
                    }
                }
            ],
            'contact_country_code' => 'required|string|max:5|regex:/^\+\d{1,4}$/',
            'whatsapp_country_code' => 'nullable|string|max:5|regex:/^\+\d{1,4}$/',  // Made required
            'country_id' => [
                'nullable',
                Rule::exists('countries', 'id')->where(function ($query) {
                    $query->where('status', 1);
                }),
            ],
            'address' => [
                'nullable',  // Made mandatory
                'string',
                'max:500',  // Added character limit

                function ($attribute, $value, $fail) {
                    if (empty(trim($value))) {
                        $fail('Address is required');
                    }
                    if (strlen(trim($value)) < 10) {
                        $fail('Address is too short - please provide a complete address');
                    }
                }
            ],
            'city' => [
                'nullable',  // Made mandatory
                'string',
                'max:100',

            ],
            'date_of_birth' => [
                'nullable',
                'date',
                'before_or_equal:today',
                function ($attribute, $value, $fail) {
                    $birthDate = Carbon::parse($value);
                    $age = $birthDate->diffInYears(Carbon::now());

                    if ($age < 18) {
                        $fail('Client must be at least 18 years old');
                    }

                    if ($birthDate->isFuture()) {
                        $fail('Date cannot be in future');
                    }
                }
            ],
        ], [
            // Name validation messages
            'name.required' => 'Client Name is required',
            // 'name.regex' => 'Invalid name. Only letters and spaces are allowed.',
            'name.max' => 'Client Name cannot exceed 255 characters',

            // Email validation messages
            // 'email.required' => 'Email Address is required',
            'email.email' => 'Invalid email format',
            // 'email.unique' => 'This email is already registered',
            'email.max' => 'Email too long - maximum 254 characters allowed',
            'email.regex' => 'Invalid email format',

            // Contact number validation messages
            'contact_number.required' => 'Phone number is required',
            'contact_number.string' => 'Enter numeric value',
            'contact_number.regex' => 'Enter numeric value - invalid characters in phone number',

            // WhatsApp number validation messages
            'alternate_number.required' => 'WhatsApp number is required',
            'alternate_number.string' => 'Enter numeric value',
            'alternate_number.regex' => 'Enter numeric value - invalid characters in phone number',

            // Country code validation messages
            'contact_country_code.required' => 'Country code is required',
            'contact_country_code.max' => 'Country code cannot exceed 5 characters',
            'contact_country_code.regex' => 'Country code must be in format +XXX',
            'whatsapp_country_code.required' => 'WhatsApp country code is required',
            'whatsapp_country_code.max' => 'WhatsApp country code cannot exceed 5 characters',
            'whatsapp_country_code.regex' => 'WhatsApp country code must be in format +XXX',

            // Country validation messages
            'country_id.required' => 'Country is required',
            'country_id.exists' => 'Selected country is invalid',

            // Address validation messages
            'address.required' => 'Address is required',
            'address.max' => 'Address cannot exceed 500 characters',
            'address.regex' => 'Address must contain letters and may only include letters, numbers and spaces',

            // City validation messages
            'city.required' => 'City is required',
            'city.max' => 'City name cannot exceed 100 characters',
            'city.regex' => 'Invalid city name - only letters, spaces, hyphens, and dots allowed',

            // Date of birth validation messages
            'date_of_birth.required' => 'Date of Birth is required',
            'date_of_birth.date' => 'Please enter a valid date',
            'date_of_birth.before_or_equal' => 'Date of birth cannot be in the future',
        ]);

        if ($validator->fails()) {

            return back()->withErrors($validator, 'edit')->withInput()->with('id', $client->id);;
        }

        DB::beginTransaction();

        try {
            // Clean and format phone numbers (remove any spaces or formatting)
            $cleanContactNumber = preg_replace('/[^0-9]/', '', $request->contact_number);
            $cleanAlternateNumber = preg_replace('/[^0-9]/', '', $request->alternate_number);

            // Format numbers with hyphen between country code and number
            $formattedContactNumber = $request->contact_country_code . '-' . $cleanContactNumber;
            $formattedAlternateNumber = $cleanAlternateNumber
                ? $request->whatsapp_country_code . '-' . $cleanAlternateNumber
                : null;

            // Update client
            $client->update([
                'name' => $request->name,
                'company_name' => $request->company_name,
                'gst_number' => $request->gst_number,
                'email' => $request->email,
                'contact_number' => $formattedContactNumber,
                'alternate_number' => $formattedAlternateNumber,
                'date_of_birth' => $request->date_of_birth,
                'city_id' => $this->resolveCityId(
                $request->input('country_id'),
                $request->input('city')
                ),
                'country_id' => $request->country_id ?: null,
                'address' => $request->address,
                'description' => $request->description,
                'status' => $request->status ?? 1,
            ]);
            DB::commit();
            return redirect()->back()->with('success', 'Client updated successfully.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            DB::rollBack();

            return back()->withErrors($exception->errors())->withInput();
        } catch (\Exception $e) {

            DB::rollBack();
            return back()->withInput()->with('error', 'Error updating client: ' . $e->getMessage());
        }
    }



    public function editClient(Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        $countries = Country::where('status', 1)->get();

        // Get cities for the client's country
        $cities = [];
        if ($client->country_id) {
            $cities = City::where('country_id', $client->country_id)
                ->where('status', 1)
                ->get();
        }

        return view('admin.pages.clients.edit-client', [
            'client' => $client,
            'countries' => $countries,
            'cities' => $cities,
        ]);
    }

    public function getClientData(Client $client)
    {
        $this->abortUnlessCanAccessClient($client);

        $countries = Country::where('status', 1)->get();
        $cities = [];


        if ($client->country_id) {
            $cities = City::where('country_id', $client->country_id)
                ->where('status', 1)
                ->get();
        }

        $latestLead = $client->leads()
            ->with(['representative', 'rideSegments' => fn ($query) => $query->orderByDesc('from_date')])
            ->latest()
            ->first();

        $latestProduct = null;
        if ($latestLead && !empty($latestLead->product_ids)) {
            $productIds = is_array($latestLead->product_ids)
                ? $latestLead->product_ids
                : (json_decode($latestLead->product_ids, true) ?: []);

            $latestProduct = Product::whereIn('id', $productIds)
                ->pluck('product')
                ->implode(', ');
        }

        $clientLeadIds = $client->leads()->pluck('id');
        $latestBusinessStatuses = LeadFollowup::query()
            ->whereIn('lead_id', $clientLeadIds)
            ->whereNotIn('status', LeadFollowup::FOLLOWUP_ONLY_STATUSES)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['lead_id', 'status'])
            ->unique('lead_id')
            ->keyBy('lead_id');

        $activeLeadCount = $clientLeadIds
            ->filter(function ($leadId) use ($latestBusinessStatuses) {
                $status = $latestBusinessStatuses->get($leadId)?->status;

                return $status === null
                    || !in_array(
                        (int) $status,
                        LeadFollowup::INBOUND_TERMINAL_STATUSES,
                        true
                    );
            })
            ->count();

        return response()->json([
            'success' => true,
            'client' => $client,
            'countries' => $countries,
            'cities' => $cities,
            'lead_summary' => [
                'total' => $clientLeadIds->count(),
                'active' => $activeLeadCount,
                'latest_product' => $latestProduct,
                'last_activity' => optional($latestLead?->updated_at)->format('d M Y'),
            ],
        ]);
    }


    public function viewClient($clientId)
    {
        if (!Str::isUuid($clientId)) {
            abort(404, 'Invalid client ID');
        }
        $client = Client::with(['leads' => function ($query) {
            $query->orderBy('created_at', 'desc');
        }, 'leads.representative', 'leads.leadFollowups', 'leads.rideSegments'])->findOrFail($clientId);

        $this->abortUnlessCanAccessClient($client);

        if (!$client) {
            abort(404, 'Client not found');
        }
        $cityName = null;
        if ($client->city_id) {
            $cityName = DB::table('cities')
                ->where('id', $client->city_id)
                ->value('name');
        }
        // Get country name
        $country = DB::table('countries')
            ->where('id', $client->country_id)
            ->value('name');
        return view('admin.pages.clients.view-client', compact(
            'client',
            'country',
            'cityName'
        ));
    }
    public function saveExtraServiceQuote(Request $request, Lead $lead)
    {
        $this->abortUnlessCanAccessLead($lead);
        $data = $request->validate([
            'selection_submitted' => 'required|accepted',
            'preview' => 'sometimes|boolean',
            'quote_version' => 'required_unless:preview,true|string|size:64',
            'extra_service_ids' => 'sometimes|array',
            'extra_service_ids.*' => 'uuid|distinct|exists:extra_services,id',
        ]);

        $quote = DB::transaction(function () use ($lead, $data) {
            $lockedLead = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $snapshot = LeadFollowup::latestPricingSnapshot((string) $lead->id);
            $previous = json_decode($lockedLead->extra_service_quote ?? 'null', true);
            $current = $snapshot && ($previous['snapshot_id'] ?? null) === $snapshot->id
                ? new LeadFollowup($previous)
                : $snapshot;
            $existing = collect($current?->service_details_array ?? [])
                ->where('type', 'extra_service')->keyBy('id');
            $eligible = Service::whereIn('id', $lockedLead->service_ids_array)
                ->with('extraServices')->get()->pluck('extraServices')->flatten()->keyBy('id');
            $lines = [];
            foreach ($data['extra_service_ids'] ?? [] as $id) {
                if ($existing->has($id)) {
                    $lines[] = $existing->get($id);
                    continue;
                }
                $extra = $eligible->get($id);
                if (!$extra || (int) $extra->status !== 1) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'extra_service_ids' => 'An Extra Service is unavailable for the current Service.',
                    ]);
                }
                $lines[] = ['type' => 'extra_service', 'id' => $id,
                    'original_amount' => $extra->usage_scope === ExtraService::SCOPE_VENDOR ? 0 : (float) $extra->extra_service_amount, 'discount_amount' => 0];
            }

            // Before pricing exists, persist selection separately from commercial amounts.
            $quote = $current
                ? app(\App\Services\ExtraServiceQuoteCalculator::class)->replaceExtras($current, $lines) + ['snapshot_id' => $snapshot->id]
                : ['draft_extra_service_ids' => array_column($lines, 'id')];

            if (empty($data['preview']) && $quote != $previous) {
                abort_unless(
                    hash_equals(hash('sha256', $lockedLead->extra_service_quote ?? ''), $data['quote_version']),
                    409,
                    'The booking quote changed. Reload the lead before saving Extra Services.'
                );
                $lockedLead->forceFill(['extra_service_quote' => json_encode($quote, JSON_THROW_ON_ERROR)])->save();
                app(\App\Services\ActivityAuditService::class)->record(
                    'lead', 'extra_services_updated', $lockedLead, $previous ?? [], $quote
                );
            }

            $approved = PaymentAuditTrail::whereIn('lead_followup_id', $lead->leadFollowups()->select('id'))
                ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)->sum('paid_amount');
            $quote['extra_services_total'] = array_sum(array_column($lines, 'original_amount'))
                - array_sum(array_column($lines, 'discount_amount'));
            $quote['outstanding_balance'] = isset($quote['total_amount'])
                ? max(0, round($quote['total_amount'] - $approved, 2))
                : null;
            if (!$snapshot) {
                $quote['extra_service_ids'] = $quote['draft_extra_service_ids'];
            }

            return $quote;
        });

        return $request->expectsJson() ? response()->json($quote)
            : back()->with('success', 'Extra Services updated.');
    }

    public function updateLeadStatus(Request $request, Lead $lead)
    {
        abort_unless($request->user()?->userType?->user_type === UserType::OWNER, 403);
        $unexpected = array_diff(array_keys($request->all()), ['_token', '_method', 'status', 'notes', 'next_followup_date']);
        if ($unexpected) throw \Illuminate\Validation\ValidationException::withMessages(['status' => 'Only status, notes and next follow-up date may be changed here.']);
        $statuses = array_diff(app(LeadStatusTransitionService::class)->allowedManualStatuses($lead, $request->user()), [
            LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
            LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
            LeadFollowup::STATUS_RIDE_COMPLETED,
        ]);
        $data = $request->validate(['status' => ['required', Rule::in($statuses)],
            'notes' => 'required|string|max:1000', 'next_followup_date' => 'nullable|date']);
        if (!empty($data['next_followup_date'])) {
            $data['next_followup_date'] = Carbon::parse($data['next_followup_date'])->format($request->expectsJson() ? 'Y-m-d H:i' : 'Y-m-d\TH:i');
        }
        $request->replace($data + ['pricing_action' => 'preserve']);
        return $this->storeLeadFollowUp($request, $lead);
    }

    public function storeLeadFollowUp(Request $request, Lead $lead)
    {
            $this->abortUnlessCanAccessLead($lead);

            if (
                (string) $request->input('status')
                === (string) LeadFollowup::STATUS_RIDE_COMPLETED
            ) {
                return $this->handleRideCompletionFollowup(
                    $request,
                    $lead
                );
            }

            $pricingAction = $request->input('pricing_action');

            // Legacy note-only/status-only requests may not send pricing_action.
            // Preserve existing booking pricing only when the request contains
            // no new pricing data.
            if ($pricingAction === null) {
                $hasPricingPayload =
                    $request->filled('service_amount') ||
                    $request->filled('total_amount') ||
                    $request->filled('discount_amount') ||
                    $request->filled('service_details') ||
                    $request->filled('services') ||
                    $request->filled('extra_services');

                if (!$hasPricingPayload) {
                    $pricingAction = 'preserve';
                    $request->merge([
                        'pricing_action' => 'preserve',
                    ]);
                }
            }

            if (
                $pricingAction !== null &&
                !in_array($pricingAction, ['preserve', 'revise'], true)
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'pricing_action' => 'Invalid pricing action.',
                ]);
            }

            $role = $request->user()?->authorizationRole();
            $canRevisePricing = in_array($role, array_merge(
                UserType::ADMIN_ROLES,
                UserType::SALES_ROLES,
            ), true);
            abort_if($pricingAction === 'revise' && !$canRevisePricing, 403);
            $preservePricing = $pricingAction === 'preserve' || !$canRevisePricing;

if ($preservePricing) {
    $request->merge([
        'services' => null,
        'extra_services' => null,
        'service_amount' => null,
        'discount_amount' => null,
        'service_details' => null,
        'total_amount' => null,
    ]);
}

        $preserveStatus = !$request->filled('status') || $request->input('status') === 'keep';
        if ($preserveStatus) {
            // Keeping a payment status is not a new payment or points redemption.
            $request->merge([
                'status' => 'keep', 'received_amount' => null, 'payment_method' => null,
                'paid_date' => null, 'redeem_points' => null,
            ]);
        }

        $messages = [
            'notes.max' => 'Follow-up notes cannot exceed 1000 characters',
            'image.required_if' => 'Upload Receipt is required when status is Full or Partial payment received',
            'image.mimes' => 'Only PDF, JPG, or PNG formats are allowed',
            'image.max' => 'File size must not exceed 2MB',
            'image.image' => 'Uploaded file must be a valid image or PDF',
            'services.required_if' => 'At least one service must be selected when status is Full or Partial payment received',
            'received_amount.required_if' => 'Received amount is required when status is Full or Partial payment received',
            'payment_method.required_if' => 'Payment method is required when status is Full or Partial payment received',
            'paid_date.required_if' => 'Paid date is required when status is Full or Partial payment received',
            'redeem_points.required_if' => 'Points to redeem is required when Acepoint Point Redeem is selected',
        ];

        // Check if this is an AJAX request (for quick status updates)
        $isAjaxRequest = $request->ajax() || $request->wantsJson();

        // Check if Acepoint payment method is selected or if vendor payment was selected
        $isAcepointPayment = $request->payment_method === 'Acepoint Point Redeem';
        $isVendorPayment = $request->payment_method === 'Paid Directly to Vendor';

        if ($isAjaxRequest && !in_array((int) $request->input('status'), [3, 4], true)) {
            // Simple validation for AJAX requests
            $validator = Validator::make($request->all(), [
                'notes' => [
                    'nullable',
                    'string',
                    'max:1000',
                    function ($attribute, $value, $fail) use ($request) {
                        if (
                            !$request->boolean('customer_not_picked_up')
                            && trim((string) $value) === ''
                        ) {
                            $fail('Follow-up notes are required unless Customer did not pick up is selected.');
                        }
                    },
                ],
                'status' => ['required', Rule::in(['keep', 0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11])],
                'next_followup_date' => 'nullable|date_format:Y-m-d H:i',
                'services' => 'nullable|array',
                'services.*' => 'exists:services,id',
                'extra_services' => 'nullable|array',
                'extra_services.*' => 'exists:extra_services,id',
                'number_of_passengers' => 'nullable|integer|min:1|max:100',
                'occasion' => 'nullable|string|max:255',
                'customer_not_picked_up' => ['nullable', 'boolean'],
            ]);

            if ($validator->fails()) {
                Log::error('Validation failed', $validator->errors()->toArray());
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first()
                ], 422);
            }
        } else {
            // Full validation for form submissions
            $validationRules = [
                'notes' => [
                    'nullable',
                    'string',
                    'max:1000',
                    function ($attribute, $value, $fail) use ($request) {
                        if (
                            !$request->boolean('customer_not_picked_up')
                            && trim((string) $value) === ''
                        ) {
                            $fail('Follow-up notes are required unless Customer did not pick up is selected.');
                        }
                    },
                ],
                'status' => ['required', Rule::in(['keep', 0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11])],
                'next_followup_date' => ['nullable', $isAjaxRequest ? 'date_format:Y-m-d H:i' : 'date_format:Y-m-d\TH:i'],
                'services' => [
                    'nullable',
                    'array',
                    Rule::requiredIf(function () use ($request, $preservePricing) {
                        return !$preservePricing
                            && in_array(
                                (int) $request->input('status'),
                                [
                                    LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                                    LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                                ],
                                true
                            );
                    }),
                ],
                'services.*' => 'exists:services,id',
                'extra_services' => 'nullable|array',
                'extra_services.*' => 'exists:extra_services,id',
                'service_details' => 'nullable|json',
                'service_amount' => 'nullable|numeric|min:0',
                'discount_amount' => 'nullable',
                'total_amount' => [
                    'nullable',
                    'required_if:pricing_action,revise',
                    'numeric',
                    'min:0',
                ],
                'received_amount' => [
                    'required_if:status,3,4',
                    'nullable',
                    'numeric',
                    'min:0',
                    // function ($attribute, $value, $fail) use ($request) {
                    //     $total = $request->input('total_amount');
                    //     if (!is_null($total) && !is_null($value) && $value > $total) {
                    //         $fail('Received amount cannot be greater than Total amount.');
                    //     }
                    // }
                ],
                'payment_method' => 'required_if:status,3,4|nullable|string',
                'redeem_points' => [
                    'required_if:payment_method,Acepoint Point Redeem',
                    'nullable',
                    'integer',
                    'min:1'
                ],
                'customer_not_picked_up' => ['nullable', 'boolean'],
                'pricing_action' => ['nullable', Rule::in(['preserve', 'revise'])],
            ];

            // Conditionally set image and paid_date validation based on payment method
            if ($isAcepointPayment) {
                // For Acepoint, image and paid_date are optional
                $validationRules['image'] = 'nullable|mimes:jpeg,png,jpg,pdf|max:2048';
                $validationRules['paid_date'] = 'nullable|date|before_or_equal:today';
            } elseif ($isVendorPayment) {
                // If Paid Directly to Vendor is selected, make image optional
                $validationRules['image'] = 'nullable|mimes:jpeg,png,jpg,pdf|max:2048';
                $validationRules['paid_date'] = 'required_if:status,3,4|nullable|date|before_or_equal:today';
                // Only allow operations OR accounts roles to use this payment method
                //$currentType = auth()->user()->userType->user_type ?? null;
                // $allowedVendorRoles = array_merge(\App\Models\UserType::OPERATIONS_ROLES, \App\Models\UserType::ACCOUNTS_ROLES);
                // if (!in_array($currentType, $allowedVendorRoles)) {
                //     return back()->withInput()->withErrors(['payment_method' => 'You do not have permission to select Paid Directly to Vendor']);
                // }
            } else {
                // For other payment methods, image and paid_date are required for payment statuses
                $validationRules['image'] = 'required_if:status,3,4|mimes:jpeg,png,jpg,pdf|max:2048';
                $validationRules['paid_date'] = 'required_if:status,3,4|nullable|date|before_or_equal:today';
            }

            $validator = Validator::make($request->all(), $validationRules, $messages);



$validator->after(function ($validator) use ($request, $preservePricing) {
    if ($preservePricing) {
        return;
    }

    $details = json_decode(
        (string) $request->input('service_details', ''),
        true
    );

    if (!is_array($details) || !array_is_list($details) || empty($details)) {
        $validator->errors()->add(
            'service_details',
            'Valid service pricing rows are required.'
        );
        return;
    }

    $selectedServices = array_map(
        'strval',
        (array) $request->input('services', [])
    );

    $selectedExtras = array_map(
        'strval',
        (array) $request->input('extra_services', [])
    );

    $expected = [];

    foreach ($selectedServices as $id) {
        if ($id !== '') {
            $key = 'service:' . $id;
            $expected[$key] = ($expected[$key] ?? 0) + 1;
        }
    }

    foreach ($selectedExtras as $id) {
        if ($id !== '') {
            $key = 'extra_service:' . $id;
            $expected[$key] = ($expected[$key] ?? 0) + 1;
        }
    }

    $actual = [];
    $originalTotal = 0.0;

    foreach ($details as $index => $detail) {
        $row = $index + 1;

        if (!is_array($detail)) {
            $validator->errors()->add(
                'service_details',
                "Row {$row}: Invalid pricing row."
            );
            continue;
        }

        $type = (string) ($detail['type'] ?? '');
        $id = (string) ($detail['id'] ?? '');

        if (!in_array($type, ['service', 'extra_service'], true)
            || $id === '') {
            $validator->errors()->add(
                'service_details',
                "Row {$row}: Invalid service or extra service."
            );
            continue;
        }

        $key = $type . ':' . $id;
        $actual[$key] = ($actual[$key] ?? 0) + 1;

        $original = $detail['original_amount'] ?? null;
        $final = $detail['final_amount'] ?? null;

        if (!is_numeric($original) || !is_numeric($final)) {
            $validator->errors()->add(
                'service_details',
                "Row {$row}: Original and Final Amount are required."
            );
            continue;
        }

        $original = (float) $original;
        $final = (float) $final;

        if (
            !is_finite($original) ||
            !is_finite($final) ||
            $original < 0 ||
            $final < 0 ||
            $final > $original
        ) {
            $validator->errors()->add(
                'service_details',
                "Row {$row}: Invalid Original or Final Amount."
            );
            continue;
        }

        $originalTotal += $original;
    }

    ksort($expected);
    ksort($actual);

    if ($expected !== $actual) {
        $validator->errors()->add(
            'service_details',
            'Every selected Service/Extra Service must have exactly one pricing row.'
        );
    }

    if (!$request->filled('service_amount')
        || !$request->filled('total_amount')) {
        $validator->errors()->add(
            'total_amount',
            'Original Total and Final Total are required.'
        );
        return;
    }

    if (
        !is_finite($originalTotal) ||
        abs(
            $originalTotal -
            (float) $request->input('service_amount')
        ) > 0.01
    ) {
        $validator->errors()->add(
            'service_amount',
            'Original Total does not match selected service rows.'
        );
    }

    $finalTotal = 0.0;

foreach ($details as $detail) {
    if (
        !is_array($detail) ||
        !is_numeric($detail['final_amount'] ?? null)
    ) {
        return;
    }

    $final = (float) $detail['final_amount'];

    if (!is_finite($final)) {
        return;
    }

    $finalTotal += $final;
}

if (
    $validator->errors()->isEmpty() &&
    $request->filled('total_amount') &&
    abs(
        round($finalTotal, 2) -
        round((float) $request->input('total_amount'), 2)
    ) > 0.001
) {
    $validator->errors()->add(
        'total_amount',
        'Final Total must match the sum of service Final Amounts.'
    );
}
});




            if ($validator->fails()) {
                // dd($validator->errors()->toArray());
                if ($isAjaxRequest) return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
                return back()->withErrors($validator)->withInput();
            }

            // Additional validation for Acepoint: Check if user has sufficient points
            if ($isAcepointPayment && $request->filled('redeem_points')) {
                $airpointsService = app(AirpointsIntegrationService::class);
                $client = $lead->client;

                if (!$client) {
                    return back()->withInput()->with('error', 'Client not found for this lead');
                }

                // Check user points in Airpoints
                $pointsCheck = $airpointsService->getUserPoints($client);

                if (!$pointsCheck['success']) {
                    $errMsg = $pointsCheck['message'] ?? 'User not found in Acepoint system. Please ensure the user is registered.';
                    return back()->withInput()->withErrors([
                        'redeem_points' => $errMsg
                    ]);
                }

                $availablePoints = $pointsCheck['points'] ?? 0;
                $requestedPoints = (int) $request->redeem_points;

                if ($requestedPoints > $availablePoints) {
                    return back()->withInput()->withErrors([
                        'redeem_points' => "Insufficient points. Available points: {$availablePoints}, Requested: {$requestedPoints}"
                    ]);
                }
            }
        }

        DB::beginTransaction();
        try {
            // Serialize note saves so Keep uses the current server-side status, not a stale form value.
            $lockedLead = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $pricingSnapshot = $preservePricing
                ? LeadFollowup::latestPricingSnapshot((string) $lead->id)
                : null;
            $previousStatus = LeadFollowup::query()
                ->where('lead_id', $lead->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->value('status');
            $statusToSave = $preserveStatus
                ? ($previousStatus === null ? LeadFollowup::STATUS_INITIATED : (int) $previousStatus)
                : (int) $request->status;

            if ($preservePricing && !$preserveStatus && in_array($statusToSave, [
                LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
            ], true) && ($pricingSnapshot === null || empty($this->normalizeIdList($pricingSnapshot->service_ids)))) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'pricing_action' => 'Save booking pricing and services before recording a payment.',
                ]);
            }

            if (!$preserveStatus) {
                app(LeadStatusTransitionService::class)->assertManualTransition(
                    $lead,
                    $request->user(),
                    $statusToSave,
                    $request->input('notes'),
                    $request->input('next_followup_date')
                );
            }

            $imagePath = null;
            if ($request->hasFile('image')) {
                $imagePath = $request->file('image')->store('followups', 'public');
            }

            $followedById = auth()->id();
            if (!Str::isUuid($followedById)) {
                throw new \Exception('Invalid user ID format');
            }

            // Ensure services and extra_services are arrays and filter out invalid values
            $services = $request->services ? array_filter($request->services) : [];
            $extraServices = $request->extra_services ? array_filter($request->extra_services) : [];

            // Validate that any selected extra services belong to selected services
            if (!empty($extraServices)) {
                $mappedExtraServiceIds = Service::whereIn('id', $services)
                    ->with('extraServices:id')
                    ->get()
                    ->flatMap(function ($service) {
                        return $service->extraServices->pluck('id');
                    })
                    ->unique()
                    ->values()
                    ->all();

                $invalidExtraIds = array_diff($extraServices, $mappedExtraServiceIds);
                if (!empty($invalidExtraIds)) {
                    throw new \Exception('Selected extra service(s) are not valid for the chosen service(s).');
                }
            }

            $leadUpdates = [];
            if ($request->has('number_of_passengers')) {
                $passengerInput = $request->input('number_of_passengers');
                $leadUpdates['number_of_passengers'] = $passengerInput !== null && $passengerInput !== ''
                    ? (int) $passengerInput
                    : null;
            }
            if ($request->has('occasion')) {
                $occasionInput = trim((string) $request->input('occasion'));
                $leadUpdates['occasion'] = $occasionInput !== '' ? $occasionInput : null;
            }
            if (!empty($leadUpdates)) {
                $lead->update(array_merge($leadUpdates, ['updated_at' => now()]));
            }


            if (!$preservePricing && !empty($services)
                && in_array($role, UserType::SALES_ROLES, true)
                && app(LeadStatusTransitionService::class)->salesPaymentRestrictionApplies($lead)) {
                $existingServiceIds = $this->normalizeIdList($lead->service_ids);
                $submittedServiceIds = array_values(array_unique(array_map('strval', $services)));
                sort($existingServiceIds);
                sort($submittedServiceIds);

                if ($existingServiceIds !== $submittedServiceIds) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'services' => 'Product and Service details are locked after payment approval.',
                    ]);
                }
            }

            if (!$preservePricing && !empty($services)) {
                $lead->update([
                    'service_ids' => json_encode(array_values($services)),
                    'updated_at' => now()
                ]);
            }

            // Calculate total amount with service-wise discounts
            $serviceAmount = 0;
            $extraServiceAmount = 0;
            $totalDiscount = 0;
            $serviceDetails = [];

            // Parse service_details from request (sent as JSON string from frontend)
            if ($request->has('service_details') && !empty($request->service_details)) {
                $serviceDetails = is_string($request->service_details)
                    ? json_decode($request->service_details, true)
                    : $request->service_details;
                $serviceDetails = is_array($serviceDetails) ? $serviceDetails : [];

                // The browser sends service_details for the visible payment rows.  Keep
                // the selected extra-service IDs authoritative as well: a Select2
                // catalogue refresh can otherwise leave a selected extra out of that
                // JSON despite it being present in extra_services[].
                if (!empty($serviceDetails) && !empty($extraServices)) {
                    $detailExtraIds = collect($serviceDetails)
                        ->filter(fn ($detail) => is_array($detail) && ($detail['type'] ?? null) === 'extra_service')
                        ->pluck('id')
                        ->filter()
                        ->map(fn ($id) => (string) $id)
                        ->all();

                    $selectedExtras = ExtraService::whereIn('id', $extraServices)
                        ->get(['id', 'extra_service', 'extra_service_amount'])
                        ->keyBy(fn (ExtraService $extraService) => (string) $extraService->id);

                    $extraParentServiceIds = Service::whereIn('id', $services)
                        ->with('extraServices:id')
                        ->get()
                        ->flatMap(function (Service $service) {
                            return $service->extraServices->mapWithKeys(
                                fn (ExtraService $extraService) => [(string) $extraService->id => (string) $service->id]
                            );
                        })
                        ->all();

                    foreach ($extraServices as $extraServiceId) {
                        $extraServiceId = (string) $extraServiceId;
                        if (in_array($extraServiceId, $detailExtraIds, true)) {
                            continue;
                        }

                        $extraService = $selectedExtras->get($extraServiceId);
                        if (!$extraService) {
                            continue;
                        }

                        $serviceDetails[] = [
                            'id' => $extraServiceId,
                            'type' => 'extra_service',
                            'parent_service_id' => $extraParentServiceIds[$extraServiceId] ?? null,
                            'name' => $extraService->extra_service,
                            'original_amount' => (float) $extraService->extra_service_amount,
                            'discount_amount' => 0,
                            'final_amount' => (float) $extraService->extra_service_amount,
                        ];
                    }
                }

                $detailServiceIds = array_values(array_unique(array_filter(array_merge(
                    $services,
                    collect($serviceDetails)->pluck('parent_service_id')->filter()->all(),
                    collect($serviceDetails)->where('type', 'service')->pluck('id')->filter()->all()
                ))));
                $serviceFeePercentsForDetails = !empty($detailServiceIds)
                    ? Service::whereIn('id', $detailServiceIds)->pluck('fees_percent', 'id')->toArray()
                    : [];
                $fallbackFeePercent = count($serviceFeePercentsForDetails) === 1
                    ? (float) reset($serviceFeePercentsForDetails)
                    : 0.0;

                // Calculate totals from service details
                foreach ($serviceDetails as &$detail) {
                    $detailType = $detail['type'] ?? null;
                    $detailId = (string) ($detail['id'] ?? '');
                    $parentServiceId = (string) ($detail['parent_service_id'] ?? '');
                    $hasStoredFeePercent = array_key_exists('fees_percent', $detail) || array_key_exists('gst_percent', $detail);
                    $feePercent = $hasStoredFeePercent
                        ? SalesAmountCalculator::normalizePercent($detail['fees_percent'] ?? $detail['gst_percent'] ?? 0)
                        : 0.0;

                    if (!$hasStoredFeePercent) {
                        if ($detailType === 'service' && $detailId !== '') {
                            $feePercent = SalesAmountCalculator::normalizePercent($serviceFeePercentsForDetails[$detailId] ?? 0);
                        } elseif ($detailType === 'extra_service') {
                            $feePercent = $parentServiceId !== ''
                                ? SalesAmountCalculator::normalizePercent($serviceFeePercentsForDetails[$parentServiceId] ?? 0)
                                : SalesAmountCalculator::normalizePercent($fallbackFeePercent);
                        }
                    }

                   $originalAmountForFees = (float) $detail['original_amount'];
                    $finalAmountForFees = (float) $detail['final_amount'];

                    $detail['discount_amount'] = round(
                        $originalAmountForFees - $finalAmountForFees,
                        2
                    );
                    unset($detail['gst_percent'], $detail['gst_amount'], $detail['amount_after_gst']);
                    $detail['fees_percent'] = $feePercent;
                    $detail['fees_amount'] = SalesAmountCalculator::feeAmount($finalAmountForFees, $feePercent);
                    $detail['amount_after_fees'] = SalesAmountCalculator::amountAfterFees($finalAmountForFees, $feePercent);
                    $detail['final_amount'] = $finalAmountForFees;

                    $serviceAmount += floatval($detail['original_amount'] ?? 0);
                    $totalDiscount += floatval($detail['discount_amount'] ?? 0);
                }
                unset($detail);
            } else {
                // Fallback: calculate from services and extra services if service_details not provided
                if (!empty($services)) {
                    $serviceAmount = Service::whereIn('id', $services)->sum('service_amount');
                }
                if (!empty($extraServices)) {
                    $extraServiceAmount = ExtraService::whereIn('id', $extraServices)->sum('extra_service_amount');
                }
                $serviceAmount += $extraServiceAmount;
            }

            // Total service amount before discount
            $calculatedServiceAmount = $serviceAmount;

            // Get discount from request (sum of individual discounts)
            $discountAmount = $totalDiscount;

            // Calculate final total: service_amount - discount
            $totalAmount = $calculatedServiceAmount - $discountAmount;

            // If the form submitted a manual total_amount (user edited total), respect it
            if ($request->filled('total_amount')) {
                try {
                    $submitted = floatval($request->input('total_amount'));
                    // Use submitted manual total (but ensure non-negative)
                    $totalAmount = max(0, $submitted);
                } catch (\Throwable $e) {
                    // ignore and keep calculated total
                    Log::warning('Invalid manual total_amount submitted: ' . $e->getMessage());
                }
            }

            // Ensure total is not negative as a final safeguard
            $totalAmount = max(0, $totalAmount);

            if ($preservePricing) {
                if ($pricingSnapshot !== null) {
                    $services = $pricingSnapshot->service_ids_array;
                    $savedQuote = json_decode($lockedLead->extra_service_quote ?? 'null', true);
                    $isPaymentEntry = !$preserveStatus && in_array($statusToSave, [
                        LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                    ], true);
                    $paymentPricing = $isPaymentEntry && ($savedQuote['snapshot_id'] ?? null) === $pricingSnapshot->id
                        ? new LeadFollowup($savedQuote)
                        : $pricingSnapshot;
                    $extraServices = $paymentPricing->extra_service_ids_array;
                    $serviceDetails = $paymentPricing->service_details_array;
                    $calculatedServiceAmount = $paymentPricing->service_amount;
                    $discountAmount = $paymentPricing->discount_amount;
                    $totalAmount = $paymentPricing->total_amount;
                } else {
                    $services = [];
                    $extraServices = [];
                    $serviceDetails = [];
                    $calculatedServiceAmount = null;
                    $discountAmount = null;
                    $totalAmount = null;
                }
            } elseif (
                $pricingAction === null &&
                $preserveStatus &&
                empty($services) &&
                empty($extraServices) &&
                !$request->filled('service_details') &&
                !$request->filled('total_amount')
            ) {
                $pricing = LeadFollowup::latestPricingSnapshot(
                    (string) $lead->id
                );

                if ($pricing !== null) {
                    $services = $pricing->service_ids_array;
                    $extraServices = $pricing->extra_service_ids_array;
                    $serviceDetails = $pricing->service_details_array;
                    $calculatedServiceAmount = $pricing->service_amount;
                    $discountAmount = $pricing->discount_amount;
                    $totalAmount = $pricing->total_amount;
                }
            }

            $customerNotPickedUp =
                $request->boolean(
                    'customer_not_picked_up'
                );

            $followupNote = trim(
                (string) $request->input(
                    'notes',
                    ''
                )
            );

            if (
                $customerNotPickedUp
                && $followupNote === ''
            ) {
                $followupNote = 'Customer did not pick up.';
            }

            $followup = LeadFollowup::create([
                'id' => Str::uuid(),
                'lead_id' => $lead->id,
                'next_followup_date' => $request->next_followup_date,
                'followup_note' => $followupNote,
                'status' => $statusToSave,
                'followed_by' => $followedById,
                'file' => $imagePath,
                'service_ids' => !empty($services) ? array_values($services) : null,
                'extra_service_ids' => !empty($extraServices) ? array_values($extraServices) : null,
                'service_amount' => $calculatedServiceAmount,
                'discount_amount' => $discountAmount,
                'service_details' => !empty($serviceDetails) ? array_values($serviceDetails) : null,
                'total_amount' => $totalAmount,
                'pricing_revision' => $pricingAction === 'revise'
                    ? true
                    : ($preservePricing && $pricingSnapshot !== null
                        ? false
                        : null),
                'received_amount' => $request->received_amount,
                'payment_method' => $request->payment_method,
                'paid_date' => $request->paid_date,
                'created_at' => now(),
                'updated_at' => now(),
                'contact_outcome' => $customerNotPickedUp
                    ? LeadFollowup::CONTACT_OUTCOME_NO_ANSWER
                    : null,
                'customer_not_picked_up' =>
                    $customerNotPickedUp,
            ]);

            app(KpiActivityRecorder::class)->recordSalesFollowup(
                $followup,
                $previousStatus,
                $request->user()
            );

            if (
                in_array((int) $request->status, [
                    LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                    LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                ], true)
                && $request->filled('received_amount')
                && $request->received_amount > 0
            ) {
                $paymentAudit = PaymentAuditTrail::create([
                    'id' => Str::uuid(),
                    'lead_followup_id' => $followup->id,
                    'paid_amount' => $request->received_amount,
                    'paid_date' => $request->paid_date ? \Carbon\Carbon::parse($request->paid_date)->format('Y-m-d H:i:s') : now(),
                    'payment_method' => $request->payment_method,
                    'narration' => 'Payment received in follow-up',
                    'payment_status' => $request->status,
                    'created_by' => auth()->id(),
                ]);

                app(ActivityAuditService::class)->record(
                    'payment',
                    (int) $request->status === LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED
                        ? 'full_payment_received'
                        : 'partial_payment_received',
                    $paymentAudit,
                    [],
                    [
                        'amount' => $paymentAudit->paid_amount,
                        'payment_type' => (int) $request->status === LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED ? 'full' : 'partial',
                        'status' => $paymentAudit->payment_status,
                    ],
                    [
                        'lead_id' => $lead->id,
                        'client_id' => $lead->client_id,
                        'followup_id' => $followup->id,
                    ]
                );

                // If payment method is Acepoint, redeem points from Airpoints system
                if ($isAcepointPayment && $request->filled('redeem_points')) {
                    try {
                        $airpointsService = app(AirpointsIntegrationService::class);
                        $client = $lead->client;

                        // Get the product from selected services
                        $product = null;
                        if (!empty($services)) {
                            // Get the first service and extract its product
                            $service = \App\Models\Service::whereIn('id', $services)->first();
                            if ($service && !empty($service->product_ids)) {
                                $productIds = is_array($service->product_ids) ? $service->product_ids : json_decode($service->product_ids, true);
                                if (!empty($productIds)) {
                                    $product = \App\Models\Product::whereIn('id', $productIds)->first();
                                }
                            }
                        }

                        // If no product found from services, get from lead's products
                        if (!$product) {
                            $leadProducts = $lead->products;
                            if ($leadProducts && $leadProducts->count() > 0) {
                                $product = $leadProducts->first();
                            }
                        }

                        // Final fallback to any product
                        if (!$product) {
                            $product = \App\Models\Product::first();
                        }

                        if (!$product) {
                            throw new \Exception('No product available for point redemption');
                        }

                        // Get service date from lead's ride segments
                        $serviceDate = null;
                        if ($lead->rideSegments && $lead->rideSegments->count() > 0) {
                            $firstRide = $lead->rideSegments->sortBy('from_date')->first();
                            $serviceDate = $firstRide->from_date ?
                                \Carbon\Carbon::parse($firstRide->from_date)->format('Y-m-d') :
                                null;

                            Log::info('Using service date from lead ride segment', [
                                'lead_id' => $lead->id,
                                'ride_id' => $firstRide->id,
                                'from_date' => $firstRide->from_date,
                                'service_date' => $serviceDate
                            ]);
                        }

                        // Fallback to paid_date or today if no ride segments
                        if (!$serviceDate) {
                            $serviceDate = $request->paid_date ? $request->paid_date : now()->format('Y-m-d');
                            Log::info('Using fallback service date', [
                                'lead_id' => $lead->id,
                                'paid_date' => $request->paid_date,
                                'service_date' => $serviceDate,
                                'source' => $request->paid_date ? 'paid_date' : 'today'
                            ]);
                        }

                        $pointsToRedeem = (int) $request->redeem_points;
                        $amountValue = (float) $request->received_amount;

                        $redeemResult = $airpointsService->redeemPoints(
                            $client,
                            $product,
                            $pointsToRedeem,
                            $amountValue,
                            $serviceDate
                        );

                        if ($redeemResult['success']) {
                            Log::info('Points redeemed successfully from Airpoints', [
                                'followup_id' => $followup->id,
                                'points' => $pointsToRedeem,
                                'amount' => $amountValue,
                                'redeem_id' => $redeemResult['redeem_id'] ?? null
                            ]);
                        } else {
                            Log::warning('Failed to redeem points from Airpoints', [
                                'followup_id' => $followup->id,
                                'points' => $pointsToRedeem,
                                'error' => $redeemResult['message'] ?? 'Unknown error'
                            ]);

                            // Rollback transaction if point redemption fails
                            DB::rollBack();

                            $errorMessage = $redeemResult['message'] ?? 'Unknown error occurred';

                            if ($isAjaxRequest) {
                                return response()->json([
                                    'success' => false,
                                    'message' => 'Failed to redeem points: ' . $errorMessage
                                ], 422);
                            } else {
                                return back()->withInput()->withErrors([
                                    'redeem_points' => 'Failed to redeem points: ' . $errorMessage
                                ]);
                            }
                        }
                    } catch (\Exception $e) {
                        Log::error('Exception during point redemption', [
                            'followup_id' => $followup->id,
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString()
                        ]);

                        // Rollback transaction on exception
                        DB::rollBack();

                        // Extract meaningful error message from exception
                        $errorMessage = $e->getMessage();
                        if (strpos($errorMessage, 'User not found in Airpoints system') !== false) {
                            $errorMessage = 'User not found in Acepoint system. Please ensure the user is registered in Acepoint.';
                        } elseif (strpos($errorMessage, 'Insufficient points') !== false) {
                            $errorMessage = $e->getMessage(); // Keep the specific insufficient points message
                        } elseif (strpos($errorMessage, 'HTTP request returned status code 404') !== false) {
                            $errorMessage = 'User not found in Acepoint system. Please ensure the user is registered in Acepoint.';
                        } else {
                            $errorMessage = 'Unable to process point redemption. Please try again or contact support.';
                        }

                        if ($isAjaxRequest) {
                            return response()->json([
                                'success' => false,
                                'message' => $errorMessage
                            ], 422);
                        } else {
                            return back()->withInput()->withErrors([
                                'redeem_points' => $errorMessage
                            ]);
                        }
                    }
                }
            }

            // Update the lead's next follow-up date
            if ($request->status == 2) { // Completed
                $lead->update([
                    'next_follow_up' => $request->next_followup_date
                ]);
            }

            if ($preservePricing && $pricingSnapshot && $lockedLead->extra_service_quote) {
                $currentExtraQuote = json_decode($lockedLead->extra_service_quote, true);
                if (($currentExtraQuote['snapshot_id'] ?? null) === $pricingSnapshot->id
                    && LeadFollowup::latestPricingSnapshot((string) $lead->id)?->id === $followup->id) {
                    $currentExtraQuote['snapshot_id'] = $followup->id;
                    $lockedLead->forceFill(['extra_service_quote' => json_encode($currentExtraQuote, JSON_THROW_ON_ERROR)])->save();
                }
            }

            DB::commit();

            if ($isAjaxRequest) {
                $statusMessages = [
                    0 => 'Initiated',
                    1 => 'Active',
                    2 => 'Cancelled',
                    3 => 'Full Payment Received',
                    4 => 'Partial Payment Received',
                    5 => 'Ride Completed',
                    10 => 'Sales Follow-up',
                    11 => 'Close Follow-up',
                ];
                $statusMessage = $statusMessages[$statusToSave] ?? 'Updated';

                return response()->json([
                    'success' => true,
                    'message' => "Lead $statusMessage successfully",
                    'data' => $followup
                ]);
            } else {
                return redirect()->route('admin.leads.follow-up.create', $lead->id)
                    ->with('success', 'Follow-up added successfully!');
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();

            if ($isAjaxRequest) {
                return response()->json([
                    'success' => false,
                    'message' => $e->validator->errors()->first(),
                ], 422);
            }

            return back()->withErrors($e->validator)->withInput();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Followup creation failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            if ($isAjaxRequest) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage()
                ], 500);
            } else {
                return back()->withInput()->with('error', 'Error adding follow-up: ' . $e->getMessage());
            }
        }
    }

    private function handleRideCompletionFollowup(
    Request $request,
    Lead $lead
) {
    try {
        if ($request->user()->authorizationRole() !== UserType::SUPER_ADMIN) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'status' => 'Only Super Admin or Owner can complete or restore a ride through Add Follow-up.',
            ]);
        }

        $validated = $request->validate([
    'notes' => 'required|string|max:1000',
    'completion_ride_id' => 'nullable|uuid',
     ]);

        $reason = trim($validated['notes']);

        app(LeadStatusTransitionService::class)
            ->assertManualTransition(
                $lead,
                $request->user(),
                LeadFollowup::STATUS_RIDE_COMPLETED,
                $reason,
                null
            );

        $hasHistoricalCompletion = $lead
            ->leadFollowups()
            ->where(
                'status',
                LeadFollowup::STATUS_RIDE_COMPLETED
            )
            ->exists();

       if (!$hasHistoricalCompletion) {

    $rides = \App\Models\LeadRide::query()
        ->where('lead_id', $lead->id)
        ->whereNull('cancelled_at')
        ->get();

    if ($rides->isEmpty()) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'completion_ride_id' =>
                'No active travel segment exists for this booking.',
        ]);
    }

    $selectedRideId = $validated['completion_ride_id'] ?? null;

    if ($selectedRideId) {
        $ride = $rides->firstWhere('id', $selectedRideId);
    } elseif ($rides->count() === 1) {
        $ride = $rides->first();
    } else {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'completion_ride_id' =>
                'Select the travel segment to complete.',
        ]);
    }

    if (!$ride) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'completion_ride_id' =>
                'The selected travel segment is invalid.',
        ]);
    }

    $completionRequest = clone $request;
    if ($request->isJson()) {
        $completionRequest->setJson(clone $request->json());
    }
    $completionRequest->attributes->set('completion_from_followup', true);
    $completionRequest->attributes->set('completion_lead_id', (string) $lead->id);
    $completionRequest->attributes->set('completion_segment_selected', $selectedRideId !== null);
    $completionRequest->replace([
        'status' => LeadFollowup::STATUS_RIDE_COMPLETED,
        'completion_reason' => $reason,
    ]);

    $response = app(
        \App\Http\Controllers\RideController::class
    )->updateRideStatus(
        $completionRequest,
        $ride->id
    );

    if ($request->ajax() || $request->expectsJson()) {
        return $response;
    }

    $result = $response->getData(true);

    if ($response->getStatusCode() >= 400) {
        return back()
            ->withInput()
            ->withErrors([
                'status' => $result['message']
                    ?? 'Unable to complete ride.',
            ]);
    }

    return redirect()
        ->route(
            'admin.leads.follow-up.create',
            $lead->id
        )
        ->with('success', $result['message'] ?? 'Ride completed successfully.');
}

        $followup = app(
            \App\Services\RideCompletionService::class
        )->restoreHistoricalCompletion(
            $lead,
            $request->user(),
            $reason
        );

        $message = 'Ride Completed status restored successfully.';

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $followup,
            ]);
        }

        return redirect()
            ->route(
                'admin.leads.follow-up.create',
                $lead->id
            )
            ->with('success', $message);

    } catch (\Illuminate\Validation\ValidationException $e) {

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => $e->validator->errors()->first(),
                'errors' => $e->errors(),
            ], 422);
        }

        return back()
            ->withErrors($e->validator)
            ->withInput();

    } catch (\Throwable $e) {

        Log::error('Ride completion follow-up failed', [
            'lead_id' => $lead->id,
            'error' => $e->getMessage(),
        ]);

        $message = 'Unable to update Ride Completed status.';

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => $message,
            ], 500);
        }

        return back()
            ->withInput()
            ->with('error', $message);
    }
}

    /**
     * Show the form for creating a follow-up for a specific lead
     */
    public function createLeadFollowUp(Lead $lead)
    {
            $this->abortUnlessCanAccessLead($lead);

        // The follow-up screen is also the lead workspace.  Load the edit data
        // here so users do not need to leave an active follow-up to correct it.
        $lead->loadMissing(['rideSegments', 'representative', 'client']);
        $workspaceProducts = Product::where('status', 1)->orderBy('product')->get();
        $workspaceServices = Service::where('status', 1)->orderBy('service')->get();
        $workspaceServiceProductMap = $workspaceServices->mapWithKeys(function (Service $service) {
            return [
                (string) $service->id => ProductController::serviceProductIds($service->getRawOriginal('product_ids')),
            ];
        })->all();
        $workspaceStaff = $this->getUsersInHierarchy();
        $workspaceCountries = Country::where('status', 1)->orderBy('name')->get();
        $workspaceCities = $lead->client?->country_id
            ? City::where('country_id', $lead->client->country_id)->where('status', 1)->orderBy('name')->get()
            : collect();
        $workspaceTrips = $lead->rideSegments()
        ->active()
        ->get()
        ->map(function ($segment) {
            return [
                'id' => $segment->id,
                'from_date' => $segment->from_date ? Carbon::parse($segment->from_date)->format('Y-m-d\\TH:i') : '',
                'to_date' => $segment->to_date ? Carbon::parse($segment->to_date)->format('Y-m-d\\TH:i') : '',
                'from_place' => $segment->from_place ?? '',
                'to_place' => $segment->to_place ?? '',
            ];
        })->values();

        if ($workspaceTrips->isEmpty()) {
            $workspaceTrips = collect([['id' => '', 'from_date' => '', 'to_date' => '', 'from_place' => '', 'to_place' => '']]);
        }

        $leadFollowupData = $this->buildLeadFollowupViewData($lead);
        $statusTransitionService = app(LeadStatusTransitionService::class);
        $currentRole = auth()->user()?->authorizationRole();
        $isSalesUser = in_array($currentRole, UserType::SALES_ROLES, true);
        $allowedStatusOptions = $statusTransitionService->allowedManualStatuses($lead, auth()->user());

        $clientInfo = $leadFollowupData['clientInfo'];
        $followups = $leadFollowupData['followups'];
        $latestFollowup = $leadFollowupData['latestFollowup'];
        $services = $leadFollowupData['services'];
        $allExtraServices = $leadFollowupData['allExtraServices'];
        $selectedServices = $leadFollowupData['selectedServiceIds'];
        $selectedExtraServices = $leadFollowupData['selectedExtraServiceIds'];
        $servicePrices = $leadFollowupData['servicePrices'];
        $serviceFeePercents = $leadFollowupData['serviceFeePercents'];
        $extraServicePrices = $leadFollowupData['extraServicePrices'];
        $serviceExtraServicesMap = $leadFollowupData['serviceExtraServicesMap'];
        $lastFollowupTotalAmount = $leadFollowupData['lastFollowupTotalAmount'];
        $lastFollowupServiceAmount = $leadFollowupData['lastFollowupServiceAmount'];
        $lastFollowupDiscountAmount = $leadFollowupData['lastFollowupDiscountAmount'];
        $lastFollowupServiceDetails = $leadFollowupData['lastFollowupServiceDetails'];
        $lastFollowupServiceIds = $leadFollowupData['lastFollowupServiceIds'];
        $lastFollowupExtraServiceIds = $leadFollowupData['lastFollowupExtraServiceIds'];

        // Debug log the final selections
        Log::info('Final service selections for lead follow-up:', [
            'lead_id' => $lead->id,
            'client_id' => $lead->client->id,
            'lead_service_ids' => $this->normalizeIdList($lead->service_ids),
            'has_latest_followup' => $latestFollowup ? true : false,
            'has_followup_with_amount' => $lastFollowupTotalAmount !== null,
            'selected_services' => $selectedServices,
            'selected_extra_services' => $selectedExtraServices
        ]);

        $latestAiScore =
    LeadAiScore::query()
        ->with(
            'previousScore'
        )
        ->where(
            'lead_id',
            $lead->id
        )
        ->orderByDesc(
            'created_at'
        )
        ->first();

        $leadAiScoringSetting =
            LeadAiScoringSetting::active();

        $aiBookedClosed =
            app(LeadAiCurrentFactsService::class)
                ->isBookedClosed($lead);

        return view('admin.pages.follow-ups.add-follow-up', [
            'clientInfo' => $clientInfo,
            'followups' => $followups,
            'client' => $lead->client,
            'lead' => $lead,
            'latestAiScore' =>
             $latestAiScore,
            'leadAiScoringSetting' =>
                $leadAiScoringSetting,
            'aiBookedClosed' => $aiBookedClosed,
            'services' => $services,
            'allExtraServices' => $allExtraServices,
            'selectedServices' => $selectedServices,
            'selectedExtraServices' => $selectedExtraServices,
            'servicePrices' => $servicePrices,
            'serviceFeePercents' => $serviceFeePercents,
            'lastFollowupTotalAmount' => $lastFollowupTotalAmount,
            'lastFollowupServiceAmount' => $lastFollowupServiceAmount,
            'lastFollowupDiscountAmount' => $lastFollowupDiscountAmount,
            'lastFollowupServiceDetails' => $lastFollowupServiceDetails,
            'lastFollowupServiceIds' => $lastFollowupServiceIds,
            'lastFollowupExtraServiceIds' => $lastFollowupExtraServiceIds,
            'extraServicePrices' => $extraServicePrices,
            'serviceExtraServicesMap' => $serviceExtraServicesMap,
            'workspaceProducts' => $workspaceProducts,
            'workspaceServices' => $workspaceServices,
            'workspaceServiceProductMap' => $workspaceServiceProductMap,
            'workspaceStaff' => $workspaceStaff,
            'workspaceCountries' => $workspaceCountries,
            'workspaceCities' => $workspaceCities,
            'workspaceTrips' => $workspaceTrips,
            'workspaceProductIds' => $this->normalizeIdList($lead->product_ids),
            'workspaceServiceIds' => $this->normalizeIdList($lead->service_ids),
            'allowedStatusOptions' => $allowedStatusOptions,
            // T-064: view key kept; value follows effective payments (voucher/ride-completed keep the lock).
            'hasApprovedPayment' => $statusTransitionService->salesPaymentRestrictionApplies($lead),
            'isSalesUser' => $isSalesUser,
        ]);
    }

    // public function getExtraServicesByServices(Request $request)
    // {
    //     try {
    //         $serviceIds = $request->input('service_ids', []);

    //         if (empty($serviceIds)) {
    //             return response()->json(['extra_services' => []]);
    //         }

    //         // Get extra services only for the selected services
    //         $services = Service::whereIn('id', $serviceIds)->with('extraServices')->get();

    //         $extraServices = [];
    //         foreach ($services as $service) {
    //             foreach ($service->extraServices as $extraService) {
    //                 $extraServices[] = [
    //                     'id' => $extraService->id,
    //                     'name' => $extraService->extra_service,
    //                     'amount' => $extraService->extra_service_amount,
    //                     'service_id' => $service->id,
    //                     'service_name' => $service->service
    //                 ];
    //             }
    //         }

    //         return response()->json([
    //             'extra_services' => $extraServices
    //         ]);

    //     } catch (\Exception $e) {
    //         Log::error("Error fetching services by products: " . $e->getMessage());
    //         return response()->json(['error' => 'Server error'], 500);
    //     }
    // }

    public function showImportForm()
    {
        return view('admin.pages.leads.import-leads');
    }


    public function importLeads(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'excel_file' => 'required_without:final_import|file|mimes:xlsx,xls,csv|max:10240', // 10MB max
            'filter_from_date' => 'nullable|date',
            'filter_to_date' => 'nullable|date|after_or_equal:filter_from_date',
        ], [
            'excel_file.required_without' => 'Please select an Excel file to import',
            'excel_file.mimes' => 'File must be in Excel format (xlsx, xls, or csv)',
            'excel_file.max' => 'File size cannot exceed 10MB',
            'filter_to_date.after_or_equal' => 'The to date must be after or equal to the from date',
        ]);

        // Handle final import from preview
        if ($request->has('final_import')) {
            return $this->handleFinalImport($request);
        }

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }

        // Handle preview request
        if ($request->has('preview')) {
            return $this->handlePreviewRequest($request);
        }

        // Handle direct import (existing functionality)
        try {
            $import = new LeadsImport();
            Excel::import($import, $request->file('excel_file'));

            $imported = $import->getImported();
            $skipped = $import->getSkipped();
            $errors = $import->getErrors();

            $message = "Import completed! {$imported} leads imported successfully";
            if ($skipped > 0) {
                $message .= ", {$skipped} leads skipped due to errors";
            }

            if (!empty($errors)) {
                session()->flash('import_errors', $errors);
            }

            return redirect()->route('admin.leads.import')
                ->with('success', $message)
                ->with('import_summary', [
                    'imported' => $imported,
                    'skipped' => $skipped,
                    'total' => $imported + $skipped
                ]);
        } catch (\Exception $e) {
            Log::error('Lead import failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return back()->with('error', 'Import failed: ' . $e->getMessage());
        }
    }

    /**
     * Handle preview request from Excel file
     */
    private function handlePreviewRequest(Request $request)
    {
        try {
            $file = $request->file('excel_file');
            $filterFromDate = $request->input('filter_from_date');
            $filterToDate = $request->input('filter_to_date');
            // Log incoming preview request so we can trace why logs may be missing
            try {
                Log::info('Preview request received', [
                    'file' => $file ? $file->getClientOriginalName() : null,
                    'filter_from_date' => $filterFromDate,
                    'filter_to_date' => $filterToDate,
                    'user_id' => auth()->id()
                ]);
            } catch (\Exception $e) {
                // Don't fail preview if logging has issues; record to error log
                Log::error('Failed to write preview request log: ' . $e->getMessage());
            }

            $previewData = $this->parseExcelForPreview($file, $filterFromDate, $filterToDate);
            // Log preview result size for easier debugging
            try {
                Log::info('Preview generated', ['rows' => is_array($previewData) ? count($previewData) : 0]);
            } catch (\Exception $e) {
                Log::error('Failed to write preview result log: ' . $e->getMessage());
            }

            // Get dropdown data
            $products = Product::select('id', 'product')->where('status', 1)->get();
            $allStaff = $this->getUsersInHierarchy();
            $services = Service::select('id', 'service')->where('status', 1)->get();

            // Filter staff for preview based on current user's role for Sales hierarchy
            try {
                $currentUser = auth()->user();
                $staff = $allStaff; // default

                if ($currentUser && $currentUser->userType) {
                    $role = $currentUser->userType->user_type;

                    // Normalize role strings for comparison
                    $roleNorm = trim(strtolower($role));

                    // Helper: get users by user_type names
                    $getByTypeNames = function (array $typeNames) {
                        return User::whereIn('user_type_id', function ($q) use ($typeNames) {
                            $q->select('id')->from('user_types')->whereIn('user_type', $typeNames);
                        })->where('status', 1)->get();
                    };

                    if ($roleNorm === strtolower(\App\Models\UserType::SALES_EXECUTIVE)) {
                        // Sales Executive: only self
                        $staff = collect([$currentUser]);
                    } elseif ($roleNorm === strtolower(\App\Models\UserType::SALES_MANAGER)) {
                        // Sales Manager: allow seeing other Sales Managers + Sales Executives
                        $staff = $getByTypeNames([\App\Models\UserType::SALES_MANAGER, \App\Models\UserType::SALES_EXECUTIVE]);
                    } elseif ($roleNorm === strtolower(\App\Models\UserType::SENIOR_SALES_MANAGER)) {
                        // Senior Sales Manager: get Senior Sales Manager + Sales Manager + Sales Executive
                        $staff = $getByTypeNames([\App\Models\UserType::SENIOR_SALES_MANAGER, \App\Models\UserType::SALES_MANAGER, \App\Models\UserType::SALES_EXECUTIVE]);
                    } else {
                        // Other roles: return all sales roles
                        $staff = $getByTypeNames(\App\Models\UserType::SALES_ROLES);
                    }
                }
            } catch (\Exception $e) {
                Log::error('Error filtering staff for preview: ' . $e->getMessage());
                $staff = $allStaff; // fallback to original
            }

            // Build product -> service mapping (product id => [service ids]) for front-end auto-selection
            $productServiceMap = [];
            foreach ($products as $p) {
                $productServiceMap[$p->id] = $this->getServicesForProducts([$p->id]);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'leads' => $previewData,
                    'products' => $products,
                    'services' => $services,
                    'product_service_map' => $productServiceMap,
                    'staff' => $staff
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Preview generation failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Preview failed: ' . $e->getMessage()
            ], 400);
        }
    }

    /**
     * Parse Excel file and return preview data
     */
    private function parseExcelForPreview($file, $filterFromDate = null, $filterToDate = null)
    {
        $collection = Excel::toCollection(null, $file)->first();
        $previewData = [];
        $headers = [];
        $phoneToPreviewIndices = []; // map cleaned phone => array of preview indices
        $seenUploadedNumbers = []; // track normalized numbers seen in uploaded file to remove duplicates
        // Basic log so we see parsing started
        try {
            Log::info('Parsing Excel for preview', [
                'file' => $file ? ($file->getClientOriginalName() ?? null) : null,
                'filter_from_date' => $filterFromDate,
                'filter_to_date' => $filterToDate,
                'rows' => $collection ? $collection->count() : 0
            ]);
        } catch (\Exception $e) {
            // ignore logging failures
        }

        foreach ($collection as $index => $row) {
            if ($index === 0) {
                // Store headers for reference
                $headers = $row->toArray();
                // Convert headers to lowercase with underscores
                $headers = array_map(function ($header) {
                    return strtolower(trim(str_replace([' ', '-'], '_', $header)));
                }, $headers);
                continue;
            }

            // Skip empty rows
            if ($this->isRowEmpty($row)) {
                continue;
            }

            // Convert row to associative array using headers
            $rowData = [];
            foreach ($headers as $colIndex => $header) {
                $rowData[$header] = $row[$colIndex] ?? '';
            }

            // Check if lead exists (by phone number within date range)
            $phoneNumber = $this->cleanPhoneNumber($rowData['phone_number'] ?? '');
            // Log the preview row phone info to help debug missing duplicate logs
            try {
                if (!empty($phoneNumber)) {
                    Log::info('Preview row phone detected', [
                        'cleaned_phone' => $phoneNumber,
                        'raw_phone' => $rowData['phone_number'] ?? null,
                        'preview_index' => count($previewData)
                    ]);
                } else {
                    Log::info('Preview row has no phone or empty after cleaning', [
                        'raw_phone' => $rowData['phone_number'] ?? null,
                        'preview_index' => count($previewData)
                    ]);
                }
            } catch (\Exception $e) {
                // ignore logging failures
            }
            $existingClient = null;
            $isExisting = false;
            $matchedLeads = [];

            // Normalize whatsapp number for deduplication
            $whatsappNumber = $this->cleanPhoneNumber($rowData['whatsapp_number'] ?? '');

            // Check for duplicates within uploaded file (by phone OR whatsapp). If a number has already
            // been processed, skip this row from preview entirely so only one appears.
            $duplicateFoundInUpload = false;
            if (!empty($phoneNumber)) {
                $key = 'p_' . $phoneNumber;
                if (isset($seenUploadedNumbers[$key])) {
                    $duplicateFoundInUpload = true;
                }
            }
            if (!$duplicateFoundInUpload && !empty($whatsappNumber)) {
                $key = 'w_' . $whatsappNumber;
                if (isset($seenUploadedNumbers[$key])) {
                    $duplicateFoundInUpload = true;
                }
            }

            if ($duplicateFoundInUpload) {
                // Log duplicate and skip adding to preview
                try {
                    Log::info('Skipping duplicate row in uploaded file for preview', [
                        'raw_phone' => $rowData['phone_number'] ?? null,
                        'raw_whatsapp' => $rowData['whatsapp_number'] ?? null,
                        'filter_from_date' => $filterFromDate,
                        'filter_to_date' => $filterToDate,
                        'file_row_index' => $index + 1
                    ]);
                } catch (\Exception $e) {
                    // ignore logging failures
                }
                // continue without adding to previewData
                continue;
            }

            if (!empty($phoneNumber)) {
                // Mark this number as seen for uploaded-file dedupe (so later rows are skipped)
                $seenUploadedNumbers['p_' . $phoneNumber] = true;
            }
            if (!empty($whatsappNumber)) {
                $seenUploadedNumbers['w_' . $whatsappNumber] = true;
            }

            // Track preview indices for this phone for duplicate-in-preview detection
            if (!empty($phoneNumber)) {
                if (!isset($phoneToPreviewIndices[$phoneNumber])) {
                    $phoneToPreviewIndices[$phoneNumber] = [];
                }
                $phoneToPreviewIndices[$phoneNumber][] = count($previewData); // use current length as index
            }

            if (!empty($phoneNumber)) {
                // Build query to check for existing leads within date range
                // Normalize stored contact_number in SQL by stripping non-digits so digits-only match works.
                $dbType = config('database.default');
                if ($dbType === 'pgsql') {
                    // Use regexp_replace available in Postgres to strip non-digits
                    $digitStripExpr = "regexp_replace(contact_number, '[^0-9]', '', 'g')";
                } else {
                    // Fallback for MySQL: remove common formatting characters
                    $digitStripExpr = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(contact_number, '+', ''), '-', ''), ' ', ''), '(', ''), ')')";
                }
                $clientQuery = Client::whereRaw("{$digitStripExpr} LIKE ?", ['%' . $phoneNumber . '%']);

                // If date filters are provided, check for leads within that range
                if ($filterFromDate || $filterToDate) {
                    $clientQuery->whereHas('leads', function ($query) use ($filterFromDate, $filterToDate) {
                        if ($filterFromDate) {
                            $query->where('created_at', '>=', Carbon::parse($filterFromDate)->startOfDay());
                        }
                        if ($filterToDate) {
                            $query->where('created_at', '<=', Carbon::parse($filterToDate)->endOfDay());
                        }
                    });
                } else {
                    // If no date filters, check if client has any leads
                    $clientQuery->whereHas('leads');
                }

                $existingClient = $clientQuery->first();
                $isExisting = $existingClient !== null;

                // If no existing client was found, log that fact for traceability
                if (!$isExisting) {
                    try {
                        Log::info('No existing client found for preview phone', [
                            'cleaned_phone' => $phoneNumber,
                            'raw_phone' => $rowData['phone_number'] ?? null,
                            'preview_index' => count($previewData),
                            'filter_from_date' => $filterFromDate,
                            'filter_to_date' => $filterToDate
                        ]);
                    } catch (\Exception $e) {
                        // ignore logging failures
                    }
                }

                // Log for debugging: include matched leads (id and created_at)
                if ($isExisting) {
                    try {
                        $leadQuery = $existingClient->leads();
                        if ($filterFromDate) {
                            $leadQuery->where('created_at', '>=', Carbon::parse($filterFromDate)->startOfDay());
                        }
                        if ($filterToDate) {
                            $leadQuery->where('created_at', '<=', Carbon::parse($filterToDate)->endOfDay());
                        }

                        $matchedLeads = $leadQuery->get(['id', 'created_at'])->map(function ($l) {
                            return [
                                'id' => $l->id,
                                'created_at' => $l->created_at ? $l->created_at->toDateTimeString() : null
                            ];
                        })->toArray();
                        // Include preview indices (if any) that have this phone number
                        $previewIndices = $phoneToPreviewIndices[$phoneNumber] ?? [];

                        Log::info("Duplicate found for phone: {$phoneNumber}", [
                            'filter_from_date' => $filterFromDate,
                            'filter_to_date' => $filterToDate,
                            'existing_client_id' => $existingClient->id,
                            'client_name' => $existingClient->name,
                            'existing_contact_number' => $existingClient->contact_number ?? null,
                            'matched_leads' => $matchedLeads,
                            'preview_indices' => $previewIndices,
                            'preview_raw_phone' => $rowData['phone_number'] ?? null,
                            'current_preview_index' => count($previewData)
                        ]);
                    } catch (\Exception $e) {
                        Log::error('Error logging duplicate leads: ' . $e->getMessage(), [
                            'phone' => $phoneNumber,
                            'client_id' => $existingClient->id ?? null
                        ]);
                    }
                }
            }

            // If existing, populate with database values
            if ($isExisting && $existingClient) {
                // Preserve any Excel-provided next_follow_up before we overwrite rowData with DB values
                $excelNextFollowUp = $rowData['next_follow_up'] ?? null;

                $existingLead = $existingClient->latestLead;
                $rowData = array_merge($rowData, [
                    'full_name' => $existingClient->name,
                    'email_address' => $existingClient->email ?? '',
                    'phone_number' => $existingClient->contact_number,
                    'whatsapp_number' => $existingClient->alternate_number ?? '',
                    'date_of_birth' => $existingClient->date_of_birth ? Carbon::parse($existingClient->date_of_birth)->format('Y-m-d') : '',
                    'address' => $existingClient->address ?? '',
                    'country' => $existingClient->country->name ?? '',
                    'city' => $existingClient->city->name ?? '',
                    'staff_representative' => $existingLead ? ($existingLead->representative->name ?? '') : '',
                    'number_of_passengers' => $existingLead ? $existingLead->number_of_passengers : 1,
                ]);

                if ($existingLead && $existingLead->rideSegments->count() > 0) {
                    $firstSegment = $existingLead->rideSegments->first();
                    $lastSegment = $existingLead->rideSegments->last();

                    $rowData = array_merge($rowData, [
                        'from_date' => $firstSegment->from_date,
                        'from_place' => $firstSegment->from_place ?? '',
                        'to_date' => $lastSegment->to_date,
                        'to_place' => $lastSegment->to_place ?? '',
                    ]);
                }

                // If the uploaded Excel provided a next_follow_up, preserve and format it for preview.
                // Otherwise fall back to the existing lead's latest followup date (if available).
                if (!empty($excelNextFollowUp)) {
                    $rowData['next_follow_up'] = $this->formatDateTime($excelNextFollowUp);
                } else {
                    $latestFollowup = null;
                    if ($existingLead) {
                        try {
                            $latestFollowup = $existingLead->leadFollowups()->orderByDesc('next_followup_date')->first();
                        } catch (\Exception $e) {
                            $latestFollowup = null;
                        }
                    }
                    $rowData['next_follow_up'] = ($latestFollowup && $latestFollowup->next_followup_date) ? $latestFollowup->next_followup_date->format('Y-m-d H:i:s') : '';
                }
            } else {
                // Clean and format the Excel data for new leads
                $rowData['phone_number'] = $this->formatPhoneNumber($rowData['phone_number'] ?? '');
                $rowData['whatsapp_number'] = $this->formatPhoneNumber($rowData['whatsapp_number'] ?? '');
                $rowData['date_of_birth'] = $this->formatDate($rowData['date_of_birth'] ?? '');
                $rowData['from_date'] = $this->formatDateTime($rowData['from_date'] ?? '');
                $rowData['to_date'] = $this->formatDateTime($rowData['to_date'] ?? '');
                $rowData['next_follow_up'] = $this->formatDateTime($rowData['next_follow_up'] ?? '');
            }

            $rowData['existing'] = $isExisting;
            // Attach matched leads details to the preview row so frontend can display them
            $rowData['matched_leads'] = $matchedLeads;
            $previewData[] = $rowData;
        }

        // Log any phone numbers that appeared multiple times in the uploaded file (for traceability)
        foreach ($phoneToPreviewIndices as $phone => $indices) {
            if (count($indices) > 1) {
                try {
                    Log::info('Duplicate phone present in uploaded file (after dedupe):', [
                        'phone' => $phone,
                        'preview_indices' => $indices,
                        'filter_from_date' => $filterFromDate,
                        'filter_to_date' => $filterToDate,
                    ]);
                } catch (\Exception $e) {
                    // ignore logging failures
                }

                // // mark each preview row that shares this phone
                // foreach ($indices as $i) {
                //     if (isset($previewData[$i])) {
                //         $previewData[$i]['preview_duplicate'] = true;
                //     }
                // }
            }
        }

        return $previewData;
    }

    /**
     * Handle final import from selected preview data
     */
    private function handleFinalImport(Request $request)
    {
        try {
            $selectedLeads = json_decode($request->input('selected_leads'), true);

            if (empty($selectedLeads)) {
                return back()->with('error', 'No leads selected for import');
            }

            $maxSyncImportRows = 500;
            if (count($selectedLeads) > $maxSyncImportRows) {
                return back()->with('error', "You selected more than {$maxSyncImportRows} rows. Please split the import or use queued import.");
            }

            $imported = 0;
            $skipped = 0;
            $skippedDuplicates = 0;
            $skippedErrors = 0;
            $errors = [];
            $skippedReasons = []; // detailed reasons for skipped rows

            $seenImportNumbers = []; // track numbers seen during this final import to avoid duplicates
            foreach ($selectedLeads as $index => $leadData) {
                try {
                    // Note: do not auto-skip preview-marked existing rows here.
                    // The user requested that duplicate rows should be importable; only respect the user's checkbox selection.

                    DB::beginTransaction();
                    $result = $this->processLeadData($leadData, $index + 1, $seenImportNumbers);
                    if ($result === 'duplicate') {
                        $skipped++;
                        $skippedDuplicates++;
                        continue;
                    }
                    DB::commit();
                    $imported++;
                } catch (\Exception $e) {
                    DB::rollBack();
                    $skipped++;
                    $skippedErrors++;
                    $errMsg = "Lead " . ($index + 1) . ": " . $e->getMessage();
                    $errors[] = $errMsg;
                    $skippedReasons[] = $errMsg . "; Row data: " . (isset($leadData['full_name']) ? $leadData['full_name'] : 'n/a') . "; phone: " . ($leadData['phone_number'] ?? 'n/a');
                    Log::error("Import error on lead " . ($index + 1) . ": " . $e->getMessage(), [
                        'lead_data' => $leadData
                    ]);
                }
            }

            $message = "Import completed! {$imported} leads imported successfully.";
            $message .= " Skipped: {$skipped} (duplicates: {$skippedDuplicates}, errors: {$skippedErrors})";

            // Always pass import_errors in redirect so the Blade can display them if present
            return redirect()->route('admin.leads.import')
                ->with('success', $message)
                ->with('import_summary', [
                    'imported' => $imported,
                    'skipped' => $skipped,
                    'total' => $imported + $skipped,
                    'skipped_duplicates' => $skippedDuplicates,
                    'skipped_errors' => $skippedErrors
                ])
                ->with('import_errors', $errors)
                ->with('skipped_reasons', $skippedReasons);
        } catch (\Exception $e) {
            Log::error('Final import failed: ' . $e->getMessage());
            return back()->with('error', 'Import failed: ' . $e->getMessage());
        }
    }

    /**
     * Process individual lead data
     */
    private function processLeadData($leadData, $rowNumber, array &$seenImportNumbers = [])
    {
        // Validate required fields
        if (empty(trim($leadData['full_name'] ?? ''))) {
            throw new \Exception("Full Name is required");
        }

        if (empty(trim($leadData['phone_number'] ?? ''))) {
            throw new \Exception("Phone Number is required");
        }

        // Country is now optional
        // if (empty(trim($leadData['country'] ?? ''))) {
        //     throw new \Exception("Country is required");
        // }

        // Service and staff are optional during import; we'll try to resolve them below

        // Find or create country (only if country is provided)
        $country = null;
        if (!empty(trim($leadData['country'] ?? ''))) {
            $country = Country::where('name', 'LIKE', '%' . trim($leadData['country']) . '%')->first();
            if (!$country) {
                throw new \Exception("Country '{$leadData['country']}' not found");
            }
        }

        // Find or create city (only if country is provided)
        $city = null;
        if (!empty($leadData['city']) && $country) {
            $city = City::where('name', 'LIKE', '%' . trim($leadData['city']) . '%')
                ->where('country_id', $country->id)
                ->first();
        }

        // Find service (attempt), may be resolved from product if not provided
        $service = null;
        if (!empty(trim($leadData['service'] ?? ''))) {
            $service = Service::where('service', 'LIKE', '%' . trim($leadData['service']) . '%')->first();
        }

        // Find product(s)
        $productIds = [];
        if (!empty(trim($leadData['product'] ?? ''))) {
            // product field may include product name(s) or product id(s) depending on front-end
            $productNames = array_map('trim', explode(',', trim($leadData['product'])));
            foreach ($productNames as $productName) {
                if (!empty($productName)) {
                    // Try to find by product name first
                    $product = Product::where('product', 'LIKE', '%' . $productName . '%')->first();
                    if ($product) {
                        $productIds[] = $product->id;
                        continue;
                    }
                    // As a fallback, if the front-end passed an id string, try to find by id
                    try {
                        if (Str::isUuid($productName)) {
                            $productObj = Product::find($productName);
                            if ($productObj) $productIds[] = $productObj->id;
                        }
                    } catch (\Exception $e) {
                        // ignore
                    }
                }
            }
        }

        // Find staff representative. If not found, default to authenticated user (if any) or null.
        $staff = null;
        if (!empty(trim($leadData['staff_representative'] ?? ''))) {
            $staff = User::where('name', 'LIKE', '%' . trim($leadData['staff_representative']) . '%')->first();
        }

if (!$staff) {
    try {
        $authUser = auth()->user();
        if ($authUser) {
            $staff = $authUser;
        }
    } catch (\Exception $e) {
        // ignore auth errors and keep staff null
    }
}

$this->abortUnlessRepresentativeInScope($staff ? $staff->id : null);

// Normalize phone and whatsapp for deduplication within this import batch

        // Normalize phone and whatsapp for deduplication within this import batch
        $normalizedPhoneDigits = $this->cleanPhoneNumber($leadData['phone_number'] ?? '');
        $normalizedWhatsappDigits = $this->cleanPhoneNumber($leadData['whatsapp_number'] ?? '');

        // If this number has already been imported in this run, skip and count as duplicate
        if (!empty($normalizedPhoneDigits)) {
            if (isset($seenImportNumbers['p_' . $normalizedPhoneDigits])) {
                // Return a marker so caller can handle duplicate counting
                return 'duplicate';
            }
        }
        if (!empty($normalizedWhatsappDigits)) {
            if (isset($seenImportNumbers['w_' . $normalizedWhatsappDigits])) {
                return 'duplicate';
            }
        }
        $searchDigits = $this->cleanPhoneNumber($leadData['phone_number']);
        $client = null;
        if (!empty($searchDigits)) {
            $dbType = config('database.default');
            if ($dbType === 'pgsql') {
                $digitStripExpr = "regexp_replace(contact_number, '[^0-9]', '', 'g')";
            } else {
                $digitStripExpr = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(contact_number, '+', ''), '-', ''), ' ', ''), '(', ''), ')')";
            }
            $client = Client::whereRaw("{$digitStripExpr} LIKE ?", ['%' . $searchDigits . '%'])->first();

            try {
                Log::info('Client lookup by digits', [
                    'search_digits' => $searchDigits,
                    'db_driver' => $dbType,
                    'used_expr' => $digitStripExpr,
                    'found_client_id' => $client->id ?? null,
                    'found_contact_number' => $client->contact_number ?? null
                ]);
            } catch (\Exception $e) {
                // ignore logging failures
            }
        }

        if (!$client) {
            // Create new client
            $client = Client::create([
                'id' => Str::uuid(),
                'name' => trim($leadData['full_name']),
                'email' => trim($leadData['email_address'] ?? ''),
                'contact_number' => trim($leadData['phone_number']),
                'alternate_number' => trim($leadData['whatsapp_number'] ?? '') ?: null,
                'date_of_birth' => $this->parseDate($leadData['date_of_birth'] ?? null),
                'address' => trim($leadData['address'] ?? ''),
                'city_id' => $city ? $city->id : null,
                'country_id' => $country ? $country->id : null,
                'status' => 1,
                'created_by' => auth()->id(),
            ]);
        }

        // Mark numbers as seen for this import so subsequent rows are skipped
        if (!empty($normalizedPhoneDigits)) {
            $seenImportNumbers['p_' . $normalizedPhoneDigits] = true;
        }
        if (!empty($normalizedWhatsappDigits)) {
            $seenImportNumbers['w_' . $normalizedWhatsappDigits] = true;
        }

        // Create lead
        $serviceIds = [];
        // If a service was provided/resolved, add it
        if ($service) {
            $serviceIds[] = $service->id;
        }

        // If product(s) selected, add services associated with those products
        if (!empty($productIds)) {
            $productServices = $this->getServicesForProducts($productIds);
            $serviceIds = array_unique(array_merge($serviceIds, $productServices));
        }

        // If still no services found, leave serviceIds empty (lead will be created without service_ids)

        $lead = Lead::create([
            'id' => Str::uuid(),
            'client_id' => $client->id,
            'representative_user_id' => $staff ? $staff->id : null,
            'service_ids' => !empty($serviceIds) ? json_encode($serviceIds) : null,
            'product_ids' => !empty($productIds) ? json_encode($productIds) : null,
            'number_of_passengers' => (int)($leadData['number_of_passengers'] ?? 1),
            'description' => "Imported lead from Excel preview",
        ]);

        // Create trip segment
        $fromDate = $this->parseDateTime($leadData['from_date'] ?? null);
        $toDate = $this->parseDateTime($leadData['to_date'] ?? null);

        if ($fromDate) {
            $computedToDate = $toDate ?: $fromDate;
            LeadRide::create([
                'id' => Str::uuid(),
                'lead_id' => $lead->id,
                'from_date' => $fromDate,
                'to_date' => $computedToDate,
                'from_place' => trim($leadData['from_place'] ?? ''),
                'to_place' => trim($leadData['to_place'] ?? ''),
            ]);
        }

        // Create follow-up
        $nextFollowUp = $this->parseDateTime($leadData['next_follow_up'] ?? null);
        if (!$nextFollowUp) {
            $nextFollowUp = now()->addDays(7)->format('Y-m-d H:i:s');
        }

        LeadFollowup::create([
            'id' => Str::uuid(),
            'lead_id' => $lead->id,
            'next_followup_date' => $nextFollowUp,
            'followup_note' => 'Lead imported from Excel file via preview',
            'followed_by' => auth()->id(),
            'status' => '1',
        ]);
    }

    /**
     * Check if a row is empty
     */
    private function isRowEmpty($row)
    {
        $rowArray = $row->toArray();
        foreach ($rowArray as $value) {
            if (!empty(trim($value))) {
                return false;
            }
        }
        return true;
    }

    /**
     * Get services for products
     */
    private function getServicesForProducts($productIds)
    {
        if (empty($productIds)) {
            return [];
        }

        try {
            $services = [];
            foreach ($productIds as $productId) {
                $productServices = DB::table('services')
                    ->select('id')
                    ->where('product_ids', 'like', '%"' . $productId . '"%')
                    ->pluck('id')
                    ->toArray();

                $services = array_merge($services, $productServices);
            }
            return array_unique($services);
        } catch (\Exception $e) {
            Log::warning('Failed to fetch services for products: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Clean phone number for comparison
     */
    private function cleanPhoneNumber($phoneNumber)
    {
        return preg_replace('/[^0-9]/', '', $phoneNumber);
    }

    /**
     * Format phone number
     */
    private function formatPhoneNumber($phoneNumber)
    {
        if (empty($phoneNumber)) {
            return null;
        }

        $cleaned = preg_replace('/[^\d+]/', '', trim($phoneNumber));

        if (str_starts_with($cleaned, '+91')) {
            $number = substr($cleaned, 3);
            return '+91-' . $number;
        } elseif (str_starts_with($cleaned, '+1')) {
            $number = substr($cleaned, 2);
            return '+1-' . $number;
        } elseif (str_starts_with($cleaned, '+')) {
            return $cleaned;
        } else {
            return '+91-' . $cleaned;
        }
    }

    /**
     * Format date
     */
    private function formatDate($date)
    {
        if (empty($date)) {
            return null;
        }

        try {
            // If it's already a DateTime object
            $appTz = config('app.timezone') ?: date_default_timezone_get();
            if ($date instanceof \DateTimeInterface) {
                return Carbon::instance($date)->setTimezone($appTz)->format('Y-m-d');
            }

            // If Excel stores it as a numeric serial
            if (is_numeric($date)) {
                try {
                    $dt = ExcelDate::excelToDateTimeObject((float) $date);
                    $appTz = config('app.timezone') ?: date_default_timezone_get();
                    $local = Carbon::createFromFormat('Y-m-d H:i:s', $dt->format('Y-m-d H:i:s'), $appTz);
                    return $local->format('Y-m-d');
                } catch (\Exception $e) {
                    // fall-through to string parsing
                }
            }

            // Try common formats (day-first then ISO)
            $formats = [
                'd-m-Y H:i',
                'd-m-Y H:i:s',
                'd-m-Y',
                'Y-m-d H:i',
                'Y-m-d H:i:s',
                'Y-m-d',
                'd/m/Y H:i',
                'd/m/Y H:i:s',
                'd/m/Y',
                'm/d/Y H:i',
                'm/d/Y',
            ];

            foreach ($formats as $fmt) {
                try {
                    $c = Carbon::createFromFormat($fmt, trim((string)$date));
                    if ($c !== false) {
                        return $c->setTimezone($appTz)->format('Y-m-d');
                    }
                } catch (\Exception $e) {
                    // try next format
                }
            }

            // Last resort: let Carbon try to parse intelligently
            return Carbon::parse((string)$date)->setTimezone($appTz)->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Format datetime
     */
    private function formatDateTime($datetime)
    {
        if (empty($datetime)) {
            return null;
        }

        try {
            // If it's already a DateTime object
            $appTz = config('app.timezone') ?: date_default_timezone_get();
            if ($datetime instanceof \DateTimeInterface) {
                return Carbon::instance($datetime)->setTimezone($appTz)->format('Y-m-d\TH:i');
            }

            // If Excel provided a numeric serial date
            if (is_numeric($datetime)) {
                try {
                    $dt = ExcelDate::excelToDateTimeObject((float) $datetime);
                    $appTz = config('app.timezone') ?: date_default_timezone_get();
                    $local = Carbon::createFromFormat('Y-m-d H:i:s', $dt->format('Y-m-d H:i:s'), $appTz);
                    return $local->format('Y-m-d\TH:i');
                } catch (\Exception $e) {
                    // fall-through to string parsing
                }
            }

            // Try common formats (day-first then ISO)
            $formats = [
                'd-m-Y H:i',
                'd-m-Y H:i:s',
                'd-m-Y',
                'Y-m-d H:i',
                'Y-m-d H:i:s',
                'Y-m-d',
                'd/m/Y H:i',
                'd/m/Y H:i:s',
                'm/d/Y H:i',
                'm/d/Y',
            ];

            foreach ($formats as $fmt) {
                try {
                    $c = Carbon::createFromFormat($fmt, trim((string)$datetime));
                    if ($c !== false) {
                        return $c->setTimezone($appTz)->format('Y-m-d\TH:i');
                    }
                } catch (\Exception $e) {
                    // try next
                }
            }

            // Last attempt: flexible parsing
            return Carbon::parse((string)$datetime)->setTimezone($appTz)->format('Y-m-d\TH:i');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Parse date for database storage
     */
    private function parseDate($date)
    {
        if (empty($date)) {
            return null;
        }

        try {
            // If it's already a DateTime object
            if ($date instanceof \DateTimeInterface) {
                return Carbon::instance($date)->format('Y-m-d');
            }

            // If Excel stores it as a numeric serial
            if (is_numeric($date)) {
                try {
                    $dt = ExcelDate::excelToDateTimeObject((float) $date);
                    $appTz = config('app.timezone') ?: date_default_timezone_get();
                    $local = Carbon::createFromFormat('Y-m-d H:i:s', $dt->format('Y-m-d H:i:s'), $appTz);
                    return $local->format('Y-m-d');
                } catch (\Exception $e) {
                    // fall-through to string parsing
                }
            }

            // Try common formats (day-first then ISO)
            $formats = [
                'd-m-Y H:i',
                'd-m-Y H:i:s',
                'd-m-Y',
                'Y-m-d H:i',
                'Y-m-d H:i:s',
                'Y-m-d',
                'd/m/Y H:i',
                'd/m/Y H:i:s',
                'd/m/Y',
                'm/d/Y H:i',
                'm/d/Y',
            ];

            foreach ($formats as $fmt) {
                try {
                    $c = Carbon::createFromFormat($fmt, trim((string)$date));
                    if ($c !== false) {
                        return $c->format('Y-m-d');
                    }
                } catch (\Exception $e) {
                    // try next format
                }
            }

            // Last resort: let Carbon try to parse intelligently
            return Carbon::parse((string)$date)->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Parse datetime for database storage
     */
    private function parseDateTime($datetime)
    {
        if (empty($datetime)) {
            return null;
        }

        try {
            // If it's already a DateTime object
            if ($datetime instanceof \DateTimeInterface) {
                return Carbon::instance($datetime)->format('Y-m-d H:i:s');
            }

            // If Excel provided a numeric serial date
            if (is_numeric($datetime)) {
                try {
                    $dt = ExcelDate::excelToDateTimeObject((float) $datetime);
                    $appTz = config('app.timezone') ?: date_default_timezone_get();
                    $local = Carbon::createFromFormat('Y-m-d H:i:s', $dt->format('Y-m-d H:i:s'), $appTz);
                    return $local->format('Y-m-d H:i:s');
                } catch (\Exception $e) {
                    // fall-through to string parsing
                }
            }

            // Try common formats (day-first then ISO)
            $formats = [
                'd-m-Y H:i',
                'd-m-Y H:i:s',
                'd-m-Y',
                'Y-m-d H:i',
                'Y-m-d H:i:s',
                'Y-m-d',
                'd/m/Y H:i',
                'd/m/Y H:i:s',
                'm/d/Y H:i',
                'm/d/Y',
            ];

            foreach ($formats as $fmt) {
                try {
                    $c = Carbon::createFromFormat($fmt, trim((string)$datetime));
                    if ($c !== false) {
                        return $c->format('Y-m-d H:i:s');
                    }
                } catch (\Exception $e) {
                    // try next
                }
            }

            // Last attempt: flexible parsing
            return Carbon::parse((string)$datetime)->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Download sample Excel file for lead import
     */
    public function downloadSampleExcel()
    {
        try {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();

            // Set headers
            $headers = [
                'A1' => 'Full Name',
                'B1' => 'Email Address',
                'C1' => 'Phone Number',
                'D1' => 'WhatsApp Number',
                'E1' => 'Date of Birth',
                'F1' => 'Address',
                'G1' => 'Country',
                'H1' => 'City',
                'I1' => 'Service',
                'J1' => 'Product',
                'K1' => 'Number of Passengers',
                'L1' => 'From Date',
                'M1' => 'From Place',
                'N1' => 'To Date',
                'O1' => 'To Place',
                'P1' => 'Next Follow-up',
                'Q1' => 'Staff Representative'
            ];

            foreach ($headers as $cell => $value) {
                $sheet->setCellValue($cell, $value);
                $sheet->getStyle($cell)->getFont()->setBold(true);
                $sheet->getStyle($cell)->getFill()
                    ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('E2E8F0');
            }

            // Add sample data
            $sampleData = [
                [
                    'John Doe',
                    'john.doe@example.com',
                    '+91-9876543210',
                    '+91-9876543210',
                    '1990-01-15',
                    '123 Main Street, Downtown',
                    'India',
                    'Mumbai',
                    'Private Jet Charter',
                    'Helicopter',
                    '4',
                    '2025-09-01 10:00',
                    'Mumbai Airport',
                    '2025-09-01 14:00',
                    'Delhi Airport',
                    '2025-08-15 09:00',
                    'John Smith'
                ],
                [
                    'Jane Smith',
                    'jane.smith@example.com',
                    '+1-5551234567',
                    '+1-5551234567',
                    '1985-05-20',
                    '456 Oak Avenue, Business District',
                    'United States',
                    'New York',
                    'Helicopter Service',
                    'Private Island',
                    '2',
                    '2025-09-10 08:00',
                    'JFK Airport',
                    '2025-09-10 12:00',
                    'LAX Airport',
                    '2025-08-20 14:00',
                    'Sarah Wilson'
                ]
            ];

            $row = 2;
            foreach ($sampleData as $data) {
                $col = 'A';
                foreach ($data as $value) {
                    $sheet->setCellValue($col . $row, $value);
                    $col++;
                }
                $row++;
            }

            // Auto-resize columns
            foreach (range('A', 'Q') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

            // Add instructions sheet
            $instructionsSheet = $spreadsheet->createSheet();
            $instructionsSheet->setTitle('Instructions');

            $instructions = [
                'LEAD IMPORT INSTRUCTIONS',
                '',
                '1. Fill in all required fields marked with * in the sample data sheet',
                '2. Required fields: Full Name, Phone Number, Country, Service, Staff Representative, Number of Passengers, From Date, From Place, To Date, To Place',
                '3. Optional fields: Email Address, WhatsApp Number, Date of Birth, Address, City, Product, Next Follow-up',
                '4. Date formats: Use YYYY-MM-DD for dates, YYYY-MM-DD HH:MM for date-time',
                '5. Phone numbers: Include country code (e.g., +91-9876543210)',
                '6. Country and City: Must match existing entries in the system',
                '7. Service: Must match existing service names in the system',
                '8. Product: Optional - can be single product or multiple products separated by commas',
                '9. Each product must have at least one service mapped to it',
                '10. Staff Representative: Must match existing staff member names',
                '11. Number of Passengers: Must be a positive integer',
                '12. From Date and To Date: Must be valid date-time in the future',
                '13. From Place and To Place: Must be valid locations',
                '',
                'FIELD DESCRIPTIONS:',
                '• Full Name: Complete name of the client (Required)',
                '• Email Address: Valid email address (Optional)',
                '• Phone Number: Primary contact number with country code (Required)',
                '• WhatsApp Number: WhatsApp contact number (Optional)',
                '• Date of Birth: Client\'s birth date (Optional)',
                '• Address: Complete address (Optional)',
                '• Country: Country name (must exist in system) (Optional)',
                '• City: City name (will be created if doesn\'t exist) (Optional)',
                '• Service: Service name (must exist in system) (Required)',
                '• Product: Product name(s) - single or comma-separated (Optional)',
                '  Example: "Helicopter" or "Helicopter, Private Island"',
                '  Note: Each product must have services mapped to it',
                '• Number of Passengers: Total passengers for the trip (Required)',
                '• From Date: Departure date and time (Required)',
                '• From Place: Departure location (Required)',
                '• To Date: Arrival date and time (Required)',
                '• To Place: Arrival location (Required)',
                '• Next Follow-up: Next follow-up date and time (Optional)',
                '• Staff Representative: Assigned staff member name (Required)',
                '',
                'PRODUCT FIELD NOTES:',
                '• Products are optional but recommended for better service mapping',
                '• You can specify multiple products separated by commas',
                '• Each product must have at least one service mapped to it',
                '• Products with no service mappings will cause import errors',
                '• Services associated with products will be automatically added to the lead',
                '',
                'NOTE: If any row has errors, it will be skipped and reported in the import summary.'
            ];

            $instructionRow = 1;
            foreach ($instructions as $instruction) {
                $instructionsSheet->setCellValue('A' . $instructionRow, $instruction);
                if ($instructionRow === 1) {
                    $instructionsSheet->getStyle('A' . $instructionRow)->getFont()->setBold(true)->setSize(14);
                }
                $instructionRow++;
            }

            $instructionsSheet->getColumnDimension('A')->setWidth(80);

            // Set active sheet back to data sheet
            $spreadsheet->setActiveSheetIndex(0);
            $spreadsheet->getActiveSheet()->setTitle('Lead Data');

            // Create response
            $filename = 'lead_import_sample_' . date('Y_m_d_H_i_s') . '.xlsx';

            return new StreamedResponse(function () use ($spreadsheet) {
                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
            }, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'Cache-Control' => 'max-age=0',
            ]);
        } catch (\Exception $e) {
            Log::error('Sample Excel generation failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to generate sample file: ' . $e->getMessage());
        }
    }

    /**
     * Export leads to Excel with filters
     */
    public function exportLeads(Request $request)
    {
        $request->validate(['status' => ['nullable', Rule::in(array_merge(array_keys(LeadFollowup::statusLabels()), ['na', 'n/a']))]]);
        try {
            // Log incoming export filters for debugging
            // try {
            //     $filters = $request->only([
            //         'status', 'service_ids', 'product_ids', 'representative_user_id',
            //         'from_date', 'to_date', 'name', 'email', 'phone', 'format'
            //     ]);
            //     Log::info('ExportLeads called with filters: ' . json_encode($filters));
            // } catch (\Exception $e) {
            //     // ignore logging failures
            // }
            // Build the same query as the index method but with filters
            $query = Lead::with([
                'client.country',
                'client.city',
                'representative',
                'rideSegments',
                'leadFollowups.followedBy',
            ]);

            // Apply the same filters as in index method
            // Restrict exported leads to the current user's representative hierarchy (same as index)
            $currentUser = auth()->user();
            $representatives = getRepresentativeIds($currentUser);
            // If the user applied a specific staff filter, use that exact representative
            if ($request->filled('representative_user_id')) {
                $repId = $request->input('representative_user_id');

                if (!$this->isUnassignedRepresentativeFilter($repId)) {
                    $this->abortUnlessRepresentativeInScope($repId);
                }

                if ($this->isUnassignedRepresentativeFilter($repId)) {
                    if ($representatives === null) {
                        $query->whereNull('representative_user_id');
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                }
                // Ensure the selected rep is allowed within the current user's hierarchy when applicable
                elseif (is_array($representatives) && !empty($representatives)) {
                    if (in_array($repId, $representatives)) {
                        $query->where('representative_user_id', $repId);
                    } else {
                        // Selected rep is outside user's allowed scope - return empty
                        $dnpLeads = collect();
                        $services = Service::all()->where('status', 1);
                        $staff = $this->getUsersInHierarchy();

                        return $this->dnpQueueView($dnpLeads, $services, $staff);
                    }
                } else {
                    // No representative scope, just filter by selection
                    $query->where('representative_user_id', $repId);
                }
            } else {
                if ($representatives) {
                    $query->whereIn('representative_user_id', $representatives);
                }
            }
            if ($request->filled('name')) {
                $query->whereHas('client', function ($q) use ($request) {
                    $q->where('name', 'like', '%' . $request->name . '%');
                });
            }

            if ($request->filled('email')) {
                $query->whereHas('client', function ($q) use ($request) {
                    $q->where('email', 'like', '%' . $request->email . '%');
                });
            }

            if ($request->filled('phone')) {
                $query->whereHas('client', function ($q) use ($request) {
                    $q->where('contact_number', 'like', '%' . $request->phone . '%');
                });
            }

            if (
                $request->filled('representative_user_id')
                && !$this->isUnassignedRepresentativeFilter($request->input('representative_user_id'))
            ) {
                $query->where('representative_user_id', $request->representative_user_id);
            }

            // Status filter (latest follow-up) - keep same behavior as index
            if ($request->filled('status')) {
                app(LeadStatusTransitionService::class)->filterLatestActivity($query, (string) $request->status);
            }

            // Exclude DNP (Call Not Connected) by service id if not explicitly filtering by service
            $dnpService = Service::where('service', 'Call Not Connected')->first();
            $dnpServiceId = $dnpService ? $dnpService->id : null;
            if ($dnpServiceId && !$request->filled('service_ids')) {
                $pattern = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $dnpServiceId) . '%';
                $query->where(function ($q) use ($pattern) {
                    $q->whereNull('service_ids')
                        ->orWhereRaw(
                            "replace(trim(both '\"' from service_ids::text), '\\', '') NOT LIKE ?",
                            [$pattern]
                        );
                });
            }

            // Date filters
            if ($request->filled('from_date')) {
                $fromDate = Carbon::parse($request->from_date)->startOfDay();
                $query->whereHas('rideSegments', fn($q) => $q->where('from_date', '>=', $fromDate));
            }
            if ($request->filled('to_date')) {
                $toDate = Carbon::parse($request->to_date)->endOfDay();
                $query->whereHas('rideSegments', fn($q) => $q->where('to_date', '<=', $toDate));
            }

            $listFilter = app(LeadListFilter::class);
            $setting = $listFilter->setting();
            $isSuperAdmin = (bool) ($currentUser && $currentUser->isSuperAdmin());
            $listFilter->apply($query, $request, $isSuperAdmin, $setting);
            if ($isSuperAdmin && $request->filled('allocation_status')) {
                $listFilter->queue($query, strtolower(trim((string) $request->input('allocation_status'))), $setting);
            }

            $leads = $query->orderBy('created_at', 'desc')->get();

            // Apply service filtering (PHP-based), same as index
            if ($request->filled('service_ids')) {
                $serviceIds = is_array($request->service_ids) ? $request->service_ids : [$request->service_ids];

                $leads = $leads->filter(function ($lead) use ($serviceIds) {
                    if (empty($lead->service_ids)) return false;

                    $json = trim($lead->service_ids, '"');
                    $json = str_replace('\\"', '"', $json);
                    $ids = json_decode($json, true);

                    $match = is_array($ids) && count(array_intersect($ids, $serviceIds)) > 0;
                    if (!$match) Log::info('Lead skipped by service filter', ['lead_id' => $lead->id, 'service_ids' => $ids]);
                    return $match;
                });
            }

            // Apply product filtering (PHP-based), same as index
            if ($request->filled('product_ids')) {
                $productIds = is_array($request->product_ids) ? $request->product_ids : [$request->product_ids];

                $leads = $leads->filter(function ($lead) use ($productIds) {
                    if (empty($lead->product_ids)) return false;

                    $json = trim($lead->product_ids, '"');
                    $json = str_replace('\\"', '"', $json);
                    $ids = json_decode($json, true);

                    $match = is_array($ids) && count(array_intersect($ids, $productIds)) > 0;
                    return $match;
                });
            }

            // Reindex collection keys so $index in foreach starts from 0..n-1
            $leads = $leads->values();
            $allProducts = Product::select('id', 'product')->get()->keyBy('id');

            // Create new Spreadsheet object
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();

            // Set headers - matching the import format
            $headers = [
                'S.No',
                'Full Name',
                'Company Name',
                'GST Number',
                'Email Address',
                'Phone Number',
                'WhatsApp Number',
                'Date of Birth',
                'Address',
                'Country',
                'City',
                'Product',
                'Staff Representative',
                'Number of Passengers',
                'From Date',
                'To Date',
                'From Place',
                'To Place',
                'Next Follow Up',
                'Status',
                'Created Date',
                'Last Update',
                'Follow-up Notes'
            ];

            // Apply headers
            $sheet->fromArray($headers, NULL, 'A1');

            // Style the header row
            $headerRange = 'A1:' . chr(64 + count($headers)) . '1';
            $sheet->getStyle($headerRange)->getFont()->setBold(true);
            $sheet->getStyle($headerRange)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                ->getStartColor()->setRGB('4472C4');
            $sheet->getStyle($headerRange)->getFont()->getColor()->setRGB('FFFFFF');

            // Auto-size columns
            foreach (range('A', chr(64 + count($headers))) as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

            // T-064: leads with a reversed/deleted installment, one query for the export.
            $effectiveAffected = app(\App\Services\Payments\EffectivePaymentStatusResolver::class)
                ->affectedAmong(collect($leads)->pluck('id'));

            // Add data rows
            $row = 2;
            foreach ($leads as $index => $lead) {
                $rowData = $this->buildLeadExportRow($lead, $index, $allProducts, $effectiveAffected);

                $sheet->fromArray($rowData, NULL, 'A' . $row);

                // Force phone and whatsapp cells to be stored as strings to avoid Excel scientific notation
                try {
                    // Column F = phone, Column G = whatsapp (1-based columns: A=1)
                    $sheet->setCellValueExplicit('F' . $row, (string)($rowData[5] ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit('G' . $row, (string)($rowData[6] ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                } catch (\Exception $e) {
                    // ignore failures; number-format fallback will still help
                }

                $row++;
            }

            // Ensure phone columns are treated as text in XLSX to avoid scientific notation in Excel
            $highestRow = $row - 1;
            try {
                $sheet->getStyle('F2:F' . $highestRow)->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
                $sheet->getStyle('G2:G' . $highestRow)->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
            } catch (\Exception $e) {
                // ignore if styling fails
            }

            // If caller requested CSV format, stream CSV instead and ensure phone formatting is preserved for Excel
            if ($request->query('format') === 'csv') {
                $csvFilename = 'leads_export_' . date('Y_m_d_H_i_s') . '.csv';
                $headersCsv = $headers; // from earlier

                $rows = [];
                // Rebuild rows same as spreadsheet but as simple arrays
                foreach ($leads as $index => $lead) {
                    $rows[] = $this->buildLeadExportRow($lead, $index, $allProducts, $effectiveAffected);
                    continue;

                    $firstSegment = $lead->rideSegments->first();
                    $lastSegment = $lead->rideSegments->last();

                    $latestFollowup = $lead->leadFollowups->sortByDesc('created_at')->first();

                    $status = $latestFollowup ? $latestFollowup->status : null;
                    $statusText = 'N/A';
                    if ($status == 0) $statusText = 'Initiated';
                    elseif ($status == 1) $statusText = 'Active';
                    elseif ($status == 2) $statusText = 'Cancelled';
                    elseif ($status == 3) $statusText = 'Full payment received';
                    elseif ($status == 4) $statusText = 'Partial payment received';
                    elseif ($status == 5) $statusText = 'Ride Completed';
                    elseif ($status == 6) $statusText = 'pending';
                    elseif ($status == 7) $statusText = 'Rescheduled';
                    elseif ($status == 8) $statusText = 'Approved';
                    elseif ($status == 9) $statusText = 'Rejected';

                    $followupNotes = $lead->leadFollowups->pluck('followup_note')->filter()->implode('; ');

                    $formatDate = function ($date, $format = 'Y-m-d') {
                        if (!$date) return '';
                        try {
                            if (is_string($date)) {
                                return Carbon::parse($date)->format($format);
                            }
                            return $date->format($format);
                        } catch (\Exception $e) {
                            return is_string($date) ? $date : '';
                        }
                    };

                    // Normalize phone numbers to digits-only for CSV as well so CSV matches the XLSX export.
                    // This removes +, dashes and spaces and preserves only digits (country code + number).
                    $rawPhone = $lead->client && ($lead->client->contact_number ?? '') !== '' ? trim($lead->client->contact_number) : '';
                    $rawAlt = $lead->client && ($lead->client->alternate_number ?? '') !== '' ? trim($lead->client->alternate_number) : '';

                    $digitsPhone = $rawPhone !== '' ? PhoneNormalizer::digits($rawPhone) : '';
                    $digitsAlt = $rawAlt !== '' ? PhoneNormalizer::digits($rawAlt) : '';

                    // Escape any double-quotes (unlikely in digits-only) but keep it safe
                    $digitsPhoneEscaped = $digitsPhone !== '' ? str_replace('"', '""', $digitsPhone) : '';
                    $digitsAltEscaped = $digitsAlt !== '' ? str_replace('"', '""', $digitsAlt) : '';

                    // Output plain digits-only for CSV (no leading apostrophe or ="...")
                    // This will make Excel display the numeric string and show the same value when
                    // double-clicking the cell. Note: very long numbers (>15 digits) may still be
                    // converted to scientific notation by Excel if opened directly — use XLSX or the
                    // Import Wizard if that happens.
                    $csvPhone = $digitsPhoneEscaped !== '' ? $digitsPhoneEscaped : '';
                    $csvAlt = $digitsAltEscaped !== '' ? $digitsAltEscaped : '';

                    $rowData = [
                        $index + 1,
                        $lead->client->name ?? '',
                        $lead->client->company_name ?? '',
                        $lead->client->gst_number ?? '',
                        $lead->client->email ?? '',
                        $csvPhone,
                        $csvAlt,
                        $lead->client->date_of_birth ? $formatDate($lead->client->date_of_birth) : '',
                        $lead->client->address ?? '',
                        $lead->client->country->name ?? '',
                        $lead->client->city->name ?? '',
                        $productNames,
                        $lead->representative->name ?? '',
                        $lead->number_of_passengers ?? 1,
                        $firstSegment ? $formatDate($firstSegment->from_date) : '',
                        $lastSegment ? $formatDate($lastSegment->to_date) : '',
                        $firstSegment ? $firstSegment->from_place : '',
                        $lastSegment ? $lastSegment->to_place : '',
                        $latestFollowup && $latestFollowup->next_followup_date ? $formatDate($latestFollowup->next_followup_date, 'Y-m-d H:i') : '',
                        $statusText,
                        $formatDate($lead->created_at, 'Y-m-d H:i:s'),
                        $formatDate($lead->updated_at, 'Y-m-d H:i:s'),
                        $followupNotes
                    ];

                    $rows[] = $rowData;
                }

                return new StreamedResponse(function () use ($headersCsv, $rows) {
                    $out = fopen('php://output', 'w');
                    // Write UTF-8 BOM so Excel opens file with correct encoding
                    fprintf($out, "%s", chr(0xEF) . chr(0xBB) . chr(0xBF));
                    // Write header
                    fputcsv($out, $headersCsv);
                    foreach ($rows as $r) {
                        fputcsv($out, $r);
                    }
                    fclose($out);
                }, 200, [
                    'Content-Type' => 'text/csv; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="' . $csvFilename . '"'
                ]);
            }

            // Generate filename for XLSX
            $filename = 'leads_export_' . date('Y_m_d_H_i_s') . '.xlsx';

            // Create response for XLSX
            return new StreamedResponse(function () use ($spreadsheet) {
                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
            }, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'Cache-Control' => 'max-age=0',
            ]);
        } catch (\Illuminate\Validation\ValidationException | \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Leads export failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to export leads: ' . $e->getMessage());
        }
    }

    /**
     * Get service and extra service pricing data for JavaScript calculations
     */
    // public function getServicePricing()
    // {
    //     try {
    //         $services = Service::with('extraServices')->where('status', 1)->get();

    //         $servicePrices = [];
    //         $extraServicePrices = [];

    //         foreach ($services as $service) {
    //             $servicePrices[$service->id] = $service->service_amount;

    //             foreach ($service->extraServices as $extraService) {
    //                 $extraServicePrices[$extraService->id] = $extraService->extra_service_amount;
    //             }
    //         }

    //         return response()->json([
    //             'service_prices' => $servicePrices,
    //             'extra_service_prices' => $extraServicePrices
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error("Error fetching service pricing: " . $e->getMessage());
    //         return response()->json(['error' => 'Server error'], 500);
    //     }
    // }

    public function editLead(Lead $lead)
    {
            $this->abortUnlessCanAccessLead($lead);

        // Keep old bookmarks working, while making Follow-up the single lead workspace.
        return redirect()->route('admin.leads.follow-up.create', $lead);
    }

    public function updateLead(Request $request, Lead $lead)
    {
      $this->abortUnlessCanAccessLead($lead);


        // Service selection is optional.
        // Remove only empty dropdown placeholder values.
        // Preserve invalid non-empty values for normal validation.
        $serviceIds = $request->input('service_ids', []);

        if (is_array($serviceIds)) {
            $serviceIds = array_values(array_filter(
                $serviceIds,
                static fn ($id) => $id !== null
                    && (!is_string($id) || trim($id) !== '')
            ));

            $request->merge([
                'service_ids' => $serviceIds,
            ]);
        }

    $actor = $request->user();
    $actor->loadMissing('userType');

    $isSales = in_array(
        $actor->userType?->user_type,
        \App\Models\UserType::SALES_ROLES,
        true
    );

    // T-064: Product/Service and Travel locks follow effective payments.
    $hasApprovedPayment = $isSales
        && app(\App\Services\LeadStatusTransitionService::class)
            ->salesPaymentRestrictionApplies($lead);

    if ($hasApprovedPayment) {
    // Compare ID sets, ignoring only selection order.
    $normalizeIds = static function ($ids): array {
        if (is_string($ids)) {
            $ids = json_decode($ids, true);
        }

        $ids = is_array($ids) ? $ids : [];

        $ids = array_values(array_unique(
            array_map('strval', $ids)
        ));

        sort($ids);

        return $ids;
    };

    $existingProducts = $normalizeIds(
        $lead->product_ids_array
    );

    $submittedProducts = $normalizeIds(
        $request->input('product_ids', [])
    );

    $existingServices = $normalizeIds(
        $lead->service_ids_array
    );

    $submittedServices = $normalizeIds(
        $request->input('service_ids', [])
    );

    if (
        $existingProducts !== $submittedProducts
        || $existingServices !== $submittedServices
    ) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'product_ids' =>
                'Product and Service details are locked after payment approval.',
        ]);
    }

    // Passenger count is part of Travel Details.
    if (
        (int) $request->input('number_of_passengers')
        !== (int) $lead->number_of_passengers
    ) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'number_of_passengers' =>
                'Travel Details cannot be changed after payment approval.',
        ]);
    }

    // Verify all existing trip segments remain unchanged.
    $existingTrips = $lead->rideSegments()
    ->active()
    ->get()
        ->keyBy(fn ($trip) => (string) $trip->id);

    $submittedTrips = $request->input('trips', []);

    if (
        !is_array($submittedTrips)
        || count($submittedTrips) !== $existingTrips->count()
    ) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'trips' =>
                'Travel Details cannot be added or removed after payment approval.',
        ]);
    }


    $submittedExistingIds = collect($submittedTrips)
        ->pluck('id')
        ->map(fn ($id) => (string) $id)
        ->all();

    $savedExistingIds = $existingTrips->keys()
        ->map(fn ($id) => (string) $id)
        ->all();

    if (
        count($submittedExistingIds)
            !== count(array_unique($submittedExistingIds))
    ) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'trips' => 'Duplicate travel segment IDs are not allowed.',
        ]);
    }

    sort($submittedExistingIds);
    sort($savedExistingIds);

    if ($submittedExistingIds !== $savedExistingIds) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'trips' => 'Travel segments are locked after payment approval.',
        ]);
    }

    foreach ($submittedTrips as $tripData) {
        $tripId = (string) ($tripData['id'] ?? '');
        $existing = $existingTrips->get($tripId);

        if (!$existing) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'trips' => 'Travel segment changes are not allowed.',
            ]);
        }

        foreach (['from_date', 'to_date'] as $field) {
            try {
                $oldDate = $existing->{$field}
                    ? \Carbon\Carbon::parse($existing->{$field})
                        ->format('Y-m-d H:i:s')
                    : null;

                $newDate = !empty($tripData[$field])
                    ? \Carbon\Carbon::parse($tripData[$field])
                        ->format('Y-m-d H:i:s')
                    : null;
            } catch (\Throwable $e) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'trips' => 'Invalid travel date.',
                ]);
            }

            if ($oldDate !== $newDate) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'trips' => 'Travel dates are locked after payment approval.',
                ]);
            }
        }

        foreach (['from_place', 'to_place'] as $field) {
            if (
                (string) ($existing->{$field} ?? '')
                !== (string) ($tripData[$field] ?? '')
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'trips' => 'Travel locations are locked after payment approval.',
                ]);
            }
        }
    }
}

        // Get the client associated with this lead
        $client = $lead->client;

        // Detect Call Not Connected similarly to store()
        $isCallNotConnected = false;
        try {
            // product selection should come via product_ids only
            if ($request->filled('product_ids')) {
                $pids = is_array($request->product_ids) ? $request->product_ids : json_decode($request->product_ids, true);
                if (is_array($pids) && count($pids) > 0) {
                    $exists = Product::whereIn('id', $pids)
                        ->where(function ($q) {
                            $q->whereRaw('LOWER(product) LIKE ?', ['%call not connected%'])
                                ->orWhereRaw('LOWER(product) LIKE ?', ['%no requirement%']);
                        })->exists();
                    if ($exists) $isCallNotConnected = true;
                }
            }

            if (!$isCallNotConnected && $request->filled('service_ids')) {
                $serviceIds = is_array($request->service_ids) ? $request->service_ids : json_decode($request->service_ids, true);
                if (is_array($serviceIds) && count($serviceIds) > 0) {
                    $exists = Service::whereIn('id', $serviceIds)
                        ->where(function ($q) {
                            $q->whereRaw('LOWER(service) LIKE ?', ['%call not connected%'])
                                ->orWhereRaw('LOWER(service) LIKE ?', ['%no requirement%']);
                        })->exists();
                    if ($exists) $isCallNotConnected = true;
                }
            }
        } catch (\Exception $e) {
            Log::warning('Error checking Call Not Connected flag in updateLead: ' . $e->getMessage());
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => [
                'nullable',
                'email',
                'max:255',
            ],
            'contact_number' => 'required|numeric|digits_between:5,20',
            'alternate_number' => 'nullable|numeric|digits_between:5,20',
            'contact_country_code' => 'required|string|max:5|regex:/^\+\d{1,4}$/',
            'whatsapp_country_code' => 'nullable|string|max:5|regex:/^\+\d{1,4}$/',
            'country_id' => [
                'nullable',
                Rule::exists('countries', 'id')->where(function ($query) {
                    $query->where('status', 1);
                }),
            ],
            'address' => ['nullable', 'string', 'max:500'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'gst_number' => ['nullable', 'string', 'max:255'],
            'city' => 'nullable|string|max:100',
            'date_of_birth' => [
                'nullable',
                'date',
                'before_or_equal:today',
                function ($attribute, $value, $fail) {
                    $birthDate = \Carbon\Carbon::parse($value);
                    $age = $birthDate->diffInYears(\Carbon\Carbon::now());
                    if ($birthDate->isFuture()) {
                        $fail('Date cannot be in future');
                    }
                }
            ],

            // Travel Details Validation
            'number_of_passengers' => ($isCallNotConnected ? 'nullable|integer|min:1|max:100' : 'required|integer|min:1|max:100'),
            'occasion' => 'nullable|string|max:255',

            // Trips Validation
            'trips' => ($isCallNotConnected ? 'nullable|array' : 'required|array|min:1'),
            // An existing lead can contain a completed trip.  Workspace edits submit the
            // complete lead payload, so do not reject historical travel dates while
            // correcting client, travel, or service details.
            'trips.*.from_date' => ($isCallNotConnected ? 'nullable|date' : 'required|date'),
            'trips.*.to_date' => ($isCallNotConnected ? 'nullable|date|after_or_equal:trips.*.from_date' : 'required|date|after_or_equal:trips.*.from_date'),
            'trips.*.from_place' => ($isCallNotConnected ? 'nullable|string|max:255|regex:/^[A-Za-z ]+$/' : 'required|string|max:255|regex:/^[A-Za-z ]+$/'),
            'trips.*.to_place' => ($isCallNotConnected ? 'nullable|string|max:255|regex:/^[A-Za-z ]+$/' : 'required|string|max:255|regex:/^[A-Za-z ]+$/'),

            'product_ids' => 'required|array',
            'product_ids.*' => 'exists:products,id',

            // Service Validation
            'service_ids' => 'nullable|array',
            'service_ids.*' => 'exists:services,id',

            // Follow-up Validation
            'next_followup_date' => 'nullable|date_format:Y-m-d H:i',
            'representative_user_id' => 'nullable|uuid|exists:users,id',
            'requirement_description' => 'nullable|string',
            'date_of_birth.date' => 'Please enter a valid date',
            'date_of_birth.before_or_equal' => 'Date of birth cannot be in the future',

        ], [
            'trips.required' => 'At least one trip segment is required.',
            'trips.*.from_date.required' => 'The departure date is required for all trip segments.',
            'trips.*.from_date.date_format' => 'The departure date must be a valid date and time format.',
            'trips.*.to_date.required' => 'The arrival date is required for all trip segments.',
            'trips.*.to_date.date_format' => 'The arrival date must be a valid date and time format.',
            'trips.*.to_date.after_or_equal' => 'The arrival date must be after or equal to the departure date.',
            'trips.*.from_place.required' => 'The departure location is required for all trip segments.',
            'trips.*.to_place.required' => 'The arrival location is required for all trip segments.',
            'trips.*.from_place.regex' => 'From Place should contain only letters and spaces.',
            'trips.*.to_place.regex' => 'To Place should contain only letters and spaces.',
            'service_ids.required' => 'At least one service must be selected.',
            'product_ids.required' => 'At least one product must be selected.',
            'contact_number.required' => 'Primary contact number is required',
            'contact_number.numeric' => 'Primary contact must contain only numbers',
            'contact_number.digits_between' => 'Primary contact must be 5-20 digits long',
            'alternate_number.numeric' => 'Alternate contact must contain only numbers',
            'alternate_number.digits_between' => 'Alternate contact must be 5-20 digits long',
            'contact_country_code.required' => 'Primary country code is required',
            'contact_country_code.max' => 'Primary country code cannot exceed 5 characters',
            'contact_country_code.regex' => 'Primary country code must be in format +XXX (e.g. +91)',
            'whatsapp_country_code.max' => 'WhatsApp country code cannot exceed 5 characters',
            'whatsapp_country_code.regex' => 'WhatsApp country code must be in format +XXX (e.g. +91)',
            'address.regex' => 'Address must contain letters and may only include letters, numbers and spaces',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }

        DB::beginTransaction();

        try {
            // Update client
            $strContactNumber = $request->contact_country_code . '-' . $request->contact_number;
            $strAlternateNumber = $request->alternate_number
                ? $request->whatsapp_country_code . '-' . $request->alternate_number : null;

            $client->update([
                'name' => $request->name,
                'company_name' => $request->company_name,
                'gst_number' => $request->gst_number,
                'email' => $request->email,
                'contact_number' => $strContactNumber,
                'alternate_number' => $strAlternateNumber,
                'date_of_birth' => $request->date_of_birth,
                'city_id' => $request->city ?: null,
                'country_id' => $request->country_id ?: null,
                'address' => $request->address,
                'description' => $request->description,
            ]);

            // Update the lead (enquiry)
            $leadProductIds = null;
            if ($request->filled('product_ids')) {
                $leadProductIds = is_array($request->product_ids) ? $request->product_ids : json_decode($request->product_ids, true);
                $leadProductIds = is_array($leadProductIds) ? array_values($leadProductIds) : null;
            }

            // capture old representative for audit
            $oldRep = $lead->representative_user_id;

            $manualRepresentativeId = $request->input('representative_user_id');

            $lead->fill([
                'representative_user_id' => $manualRepresentativeId,
                'product_ids' => !empty($leadProductIds) ? json_encode($leadProductIds) : null,
                'service_ids' => json_encode($request->service_ids),
                'number_of_passengers' => $request->number_of_passengers,
                'description' => $request->requirement_description,
                'occasion' => $request->occasion,
            ])->save();

            if (empty($manualRepresentativeId) && empty($lead->representative_user_id)) {
                app(LeadAllocationService::class)->queueLead($lead, 'updated_lead');
            }

            // If staff representative changed, record an audit trail
            try {
                $newRep = $lead->representative_user_id;
                if ($oldRep !== $newRep) {
                    LeadAuditTrail::create([
                        'id' => \Illuminate\Support\Str::uuid(),
                        'lead_id' => $lead->id,
                        'field_name' => 'representative_user_id',
                        'old_value' => $oldRep,
                        'new_value' => $newRep,
                        'changed_by' => auth()->id(),
                        'created_at' => now(),
                    ]);

                }
            } catch (\Exception $e) {
                Log::error('Failed to write lead audit trail: ' . $e->getMessage());
            }

            if (empty($oldRep) && !empty($lead->representative_user_id)) {
                app(LeadSourceFollowupService::class)
                    ->createIfMissing(
                        $lead,
                        'CRM Assignment',
                        trim((string) ($request->requirement_description ?? ''))
                            ?: 'Lead manually assigned from CRM.',
                        [
                            'phone' => $strContactNumber,
                            'service' => $lead->product_names
                                ? implode(', ', $lead->product_names)
                                : null,
                        ]
                    );

                $assignedUser = User::query()
                    ->find($lead->representative_user_id);

                if ($assignedUser) {
                    app(LeadAssignmentFollowupService::class)
                        ->syncForAssignment(
                            $lead->fresh(),
                            $assignedUser,
                            now()
                        );
                }
            }

            // Sync requirement description to first followup
            if (trim((string)($request->requirement_description ?? '')) !== '') {
                try {
                    $firstFollowup = LeadFollowUp::where('lead_id', $lead->id)
                        ->orderBy('created_at', 'asc')
                        ->first();

                    if ($firstFollowup) {
                        $firstFollowup->update([
                            'followup_note' => $request->requirement_description,
                        ]);
                    } else {
                        Log::info('No existing LeadFollowUp found for lead ' . $lead->id . ' — skipping followup note sync as creation is disabled.');
                    }
                } catch (\Exception $e) {
                    Log::error('Error syncing call note to first followup: ' . $e->getMessage());
                }
            }

           
            // Sync travel segments: create/update only.
            // Existing segments must never be deleted by an omitted form ID.
            // Removal is handled by the dedicated, audited endpoint.

            $submittedTrips = $request->input('trips');

            if ($submittedTrips !== null) {
                if (!is_array($submittedTrips)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'trips' => 'Invalid travel segment data.',
                    ]);
                }

                $existingTripIds = $lead->rideSegments()
                ->active()
                ->pluck('id')
                    ->map(fn ($id) => (string) $id)
                    ->all();

                $submittedIds = [];

                foreach ($submittedTrips as $tripData) {
                    if (!is_array($tripData)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'trips' => 'Invalid travel segment.',
                        ]);
                    }

                    if (empty(array_filter($tripData))) {
                        continue;
                    }

                    if (!empty($tripData['id'])) {
                        $submittedIds[] = (string) $tripData['id'];
                    }
                }

                if (count($submittedIds) !== count(array_unique($submittedIds))) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'trips' => 'Duplicate travel segment IDs are not allowed.',
                    ]);
                }

                if (array_diff($existingTripIds, $submittedIds)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'trips' => 'Existing travel segments must be removed using the Delete action.',
                    ]);
                }

                if (array_diff($submittedIds, $existingTripIds)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'trips' => 'An invalid travel segment was submitted.',
                    ]);
                }

                foreach ($submittedTrips as $tripData) {
                    if (empty(array_filter($tripData))) {
                        continue;
                    }

                    if (empty($tripData['id'])) {
                        $tripSegment = new LeadRide([
                            'id' => (string) Str::uuid(),
                            'lead_id' => $lead->id,
                            'from_date' => $tripData['from_date'] ?? null,
                            'to_date' => $tripData['to_date'] ?? null,
                            'from_place' => $tripData['from_place'] ?? null,
                            'to_place' => $tripData['to_place'] ?? null,
                        ]);

                        $tripSegment->save();
                    } else {
                        $tripSegment = LeadRide::query()
                        ->where('lead_id', $lead->id)
                        ->active()
                        ->findOrFail($tripData['id']);

                        $tripSegment->update([
                            'from_date' => $tripData['from_date'] ?? null,
                            'to_date' => $tripData['to_date'] ?? null,
                            'from_place' => $tripData['from_place'] ?? null,
                            'to_place' => $tripData['to_place'] ?? null,
                        ]);
                    }
                }
            }

            // Persist next follow-up date if provided in the form
            $nextFollowupInput = $request->input('next_followup_date', $request->input('next_follow_up', null));
            if (!empty($nextFollowupInput)) {
                $normalized = null;
                try {
                    if (strpos($nextFollowupInput, 'T') !== false) {
                        $dt = Carbon::createFromFormat('Y-m-d\TH:i', $nextFollowupInput);
                    } else {
                        $dt = Carbon::createFromFormat('Y-m-d H:i', $nextFollowupInput);
                    }
                    $normalized = $dt->format('Y-m-d H:i');
                } catch (\Exception $e) {
                    try {
                        $dt = Carbon::parse($nextFollowupInput);
                        $normalized = $dt->format('Y-m-d H:i');
                    } catch (\Exception $e2) {
                        Log::warning('Unable to parse next_followup input: ' . $nextFollowupInput);
                        $normalized = $nextFollowupInput;
                    }
                }

                try {
                    $existingFollowup = LeadFollowUp::where('lead_id', $lead->id)->latest()->first();
                    if ($existingFollowup) {
                        $existingFollowup->update(['next_followup_date' => $normalized]);
                    } else {
                        Log::info('No existing LeadFollowUp found for lead ' . $lead->id . ' — skipping create as requested.');
                    }
                } catch (\Exception $e) {
                    Log::error('Error updating lead followup from edit: ' . $e->getMessage());
                }
            }

            // Persist status if provided in the form
            // $statusInput = $request->input('status', null);
            // if (!is_null($statusInput)) {
            //     try {
            //         $existingFollowup = LeadFollowUp::where('lead_id', $lead->id)->latest()->first();
            //         if ($existingFollowup) {
            //             $existingFollowup->update(['status' => (int) $statusInput]);
            //         } else {
            //             Log::info('No existing LeadFollowUp found for lead ' . $lead->id . ' — skipping status update.');
            //         }
            //     } catch (\Exception $e) {
            //         Log::error('Error updating lead followup status from edit: ' . $e->getMessage());
            //     }
            // }

            DB::commit();
            return redirect()
                ->route('admin.leads.follow-up.create', $lead)
                ->with('success', 'Lead details updated successfully.')
                ->with('workspace_section', $request->input('workspace_section'));
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Error updating lead: ' . $e->getMessage());
        }
    }

   

public function destroyTravelSegment(
    Request $request,
    Lead $lead,
    \App\Models\LeadRide $segment
) {
    $this->abortUnlessCanAccessLead($lead);

    $user = $request->user();
    $policy = app(LeadStatusTransitionService::class);

    abort_unless(
        $user && $policy->canManageTravelSegmentsAfterPayment($lead, $user),
        403,
        'You cannot remove this travel segment.'
    );

    $wasCancelled = DB::transaction(function () use (
        $lead,
        $segment,
        $user,
        $policy
    ) {
        $lockedLead = Lead::query()
            ->whereKey($lead->id)
            ->lockForUpdate()
            ->firstOrFail();

        $trip = LeadRide::query()
            ->where('lead_id', $lockedLead->id)
            ->whereKey($segment->id)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            $policy->canManageTravelSegmentsAfterPayment(
                $lockedLead,
                $user
            ),
            403
        );

        // Idempotent request: already cancelled.
        if ($trip->cancelled_at !== null) {
            return false;
        }

        // A completed ride's itinerary is historical evidence.
        abort_if(
            $lockedLead->leadFollowups()
                ->where(
                    'status',
                    LeadFollowup::STATUS_RIDE_COMPLETED
                )
                ->exists(),
            409,
            'Completed ride details require an audited correction.'
        );

        // A booking must retain at least one active segment.
        $activeCount = LeadRide::query()
            ->where('lead_id', $lockedLead->id)
            ->active()
            ->count();

        abort_if(
            $activeCount <= 1,
            409,
            'The last travel segment cannot be removed. ' .
            'Add a replacement or use the booking cancellation process.'
        );

        $oldDetails = [
            'id' => $trip->id,
            'from_date' => $trip->from_date,
            'to_date' => $trip->to_date,
            'from_place' => $trip->from_place,
            'to_place' => $trip->to_place,
        ];

        // Query update avoids model delete events and preserves
        // the ride ID and its historical relationships.
        LeadRide::query()
            ->whereKey($trip->id)
            ->whereNull('cancelled_at')
            ->update([
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancellation_reason' =>
                    'Removed from active booking itinerary',
                'updated_at' => now(),
            ]);

        LeadAuditTrail::create([
            'id' => (string) Str::uuid(),
            'lead_id' => $lockedLead->id,
            'field_name' => 'travel_segment_cancelled',
            'old_value' => json_encode($oldDetails),
            'new_value' => json_encode([
                'id' => $trip->id,
                'cancelled_at' => now()->toDateTimeString(),
                'cancelled_by' => $user->id,
            ]),
            'changed_by' => $user->id,
            'created_at' => now(),
        ]);

        return true;
    });

    return redirect()
        ->route('admin.leads.follow-up.create', $lead)
        ->with(
            'success',
            $wasCancelled
                ? 'Travel segment removed from active itinerary.'
                : 'Travel segment was already removed.'
        );
}

    public function viewLead(Lead $lead)
    {

        if (in_array(auth()->user()?->userType?->user_type, UserType::ACCOUNTS_ROLES, true)) {
            abort_unless(\App\Support\LeadDetailAccess::canViewRideBooking(auth()->user(), $lead), 403);
        } else {
            $this->abortUnlessCanAccessLead($lead);
        }

        // Load the lead with necessary relationships
        $lead->load([
            'rideSegments',
            'representative',
            'client',
            'leadFollowups.followedBy',
            'pendingTransfers.fromUser',
            'pendingTransfers.toUser',
            'pendingTransfers.requestedBy',
        ]);

        // Get the client for this lead
        $client = $lead->client;

        // Get services associated with this lead
        $serviceIds = $this->normalizeIdList($lead->service_ids);
        $lead->services = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();

        // Prepare ride_dates for views that expect a simple from/to map
        try {
            if ($lead->rideSegments && $lead->rideSegments->count() > 0) {
                $first = $lead->rideSegments->first();
                $last = $lead->rideSegments->last();
                $lead->ride_dates = [
                    'from_date' => $first->from_date ? $first->from_date->format('Y-m-d') : null,
                    'to_date' => $last->to_date ? $last->to_date->format('Y-m-d') : null,
                ];
            } else {
                $lead->ride_dates = null;
            }
        } catch (\Exception $e) {
            Log::warning('Error preparing ride_dates for lead view: ' . $e->getMessage());
            $lead->ride_dates = null;
        }

        // Provide a leads collection and set latestLead for the view which expects these variables
        $leads = collect([$lead]);
        $latestLead = $lead;

        $leadFollowupData = $this->buildLeadFollowupViewData($lead);

        $clientInfo = $leadFollowupData['clientInfo'];
        $followups = $leadFollowupData['followups'];
        $latestFollowup = $leadFollowupData['latestFollowup'];
        $services = $leadFollowupData['services'];
        $selectedServices = $leadFollowupData['selectedServiceModels'];
        $selectedExtraServices = $leadFollowupData['selectedExtraServiceModels'];
        $totalServiceAmount = $leadFollowupData['totalServiceAmount'];
        $totalExtraServiceAmount = $leadFollowupData['totalExtraServiceAmount'];
        $totalAmount = $leadFollowupData['totalAmount'];
        $isStoredAmount = $leadFollowupData['isStoredAmount'];

        // Get city name
        $cityName = null;
        if ($client->city_id) {
            $cityName = DB::table('cities')
                ->where('id', $client->city_id)
                ->value('name');
        }

        // Get staff based on logged-in user hierarchy
        $staff = $this->getUsersInHierarchy();

        // Active sales users available for lead transfer
        // $transferUsers = User::query()
        //     ->where('status', 1)
        //     ->whereHas('userType', function ($query) {
        //         $query->whereIn('user_type', UserType::SALES_ROLES);
        //     })
        //     ->orderBy('name')
        //     ->get();

        // Get country name
        $country = DB::table('countries')
            ->where('id', $client->country_id)
            ->value('name');

        // Also build client payment history from PaymentAuditTrail (so receipts/files are available to the view)
        $canViewAccountsActivity = \App\Support\LeadDetailAccess::canViewAccountsActivity(auth()->user());
        $clientPaymentHistory = [];
        if ($canViewAccountsActivity) {
        try {
            // History only: include reversed originals so they stay findable; never used for totals.
            $reversalsAvailable = \App\Support\PaymentReversalPresenter::available(); // once per request
            $clientPaymentHistory = \App\Models\PaymentAuditTrail::withReversed()
                ->with(array_merge(['leadFollowup.followedBy'], \App\Support\PaymentReversalPresenter::with($reversalsAvailable)))
                ->whereHas('leadFollowup', function ($query) use ($lead) {
                    $query->where('lead_id', $lead->id);
                })
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($auditTrail) use ($reversalsAvailable) {
                    $followupRecord = $auditTrail->leadFollowup;

                    // If audit trail has no file, fallback to followup's file (some uploads may be stored on followup)
                    $filePath = $auditTrail->file;
                    if (empty($filePath) && $followupRecord && !empty($followupRecord->file)) {
                        $filePath = $followupRecord->file;
                    }

                    // Generate a controlled URL for the file so missing public symlinks do not break the UI.
                    $fileUrl = null;
                    if (!empty($filePath)) {
                        try {
                            $fileUrl = route('admin.followups.file', ['filename' => basename($filePath)]);
                        } catch (\Exception $e) {
                            // If URL generation fails for any reason, fall back to raw path (the view will handle it)
                            $fileUrl = $filePath;
                        }
                    }

                    return array_merge([
                        'id' => $auditTrail->id,
                        'lead_followup_id' => $auditTrail->lead_followup_id,
                        'amount' => $auditTrail->paid_amount,
                        'paid_date' => $auditTrail->paid_date,
                        'payment_method' => $auditTrail->payment_method,
                        'narration' => $auditTrail->narration,
                        'payment_status' => $auditTrail->payment_status,
                        'payment_reference' => $auditTrail->payment_reference ?? null,
                        'file' => $filePath,
                        'file_url' => $fileUrl,
                        'created_at' => $auditTrail->created_at,
                        'created_by_name' => $followupRecord && $followupRecord->followedBy ? $followupRecord->followedBy->name : null,
                    ], \App\Support\PaymentReversalPresenter::details($auditTrail, $reversalsAvailable));
                });
        } catch (\Exception $e) {
            Log::warning('Could not load client payment history for lead view: ' . $e->getMessage());
        }
        } else {
            $followups->each(fn ($followup) => $followup->setRelation('paymentAuditTrail', collect())->setRelation('paymentAuditHistory', collect()));
        }

        $auditTimeline = $canViewAccountsActivity ? ActivityAudit::where('lead_id', $lead->id)
            ->whereIn('module', [
                'payment',
                'vendor_payment',
                'vendor_refund',
                'voucher',
                'invoice',
            ])
            ->latest()
            ->get() : collect();

        $billRole = auth()->user()?->userType?->user_type;
        $canViewVendorBills = $billRole === UserType::SUPER_ADMIN
            || $billRole === UserType::OWNER
            || in_array($billRole, UserType::OPERATIONS_ROLES, true)
            || in_array($billRole, UserType::ACCOUNTS_ROLES, true);

        $vendorBillCases = collect();
        if ($canViewVendorBills && Schema::hasTable('operation_cases')) {
            $vendorBillCases = \App\Models\OperationCase::query()
                ->where('lead_id', $lead->id)
                ->where('type', \App\Models\OperationCase::TYPE_VENDOR_FOLLOWUP)
                ->where('metadata->kind', 'vendor_bill')
                ->latest('completed_at')
                ->get()
                ->each(function ($case) use ($canViewVendorBills) {
                    $metadata = $case->metadata ?? [];
                    $path = data_get($metadata, 'bill_path');
                    $hasBill = is_string($path)
                        && str_starts_with($path, 'vendor-bills/')
                        && !str_contains($path, '..')
                        && \Illuminate\Support\Facades\Storage::disk('local')->exists($path);
                    $completed = $case->completed_at !== null
                        && $case->status === \App\Models\OperationCase::STATUS_COMPLETED
                        && data_get($metadata, 'resolution') === 'bill_collected';
                    $reimbursement = filter_var(
                        data_get($metadata, 'reimbursment_from_customer', false),
                        FILTER_VALIDATE_BOOLEAN
                    );

                    $case->setAttribute('vendor_bill_status', !$completed
                        ? 'Awaiting vendor'
                        : ($reimbursement
                            ? 'Reimbursement from customer'
                            : ($hasBill ? 'Bill received' : 'Awaiting vendor')));
                    $case->setAttribute('has_downloadable_bill', $canViewVendorBills && $hasBill);
                });
        }

        return view('admin.pages.leads.view-lead', compact(
            'client',
            'leads',
            'latestLead',
            'latestFollowup',
            'cityName',
            'services',
            'country',
            'staff',
            'selectedServices',
            'selectedExtraServices',
            'totalServiceAmount',
            'totalExtraServiceAmount',
            'totalAmount',
            'isStoredAmount',
            'followups',
            'clientPaymentHistory',
            'clientInfo',
            'auditTimeline',
            'canViewVendorBills',
            'vendorBillCases'
        ));
    }

    /**
     * Delete a lead and cascade-delete related data.
     */
public function destroyLead(Lead $lead)
{
    $this->abortUnlessCanAccessLead($lead);

    if (!auth()->check() || !auth()->user()->isSuperAdmin()) {
        abort(403, 'Only Super Admin can delete.');
    }

    try {
        \Illuminate\Support\Facades\DB::transaction(function () use ($lead) {
            \Illuminate\Support\Facades\DB::table('leads')->where('id', $lead->id)->lockForUpdate()->first();
            app(\App\Services\FinancialDeletionProtection::class)->assertLeadMayBeDeleted((string) $lead->id);
            $lead->delete();
        });

        session()->flash('success', 'Lead deleted successfully');

        return response()->json([
            'success' => true,
            'message' => 'Lead deleted successfully'
        ]);
    } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'message' => 'Failed to delete lead'
        ], 500);
    }
}

        private function abortUnlessRepresentativeInScope($representativeId): void
        {
            if (!$representativeId) {
                return;
            }
            $representatives = getRepresentativeIds(auth()->user());

            if ($representatives === null) {
                return;
            }

            if ($representatives instanceof \Illuminate\Support\Collection) {
                $representatives = $representatives->toArray();
            }

            $representatives = array_map('strval', (array) $representatives);

            if (!in_array((string) $representativeId, $representatives, true)) {
                abort(403, 'You are not allowed to assign leads to this representative.');
            }
        }
    public function updateImage(Request $request, LeadFollowup $followup)
    {
        if ($followup->enquiry) {
            $this->abortUnlessCanAccessLead($followup->enquiry);
        }

        $request->validate([
            'image' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048'
        ]);

        try {
            // Prevent image update if there's any approved payment audit (1 = Approved)
          // Protect all finalized payment receipts, including reversed approvals.
// A status-8/9 child may share the original receipt path.
$hasFinalAudit = PaymentAuditTrail::withReversed()
    ->where('lead_followup_id', $followup->id)
    ->whereIn(
        'payment_status',
        PaymentAuditTrail::FINAL_REVIEW_STATUSES
    )
    ->exists();

$sharedWithFinalizedPayment = false;

if (!empty($followup->file)) {
    $sharedWithFinalizedPayment = LeadFollowup::query()
        ->where('file', $followup->file)
        ->whereHas('paymentAuditTrail', function ($query) {
            $query->withReversed()
                ->whereIn(
                    'payment_status',
                    PaymentAuditTrail::FINAL_REVIEW_STATUSES
                );
        })
        ->exists();
}

if ($hasFinalAudit || $sharedWithFinalizedPayment) {
    return response()->json([
        'success' => false,
        'message' => 'This receipt belongs to a finalized payment and cannot be replaced.',
    ], 403);
}
            // Delete old image if it exists
           $oldImagePath = $followup->file;

// Store new image first.
$imagePath = $request->file('image')
    ->store('followups', 'public');

if (!$imagePath) {
    throw new \RuntimeException('Failed to store receipt image.');
}

try {
    $followup->update([
        'file' => $imagePath,
        'updated_at' => now(),
    ]);
} catch (\Throwable $e) {
    Storage::disk('public')->delete($imagePath);
    throw $e;
}

// Never delete an image still referenced by another follow-up.
if (
    $oldImagePath
    && $oldImagePath !== $imagePath
    && !LeadFollowup::query()
        ->where('file', $oldImagePath)
        ->exists()
) {
    Storage::disk('public')->delete($oldImagePath);
}

            return response()->json([
                'success' => true,
                'message' => 'Image updated successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating image: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Destroy a followup entry (payment-related) and record deletion audit.
     */
    public function destroyFollowup(Request $request, LeadFollowup $followup)
    {
        $user = auth()->user();
        if (! $user || ! $user->isSuperAdmin()) {
           // T-061: Legacy payment-follow-up deletion disabled.
            // Use the dedicated audited reversal workflow instead.
            return response()->json([
                'success' => false,
                'message' => 'Payment follow-up deletion is disabled. Use the approved payment reversal workflow.',
            ], 409);
        }

        // T-061: Legacy payment follow-up deletion is disabled
            // for every role, including Super Admin and Owner.
            // Payment correction must use an audited payment-specific reversal.
            return response()->json([
                'success' => false,
                'message' => 'Payment follow-up deletion is disabled. Use the payment reversal workflow.',
            ], 409);

        if (! in_array((int) $followup->status, [
            LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
            LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
        ], true)) {
            return response()->json(['success' => false, 'message' => 'Only payment-related followups can be deleted.'], 400);
        }

        try {
            // Capture related payment audit trail entries (including approved ones) before deletion
            try {
                $paymentAudits = \App\Models\PaymentAuditTrail::where('lead_followup_id', $followup->id)->get();
            } catch (\Throwable $e) {
                $paymentAudits = collect();
            }

            // Capture file path if exists so we can delete it and store it in audit details
            $filePath = $followup->file ?? null;

            // Build details payload for audit
            $details = [
                'followup' => $followup->toArray(),
                'payment_audits' => $paymentAudits->map(function ($p) {
                    return $p->toArray();
                })->toArray(),
                'file' => $filePath,
            ];

            // Create deletion audit record
            $audit = \App\Models\FollowupDeletionAudit::create([
                'id' => Str::uuid(),
                'followup_id' => $followup->id,
                'lead_id' => $followup->lead_id,
                'deleted_by_user_id' => $user->id,
                'created_by_user_id' => $followup->followed_by ?? null,
                'deleted_at' => now(),
                'deletion_reason' => $request->input('deletion_reason'),
                'details' => $details,
            ]);

            // Delete any payment audit trail entries (including approved ones)
            try {
                \App\Models\PaymentAuditTrail::where('lead_followup_id', $followup->id)->delete();
            } catch (\Throwable $e) {
                // ignore deletion errors; we still proceed to delete followup and record audit
            }

            // Delete stored file if exists
            try {
                if ($filePath) {
                    \Storage::disk('public')->delete($filePath);
                }
            } catch (\Throwable $e) {
                // ignore storage deletion errors
            }

            // Finally delete the followup record (this will also attempt cascaded deletes)
            $followup->delete();

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => true, 'message' => 'Followup deleted and audit recorded.']);
            }

            session()->flash('success', 'Followup deleted and audit recorded.');
            return redirect()->back();
        } catch (\Exception $e) {
            \Log::error('Error deleting followup: ' . $e->getMessage());
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Failed to delete followup.'], 500);
            }

            session()->flash('error', 'Failed to delete followup: ' . $e->getMessage());
            return redirect()->back();
        }
    }

    public function fetchServices($productIdCsv = null)
    {
        try {
            // Accept either path param CSV or query param 'productIds'
            $raw = $productIdCsv;
            if (empty($raw) && request()->has('productIds')) {
                $raw = request()->query('productIds');
            }

            $ids = [];
            if (is_string($raw)) {
                $ids = array_filter(array_map('trim', explode(',', $raw)));
            } elseif (is_array($raw)) {
                $ids = $raw;
            }

            if (empty($ids)) {
                return response()->json([]);
            }

            // Find services that have any of these product ids in their product_ids JSON array
            $query = Service::with(['extraServices' => function ($relationQuery) {
                $relationQuery->where('extra_services.status', 1)
                    ->select('extra_services.id', 'extra_services.extra_service', 'extra_services.extra_service_amount', 'extra_services.status');
            }]);
            $query->where(function ($q) use ($ids) {
                foreach ($ids as $id) {
                    $q->orWhereJsonContains('product_ids', $id);
                }
            });

            $services = $query->get();
            return response()->json($services);
        } catch (\Exception $e) {
            Log::error('Error in fetchServices: ' . $e->getMessage());
            return response()->json([], 500);
        }
    }

    public function getDnpLeads(Request $request)
    {
        $scope = getRepresentativeIds(auth()->user());
        $dnp = app(\App\Services\DnpCancellationService::class);
        $query = $dnp->listingQuery();
        if ($scope !== null) {
            $query->whereIn('representative_user_id', collect($scope)->all());
        }
        if ($request->filled('representative_user_id')) {
            $this->abortUnlessRepresentativeInScope($request->representative_user_id);
            $query->where('representative_user_id', $request->representative_user_id);
        }
        foreach (['from_date' => '>=', 'to_date' => '<='] as $field => $operator) {
            if ($request->filled($field)) {
                $boundary = Carbon::parse($request->input($field));
                $boundary = $field === 'from_date' ? $boundary->startOfDay() : $boundary->endOfDay();
                $query->whereHas('rideSegments', fn ($rides) => $rides->where('from_date', $operator, $boundary));
            }
        }
        foreach (['name' => 'name', 'email' => 'email', 'phone' => 'contact_number'] as $field => $column) {
            if ($request->filled($field)) {
                $query->whereHas('client', fn ($clients) => $clients->where($column, 'like', '%'.$request->input($field).'%'));
            }
        }
        $dnpLeads = $query->get()->filter(fn ($lead) => $dnp->visible($lead))->values();
        $services = Service::where('status', 1)->get();
        $staff = $this->getUsersInHierarchy();
        return $this->dnpQueueView($dnpLeads, $services, $staff);
    }
    private function dnpQueueView($dnpLeads, $services, $staff)
    {
        $leads = new \Illuminate\Database\Eloquent\Collection($dnpLeads->all());
        $leads->loadMissing(['client', 'representative', 'leadFollowups']);
        $presentation = app(\App\Services\LeadQueuePresentationService::class);
        $queueSummary = $presentation->dnp($leads);
        $queueServiceNames = $presentation->serviceNames($leads);
        return view('admin.pages.leads.dnp-leads', compact('dnpLeads', 'services', 'staff', 'queueSummary', 'queueServiceNames'));
    }

    /**
     * Check user available points in Airpoints system (AJAX)
     */
    public function checkUserPoints(Request $request)
    {
        try {
            $clientId = $request->input('client_id');

            if (!$clientId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Client ID is required'
                ], 400);
            }

            $client = Client::find($clientId);

            if (!$client) {
                return response()->json([
                    'success' => false,
                    'message' => 'Client not found'
                ], 404);
            }

            $airpointsService = app(AirpointsIntegrationService::class);
            $result = $airpointsService->getUserPoints($client);

            if ($result['success']) {
                return response()->json([
                    'success' => true,
                    'points' => $result['points'] ?? 0,
                    'customer_id' => $result['customer_id'] ?? null,
                    'message' => 'Points fetched successfully'
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'] ?? 'Failed to fetch points',
                    'points' => 0
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Error checking user points', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error checking user points: ' . $e->getMessage(),
                'points' => 0
            ], 500);
        }
    }

 private function applyClientDirectoryScope(
    Builder $query
): Builder {
    $currentUser =
        auth()->user();


    $representativeIds =
        getRepresentativeIds(
            $currentUser
        );


    if ($representativeIds !== null) {
        if ($representativeIds instanceof \Illuminate\Support\Collection) {
            $representativeIds = $representativeIds->all();
        }

        $representativeIds = array_values(array_filter((array) $representativeIds));

        if (empty($representativeIds)) {
            return $query->whereRaw('1 = 0');
        }

        $query->whereHas(
            'leads',
            function (
                Builder $leadQuery
            ) use (
                $representativeIds
            ) {
                $leadQuery->whereIn(
                    'representative_user_id',
                    $representativeIds
                );
            }
        );
    }


    return $query;
}

public function searchClients(Request $request)
{
    $data = $request->validate([
        'q' => ['nullable', 'string', 'max:100'],
        'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        'phone' => ['nullable', 'string', 'max:30'],
    ]);

    // Exact phone lookup for the Add Lead duplicate-client hint.
    if ($request->has('phone')) {
        return response()->json([
            'results' => $this->clientsMatchingPhone((string) ($data['phone'] ?? ''))
                ->map(fn ($client) => $this->addLeadClientResult($client))
                ->values(),
            'pagination' => ['more' => false],
        ]);
    }

    $term = trim($data['q'] ?? '');

    if (mb_strlen($term) < 2) {
        return response()->json([
            'results' => [],
            'pagination' => ['more' => false],
        ]);
    }

    $page = (int) ($data['page'] ?? 1);
    $limit = 20;

    $clients = $this->applyClientDirectoryScope(Client::query())
        ->where('status', 1)
        ->where(function ($query) use ($term) {
            $like = '%' . $term . '%';

            $query->where('name', 'ilike', $like)
                ->orWhere('email', 'ilike', $like)
                ->orWhere('contact_number', 'ilike', $like);
        })
        ->orderBy('name')
        ->orderBy('id')
        ->offset(($page - 1) * $limit)
        ->limit($limit + 1)
        ->get(self::ADD_LEAD_CLIENT_COLUMNS);

    $hasMore = $clients->count() > $limit;

    return response()->json([
        'results' => $clients->take($limit)
            ->map(fn ($client) => $this->addLeadClientResult($client))
            ->values(),
        'pagination' => ['more' => $hasMore],
    ]);
}

/** Client columns the Add Lead form uses to prefill a selected client. */
private const ADD_LEAD_CLIENT_COLUMNS = [
    'id', 'name', 'email', 'company_name', 'gst_number', 'contact_number',
    'alternate_number', 'date_of_birth', 'country_id', 'city_id', 'address',
];

/**
 * One Select2 result: the same text and prefill fields the Add Lead page
 * previously rendered as <option data-*> for every preloaded client.
 */
private function addLeadClientResult(Client $client): array
{
    $contact = explode('-', (string) ($client->contact_number ?? ''));
    $alternate = explode('-', (string) ($client->alternate_number ?? ''));

    return [
        'id' => $client->id,
        'text' => $client->name
            . ' | ' . ($client->contact_number ?: '-')
            . ' | ' . ($client->email ?: '-'),
        'client' => [
            'normalized_phone' => preg_replace('/\D+/', '', (string) ($client->contact_number ?? '')),
            'email' => $client->email,
            'phone' => $contact[1] ?? $client->contact_number,
            'phone_country_code' => $contact[0] ?? '',
            'alt_phone' => $alternate[1] ?? $client->alternate_number,
            'alt_phone_country_code' => $alternate[0] ?? '',
            'dob' => $client->date_of_birth,
            'country' => $client->country_id,
            'city' => $client->city_id,
            'company_name' => $client->company_name,
            'gst_number' => $client->gst_number,
            'address' => $client->address,
        ],
    ];
}

/**
 * Active clients in the user's directory scope whose contact number has
 * exactly the given digits (formatting such as +, spaces, dashes ignored).
 */
private function clientsMatchingPhone(string $phone)
{
    $digits = preg_replace('/\D+/', '', $phone);
    if (strlen($digits) < 5 || strlen($digits) > 20) {
        return collect();
    }

    $query = $this->applyClientDirectoryScope(Client::query())->where('status', 1);

    if (DB::getDriverName() === 'pgsql') {
        $query->whereRaw("regexp_replace(coalesce(contact_number, ''), '[^0-9]', '', 'g') = ?", [$digits]);
    } else {
        $query->where('contact_number', 'like', '%' . substr($digits, -4) . '%');
    }

    return $query->orderBy('name')->orderBy('id')->limit(50)
        ->get(self::ADD_LEAD_CLIENT_COLUMNS)
        ->filter(fn ($client) => preg_replace('/\D+/', '', (string) $client->contact_number) === $digits)
        ->take(20)
        ->values();
}


private function findClientsByPhone(
    string $countryCode,
    string $phone
) {
    $normalized = preg_replace(
        '/\D+/',
        '',
        $countryCode . $phone
    );

    if ($normalized === '') {
        return collect();
    }

    $driver = Client::query()
        ->getModel()
        ->getConnection()
        ->getDriverName();

    $expression = $driver === 'pgsql'
        ? "regexp_replace(contact_number, '[^0-9]', '', 'g')"
        : "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(contact_number, '+', ''), '-', ''), ' ', ''), '(', ''), ')', '')";

    return Client::query()
        ->whereRaw("{$expression} = ?", [$normalized])
        ->orderBy('id')
        ->get();
}


private function resolveCityId(
    ?string $countryId,
    ?string $cityValue
): ?string {
    $cityValue = trim((string) $cityValue);

    if ($cityValue === '') {
        return null;
    }

    if (!$countryId) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'country_id' => 'Select a country before entering a city.',
        ]);
    }

    if (Str::isUuid($cityValue)) {
        $city = City::query()
            ->whereKey($cityValue)
            ->where('country_id', $countryId)
            ->first();

        if (!$city) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'city' => 'The selected city does not belong to the country.',
            ]);
        }

        return $city->id;
    }

    $name = preg_replace('/\s+/u', ' ', $cityValue);

    if (mb_strlen($name) > 100) {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'city' => 'City name cannot exceed 100 characters.',
        ]);
    }

    return DB::transaction(function () use ($countryId, $name) {
        Country::query()->whereKey($countryId)->lockForUpdate()->firstOrFail();
        $existing = City::query()
            ->where('country_id', $countryId)
            ->whereRaw('LOWER(name) = LOWER(?)', [$name])
            ->first();

        if ($existing) {
            return $existing->id;
        }

        $city = City::create([
            'id' => (string) Str::uuid(),
            'country_id' => $countryId,
            'name' => mb_convert_case($name, MB_CASE_TITLE, 'UTF-8'),
            'status' => 1,
        ]);

        return $city->id;
    });
}

}
