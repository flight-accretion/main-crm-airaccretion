<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\User;
use App\Models\Client;
use App\Models\Vendor;
use function App\Helpers\getRepresentativeIds;
use App\Models\Product;
use App\Models\Service;
use App\Models\Voucher;
use setasign\Fpdi\Fpdi;
use App\Models\LeadRide;
use App\Models\UserType;
use App\Mail\VoucherMail;
use App\Models\LeadFollowup;
use App\Models\LeadPayment;
use Illuminate\Support\Str;
use Carbon\Carbon;
use App\Models\ExtraService;
use Illuminate\Http\Request;
use App\Models\LeadPassenger;
use App\Models\ServiceAddress;
use App\Services\BookingTravelDetailService;
use App\Models\LeadPaymentDetail;
use App\Models\LeadVendorPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use App\Models\LeadVendorPaymentDetail;
use App\Models\PaymentAuditTrail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Http\Controllers\SendMessageController;
use App\Jobs\SendVoucherNotification;
use App\Services\VoucherItineraryVersion;
use App\Services\VendorPricingService;
use App\Support\SafeUploadName;
use App\Support\WhatsAppPhoneNumber;
use App\Services\ActivityAuditService;

class VoucherController extends Controller
{
    /**
     * SendMessageController instance (injected).
     *
     * @var \App\Http\Controllers\SendMessageController
     */
    protected $sendMessageController;
    public function __construct(SendMessageController $sendMessageController)
    {
        $this->sendMessageController = $sendMessageController;
    }

    private function debugLog(string $message, array $context = []): void
    {
        if (config('crm.debug_flow_logs')) {
            Log::info($message, $context);
        }
    }

    private function abortUnlessCanViewVoucherLead(Lead $lead): void
    {
        $user = auth()->user();

        if (!$user) {
            abort(403, 'You are not allowed to access this voucher.');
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
            abort(403, 'You are not allowed to access this voucher.');
        }
    }

    private function abortUnlessCanManageVoucher(): void
    {
        $role = auth()->user()?->authorizationRole();

        if (
            !$role ||
            !(
                in_array($role, UserType::ADMIN_ROLES, true)
                || in_array($role, UserType::OPERATIONS_ROLES, true)
            )
        ) {
            abort(403, 'You are not allowed to manage vouchers.');
        }
    }

    private function abortUnlessCanViewVoucher(Voucher $voucher): void
    {
        $voucher->loadMissing('lead');

        if (!$voucher->lead) {
            abort(404, 'Voucher lead not found.');
        }

        $this->abortUnlessCanViewVoucherLead($voucher->lead);
    }

    /**
     * Store the first successful customer voucher delivery timestamp.
     *
     * This is intentionally write-once so repeated email / WhatsApp resends do
     * not change the original Operations KPI response time.
     */
    private function markVoucherCustomerSent(Voucher $voucher, string $via): void
    {
        Voucher::query()
            ->where('id', $voucher->id)
            ->whereNull('customer_sent_at')
            ->update([
                'customer_sent_at' => now(),
                'customer_sent_by' => $voucher->operation_team_user_id
                    ?: $voucher->created_by,
                'customer_sent_via' => $via,
                'updated_at' => now(),
            ]);
    }

    private function leadHasApprovedPayment(Lead $lead): bool
    {
        $followupIds = $lead->leadFollowups()->pluck('id');

        if ($followupIds->isEmpty()) {
            return false;
        }

        $query = PaymentAuditTrail::query()
            ->whereIn('lead_followup_id', $followupIds)
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->where(function ($query) {
                $query->where('paid_amount', '>', 0);

                if (Schema::hasColumn('payment_audit_trail', 'amount_received')) {
                    $query->orWhere('amount_received', '>', 0);
                }
            });

        return $query->exists();
    }

    private function voucherAlreadySentToCustomer(Voucher $voucher): bool
    {
        return !empty($voucher->customer_sent_at);
    }

    /**
     * Display a listing of leads with approved payments for voucher generation
     */
    public function index(Request $request)
    {
        $currentUser = auth()->user();
        $representatives = getRepresentativeIds($currentUser);

        // Get "Call Not Connected" service id
        $dnpService = Service::where('service', 'Call Not Connected')->first();
        $dnpServiceId = $dnpService ? $dnpService->id : null;

        // Queue chip: "pending" (default) is the original list - approved payment, no voucher yet.
        // "generated" / "sent" / "all" are read-only views of leads that already have a voucher.
        $voucherState = in_array($request->query('voucher_state'), ['pending', 'generated', 'sent', 'all'], true)
            ? $request->query('voucher_state')
            : 'pending';

        $buildQuery = function (string $state) use ($request, $representatives, $dnpServiceId) {
            // Base query - only leads with approved payments (pending: no voucher created yet)
            $query = Lead::query()
                ->whereHas('leadFollowups', function ($q) {
                    $q->whereHas('paymentAuditTrail', function ($pq) {
                        $pq->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                            ->where('paid_amount', '>', 0);
                    });
                });

            $this->applyVoucherStateScope($query, $state);

            $query
                ->where(function ($q) {
                    $q->where(function ($subQ) {
                        $subQ->whereNotNull('service_ids')
                            ->whereRaw("service_ids::text != '[]'");
                    })
                        ->orWhere(function ($subQ) {
                            $subQ->where(function ($nullServiceQ) {
                                $nullServiceQ->whereNull('service_ids')
                                    ->orWhereRaw("service_ids::text = '[]'")
                                    ->orWhereRaw("service_ids::text = 'null'");
                            })
                                ->whereDoesntHave('rideSegments');
                        });
                });

            if ($representatives) {
                $query->whereIn('representative_user_id', $representatives);
            }

            if ($dnpServiceId && !$request->filled('service_ids')) {
                $query->whereRaw("
                    replace(trim(both '\"' from service_ids::text), '\\', '') NOT LIKE ?
                ", ['%' . $dnpServiceId . '%']);
            }

            // Date filters
            if ($request->filled('from_date')) {
                $fromDate = Carbon::parse($request->from_date)->startOfDay();
                $query->whereHas('activeVoucherRideSegments', fn($q) => $q->where('from_date', '>=', $fromDate));
            }
            if ($request->filled('to_date')) {
                $toDate = Carbon::parse($request->to_date)->endOfDay();
                $query->whereHas('activeVoucherRideSegments', fn($q) => $q->where('to_date', '<=', $toDate));
            }

            // Client filters
            foreach (['name', 'email', 'phone'] as $field) {
                if ($request->filled($field)) {
                    $query->whereHas('client', fn($q) => $q->where($field === 'phone' ? 'contact_number' : $field, 'like', '%' . $request->$field . '%'));
                }
            }

            if ($request->filled('representative_user_id')) {
                $query->where('representative_user_id', $request->representative_user_id);
            }

            // Status filter (latest follow-up)
            if ($request->filled('status')) {
                $query->whereHas('leadFollowups', function ($q) use ($request) {
                    $q->where('status', $request->status)
                        ->whereIn('id', function ($subQuery) {
                            $subQuery->select('id')
                                ->from('lead_followups as lf1')
                                ->whereColumn('lf1.lead_id', 'lead_followups.lead_id')
                                ->orderBy('lf1.created_at', 'desc')
                                ->limit(1);
                        });
                });
            }

            return $query;
        };

        // Service / product filtering (PHP-based, unchanged rules)
        $applyJsonIdFilters = function ($leads) use ($request) {
            if ($request->filled('service_ids')) {
                $serviceIds = is_array($request->service_ids) ? $request->service_ids : [$request->service_ids];

                $leads = $leads->filter(function ($lead) use ($serviceIds) {
                    if (empty($lead->service_ids)) return false;

                    $json = trim($lead->service_ids, '"');
                    $json = str_replace('\\"', '"', $json);
                    $ids = json_decode($json, true);

                    $match = is_array($ids) && count(array_intersect($ids, $serviceIds)) > 0;
                    return $match;
                });
            }

            // Product filtering (PHP-based)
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

            return $leads;
        };

        $leads = $applyJsonIdFilters(
            $buildQuery($voucherState)
                ->with([
                    'client',
                    'representative',
                    'activeVoucherRideSegments',
                    'leadFollowups.followedBy',
                    'vouchers:id,lead_id,customer_sent_at,customer_sent_via,created_at',
                ])
                ->orderBy('created_at', 'desc')
                ->get()
        );

        // Summary cards + chip counts use the same filters as the table (only the queue state differs).
        $countRows = fn (string $state, array $with = []) => $applyJsonIdFilters(
            $buildQuery($state)->select('leads.id', 'leads.service_ids', 'leads.product_ids')->with($with)->get()
        );
        $pendingRows = $countRows('pending', ['activeVoucherRideSegments:id,lead_id,from_date,is_tba']);
        $sentRows = $countRows('sent', ['vouchers:id,lead_id,customer_sent_at']);
        $within48hLimit = now()->addHours(48);
        $voucherSummary = [
            'pending' => $pendingRows->count(),
            'within_48h' => $pendingRows->filter(fn ($lead) => $lead->activeVoucherRideSegments->contains(
                fn ($ride) => !$ride->is_tba && $ride->from_date && $ride->from_date->between(now(), $within48hLimit)
            ))->count(),
            'generated' => $countRows('generated')->count(),
            'sent' => $sentRows->count(),
            'sent_this_month' => $sentRows->filter(fn ($lead) => $lead->vouchers->contains(
                fn ($voucher) => $voucher->customer_sent_at && $voucher->customer_sent_at->isSameMonth(now())
            ))->count(),
        ];

        // Service names for the "Service" column (lead.service_ids holds Service ids).
        $serviceNames = Service::pluck('service', 'id');

        // Fetch supporting data
        $services = Service::where('status', 1)
            ->whereRaw("NOT (LOWER(service) LIKE ? OR LOWER(service) LIKE ?)", ['%call not connected%', '%no requirement%'])
            ->get();
        $products = Product::where('status', 1)
            ->whereRaw("NOT (LOWER(product) LIKE ? OR LOWER(product) LIKE ?)", ['%call not connected%', '%no requirement%'])
            ->get();

        $statusOptions = [
            0 => 'Initiated',
            1 => 'Active',
            2 => 'Cancelled',
            3 => 'Full Payment Received',
            4 => 'Partial Payment Received',
            5 => LeadFollowup::statusLabels()[LeadFollowup::STATUS_RIDE_COMPLETED],
            6 => 'Pending',
            7 => 'Reschedule',
            8 => 'Approve',
            9 => 'Reject'
        ];

        $staff = $this->getUsersInHierarchy() ?: collect([auth()->user()]);

        $leadsWithApprovedPayments = PaymentAuditTrail::where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->where('paid_amount', '>', 0)
            ->whereHas('leadFollowup', fn($q) => $q->whereIn('status', [
                LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
            ]))
            ->get()
            ->pluck('leadFollowup')
            ->filter()
            ->map(fn($lf) => $lf->lead_id)
            ->unique()
            ->values()
            ->toArray();

        return view('admin.pages.vouchers.index-voucher-generation', compact(
            'leads',
            'services',
            'products',
            'statusOptions',
            'staff',
            'leadsWithApprovedPayments',
            'voucherState',
            'voucherSummary',
            'serviceNames'
        ));
    }

    /**
     * Restrict the voucher queue to one chip state.
     *
     * pending   - no voucher yet (the original Voucher Generation list)
     * generated - voucher created, not sent to the client yet, ride still upcoming / TBA
     * sent      - voucher delivered to the client (email or WhatsApp)
     * all       - any of the three above
     */
    private function applyVoucherStateScope($query, string $state): void
    {
        $pending = fn ($q) => $q->whereDoesntHave('vouchers');
        $generated = fn ($q) => $q
            ->whereHas('vouchers', fn ($vq) => $vq->whereNull('customer_sent_at'))
            ->whereHas('activeVoucherRideSegments', fn ($rq) => $rq->where(fn ($dates) => $dates
                ->where('from_date', '>=', now()->startOfDay())
                ->orWhere('is_tba', true)));
        $sent = fn ($q) => $q->whereHas('vouchers', fn ($vq) => $vq->whereNotNull('customer_sent_at'));

        match ($state) {
            'generated' => $generated($query),
            'sent' => $sent($query),
            'all' => $query->where(fn ($q) => $q
                ->where(fn ($inner) => $pending($inner))
                ->orWhere(fn ($inner) => $generated($inner))
                ->orWhere(fn ($inner) => $sent($inner))),
            default => $pending($query),
        };
    }

    /**
     * Get users in hierarchy for filtering
     */
    private function getUsersInHierarchy()
    {
        $currentUser = auth()->user();

        if (!$currentUser || !$currentUser->userType) {
            return collect([]);
        }

        $userType = $currentUser->authorizationRole();

        // Super admin sees all
        if ($userType === UserType::SUPER_ADMIN) {
            return User::where('status', 1)->get();
        }

        // Get user IDs from hierarchy
        $userIds = getRepresentativeIds($currentUser);

        if (empty($userIds)) {
            return collect([$currentUser]);
        }

        return User::whereIn('id', $userIds)->where('status', 1)->get();
    }

    public function showVoucherForm($lead_id)
    {
        try {
            $lead = Lead::with([
                'client.country',
                'client.city.state',
                'client.city.country',
                'activeVoucherRideSegments.serviceAddress.city.state',
                'activeVoucherRideSegments.serviceAddress.city.country',
                'latestFollowup'
            ])->findOrFail($lead_id);

            $this->abortUnlessCanViewVoucherLead($lead);

            if (!$this->leadHasApprovedPayment($lead)) {
                return redirect()->route('admin.vouchers.index')
                    ->with('error', 'Voucher can be generated only after approved payment.');
            }

            // Check if voucher already exists for this lead
            $existingVoucher = Voucher::where('lead_id', $lead_id)->first();

            if ($existingVoucher) {
                // If voucher exists, fetch information from LeadVendorPayment and LeadVendorPaymentDetail
                return $this->showExistingVoucherForm($lead, $existingVoucher);
            }

            // Get latest followup to fetch selected services and extra services
            $latestFollowup = $lead->leadFollowups()
                ->orderBy('created_at', 'desc')
                ->first();

            // Debug output
            $this->debugLog('Followup data:', [
                'followup_id' => $latestFollowup?->id,
                'service_ids' => $latestFollowup?->service_ids,
                'extra_service_ids' => $latestFollowup?->extra_service_ids,
                'created_at' => $latestFollowup?->created_at
            ]);

            // Get selected services from latest followup
            $selectedServiceIds = $latestFollowup ?
                $this->cleanServiceIds($latestFollowup->service_ids) : [];

            $selectedExtraServiceIds = $latestFollowup ?
                $this->cleanServiceIds($latestFollowup->extra_service_ids) : [];

            // If no services in followup, use services from the lead itself as fallback
            if (empty($selectedServiceIds) && !empty($lead->service_ids)) {
                $leadServiceIds = is_string($lead->service_ids) ? json_decode($lead->service_ids, true) : $lead->service_ids;
                if (!empty($leadServiceIds)) {
                    $selectedServiceIds = $leadServiceIds;
                    $this->debugLog('Using services from lead as fallback:', [
                        'lead_service_ids' => $leadServiceIds
                    ]);
                }
            }

            // Debug: Log the processed IDs
            $this->debugLog('Processed IDs:', [
                'service_ids' => $selectedServiceIds,
                'extra_service_ids' => $selectedExtraServiceIds,
                'using_lead_fallback' => !empty($leadServiceIds ?? []) ? true : false
            ]);

            $selectedServices = Service::whereIn('id', $selectedServiceIds)->get();
            // $selectedExtraServices = ExtraService::whereIn('id', $selectedExtraServiceIds)->get();
            $selectedExtraServices =
            ExtraService::customerVisible()
                ->whereIn(
                    'id',
                    $selectedExtraServiceIds
                )
                ->get();

            // If we have service_details saved on the latest followup, use those to determine
            // the final (discounted) amounts for services and extra services. This ensures
            // the voucher shows the net amount after per-item discounts.
            $serviceDetails = [];
            if ($latestFollowup && $latestFollowup->service_details) {
                try {
                    $serviceDetails = is_string($latestFollowup->service_details) ? json_decode($latestFollowup->service_details, true) : $latestFollowup->service_details;
                } catch (\Exception $e) {
                    Log::warning('Failed to decode service_details for voucher generation: ' . $e->getMessage());
                }
            }

            // Apply discounted amounts to selected services
            foreach ($selectedServices as $service) {
                $detail = null;
                if (!empty($serviceDetails)) {
                    // firstWhere does not accept a closure as the key parameter in this context
                    // (it expects a key or key/value). Use first() with a closure instead.
                    $detail = collect($serviceDetails)->first(function ($d) use ($service) {
                        return ($d['type'] ?? null) === 'service' && ($d['id'] ?? null) == $service->id;
                    });
                }

                $service->voucher_original_amount =
                is_array($detail) &&
                is_numeric($detail['original_amount'] ?? null)
                    ? (float) $detail['original_amount']
                    : null;

                if ($detail) {
                    $original = floatval($detail['original_amount'] ?? $service->service_amount ?? 0);
                    $discount = floatval($detail['discount_amount'] ?? 0);
                    $service->amount = max(0, $original - $discount);
                } else {
                    // Fallback to the service's configured amount
                   $service->amount = $service->service_amount === null
                    ? null
                    : (float) $service->service_amount;
                }
            }

            // Apply discounted amounts to selected extra services
            foreach ($selectedExtraServices as $extraService) {
                $detail = null;
                if (!empty($serviceDetails)) {
                    // See note above: use first() with a closure to find matching extra_service detail
                    $detail = collect($serviceDetails)->first(function ($d) use ($extraService) {
                        return ($d['type'] ?? null) === 'extra_service' && ($d['id'] ?? null) == $extraService->id;
                    });
                }

                $extraService->voucher_original_amount =
                is_array($detail) &&
                is_numeric($detail['original_amount'] ?? null)
                    ? (float) $detail['original_amount']
                    : null;

                if ($detail) {
                    $original = (float) (
                        $detail['original_amount']
                        ?? $extraService->extra_service_amount
                        ?? 0
                    );

                    $discount = (float) ($detail['discount_amount'] ?? 0);

                    $extraService->amount = isset($detail['final_amount'])
                        ? (float) $detail['final_amount']
                        : max(0, $original - $discount);
                } else {
                    // Preserve NULL; explicit numeric zero stays zero.
                    $extraService->amount =
                        $extraService->extra_service_amount === null
                            ? null
                            : (float) $extraService->extra_service_amount;
                }
            }

            // If no services found, add some fallback for testing
            if ($selectedServices->isEmpty()) {
                $this->debugLog('No services found in followup, table will show empty with add buttons');
            }
            if ($selectedExtraServices->isEmpty()) {
                $this->debugLog('No extra services found in followup, table will show empty with add buttons');
            }
            // Load vendors for each service and extra service (ensure we assign collections, not relation objects)
            foreach ($selectedServices as $service) {
                try {
                    // Service::vendors() returns a Collection (not a relation). Call it directly.
                    $vendors = $service->vendors();
                    $service->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
                } catch (\Throwable $e) {
                    Log::warning('Unable to load vendors collection for service: ' . $service->id . ' - ' . $e->getMessage());
                    $service->vendors = collect();
                }
            }
            foreach ($selectedExtraServices as $extraService) {
                try {
                    $vendors = $extraService->vendors();
                    $extraService->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
                } catch (\Throwable $e) {
                    Log::warning('Unable to load vendors collection for extra service: ' . $extraService->id . ' - ' . $e->getMessage());
                    $extraService->vendors = collect();
                }
            }

            // Get all services and extra services for dropdown
            $allServices = Service::with(['extraServices' => function ($query) {
                $query->where('extra_services.status', 1)
                    ->select('extra_services.id', 'extra_services.extra_service', 'extra_services.extra_service_amount', 'extra_services.status');
            }])->where('status', 1)->get();
          $allExtraServices = ExtraService::customerVisible()
    ->where(function ($query) use ($selectedExtraServiceIds) {

        $query->where('status', 1);

        if (!empty($selectedExtraServiceIds)) {
            $query->orWhereIn(
                'id',
                $selectedExtraServiceIds
            );
        }

    })
    ->get();
            $serviceExtraServicesMap = $this->serviceExtraServicesMap($allServices);

            // Load vendors for dropdown services (assign collections)
            foreach ($allServices as $service) {
                try {
                    $vendors = $service->vendors();
                    $service->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
                } catch (\Throwable $e) {
                    Log::warning('Unable to load vendors for service in dropdown: ' . $service->id . ' - ' . $e->getMessage());
                    $service->vendors = collect();
                }
            }
            foreach ($allExtraServices as $extraService) {
                try {
                    $vendors = $extraService->vendors();
                    $extraService->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
                } catch (\Throwable $e) {
                    Log::warning('Unable to load vendors for extra service in dropdown: ' . $extraService->id . ' - ' . $e->getMessage());
                    $extraService->vendors = collect();
                }
            }

            // Debug: Log vendor counts for final verification
            $this->debugLog('Voucher form ready:', [
                'selected_services_count' => $selectedServices->count(),
                'selected_extra_services_count' => $selectedExtraServices->count(),
                'lead_id' => $lead->id,
                'followup_id' => $latestFollowup->id
            ]);

            // Get service addresses - show all initially, filtering will be done via JavaScript
            $serviceAddresses = \App\Models\ServiceAddress::where('status', 1)
                ->with(['service', 'product', 'city.state', 'city.country'])
                ->get();

            // Get operation team members: only users whose user type is one of OPERATIONS_ROLES
            $operationRoleNames = UserType::OPERATIONS_ROLES;
            $operationTypeIds = UserType::whereIn('user_type', $operationRoleNames)->pluck('id')->toArray();

            // If the logged-in user is super admin, show all operation users; otherwise scope to user's hierarchy
            $operationQuery = User::where('status', 1)
                ->select('id', 'name', 'email', 'contact_number')
                ->whereIn('user_type_id', $operationTypeIds);

            $currentUser = Auth::user();
            if ($currentUser && ! $currentUser->isSuperAdmin()) {
                // get allowed user ids from current user's hierarchy
                $allowed = $currentUser->getUsersInHierarchy()->pluck('id')->toArray();
                if (!empty($allowed)) {
                    $operationQuery->whereIn('id', $allowed);
                } else {
                    // if no allowed users, limit to current user only (fallback)
                    $operationQuery->where('id', $currentUser->id);
                }
            }

            $operationTeam = $operationQuery->get();

            // Check if handler sections should be shown
            $showHandlerSections = false;
            $isAirAmbulance = false;
            foreach ($selectedServices as $service) {
                $products = $service->getProducts();
                foreach ($products as $product) {
                    if ($product->is_private || $product->is_airambulance) {
                        $showHandlerSections = true;
                        if ($product->is_airambulance) {
                            $isAirAmbulance = true;
                        }
                        break 2;
                    }
                }
            }

            // Get pre-voucher passengers (from registration form) if they exist
            $preVoucherPassengers = $lead->preVoucherPassengers()
                ->whereNotNull('name')
                ->whereRaw("TRIM(name) != ''")
                ->get();

                /*
            |--------------------------------------------------------------------------
            | Completely separate Vendor Extra Service master
            |--------------------------------------------------------------------------
            */

            $allVendorExtraServices =
                ExtraService::vendorOnly()
                    ->where('status', 1)
                    ->orderBy('extra_service')
                    ->get();

            $allVendors =
                Vendor::query()
                    ->where('status', 1)
                    ->orderBy('name')
                    ->get();

            /*
            * New voucher has no vendor-only selections yet.
            */
            $selectedVendorExtraGroups = [];

            return view('admin.pages.vouchers.generate-voucher', compact(
                'lead',
                'selectedServices',
                'selectedExtraServices',
                'allServices',
                'allExtraServices',
                'serviceExtraServicesMap',
                'serviceAddresses',
                'operationTeam',
                'showHandlerSections',
                'isAirAmbulance',
                'preVoucherPassengers',
                'allVendorExtraServices',
                'allVendors',
                'selectedVendorExtraGroups'
            ))->with('registration_link', null)
                ->with('vendorPricingMatrix', app(VendorPricingService::class)->matrix($allVendors));
        } catch (\Exception $e) {
            Log::error('Error showing voucher form: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            return redirect()->back()->with('error', 'Error loading voucher form: ' . $e->getMessage());
        }
    }

    /**
     * Show existing voucher form with data from LeadVendorPayment
     */
    // private function showExistingVoucherForm($lead, $existingVoucher)
    // {
    //     try {
    //         // Fetch voucher with all related data including lead rides
    //         $voucher = Voucher::with([
    //             'operationTeamUser',
    //             'passengers',
    //             'vendorPayments.vendor',
    //             'vendorPayments.paymentDetails.service',
    //             //'vendorPayments.paymentDetails.extraService',
    //             'lead.rideSegments.serviceAddress.service',
    //             'lead.rideSegments.serviceAddress.city'
    //         ])->find($existingVoucher->id);

    //         // Get services and extra services from LeadVendorPaymentDetail
    //         $selectedServices = collect();
    //         $selectedExtraServices = collect();

    //         foreach ($voucher->vendorPayments as $vendorPayment) {
    //             foreach ($vendorPayment->paymentDetails as $detail) {
    //                 if ($detail->is_extra_service) {
    //                     $extraService = ExtraService::find($detail->service_id);
    //                     if ($extraService) {
    //                         $extraService->vendor_id = $vendorPayment->vendor_id;
    //                         $extraService->amount = $detail->service_amount;
    //                         $extraService->vendor_amount = $detail->vendor_service_amount;
    //                         $selectedExtraServices->push($extraService);
    //                     }
    //                 } else {
    //                     $service = Service::find($detail->service_id);
    //                     if ($service) {
    //                         $service->vendor_id = $vendorPayment->vendor_id;
    //                         $service->amount = $detail->service_amount;
    //                         $service->vendor_amount = $detail->vendor_service_amount;
    //                         $selectedServices->push($service);
    //                     }
    //                 }
    //             }
    //         }

    //         // If the lead has a latest followup with service_details, prefer those
    //         // per-item discounted amounts for displaying the voucher amounts.
    //         try {
    //             $leadLatestFollowup = $lead->leadFollowups()->orderBy('created_at', 'desc')->first();
    //             $leadServiceDetails = [];
    //             if ($leadLatestFollowup && $leadLatestFollowup->service_details) {
    //                 $leadServiceDetails = is_string($leadLatestFollowup->service_details) ? json_decode($leadLatestFollowup->service_details, true) : $leadLatestFollowup->service_details;
    //             }

    //             if (!empty($leadServiceDetails)) {
    //                 foreach ($selectedServices as $service) {
    //                     // Use first() with closure to avoid passing a Closure into data_get via firstWhere
    //                     $detail = collect($leadServiceDetails)->first(function ($d) use ($service) {
    //                         return ($d['type'] ?? null) === 'service' && ($d['id'] ?? null) == $service->id;
    //                     });
    //                     if ($detail) {
    //                         $orig = floatval($detail['original_amount'] ?? $service->service_amount ?? 0);
    //                         $disc = floatval($detail['discount_amount'] ?? 0);
    //                         $service->amount = max(0, $orig - $disc);
    //                     }
    //                 }

    //                 foreach ($selectedExtraServices as $extraService) {
    //                     $detail = collect($leadServiceDetails)->first(function ($d) use ($extraService) {
    //                         return ($d['type'] ?? null) === 'extra_service' && ($d['id'] ?? null) == $extraService->id;
    //                     });
    //                     if ($detail) {
    //                         $orig = floatval($detail['original_amount'] ?? $extraService->extra_service_amount ?? 0);
    //                         $disc = floatval($detail['discount_amount'] ?? 0);
    //                         $extraService->amount = max(0, $orig - $disc);
    //                     }
    //                 }
    //             }
    //         } catch (\Exception $e) {
    //             Log::warning('Unable to apply lead followup service_details to existing voucher amounts: ' . $e->getMessage());
    //         }

    //         // Load vendors for each service and extra service (ensure collections)
    //         foreach ($selectedServices as $service) {
    //             try {
    //                 $vendors = $service->vendors();
    //                 $service->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
    //             } catch (\Throwable $e) {
    //                 Log::warning('Unable to load vendors collection for service (existing voucher path): ' . $service->id . ' - ' . $e->getMessage());
    //                 $service->vendors = collect();
    //             }
    //         }
    //         foreach ($selectedExtraServices as $extraService) {
    //             try {
    //                 $vendors = $extraService->vendors();
    //                 $extraService->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
    //             } catch (\Throwable $e) {
    //                 Log::warning('Unable to load vendors collection for extra service (existing voucher path): ' . $extraService->id . ' - ' . $e->getMessage());
    //                 $extraService->vendors = collect();
    //             }
    //         }

    //         // Get all services and extra services for dropdown
    //         $allServices = Service::where('status', 1)->get();
    //         $allExtraServices = ExtraService::where('status', 1)->get();

    //         // Load vendors for dropdown services (ensure collections)
    //         foreach ($allServices as $service) {
    //             try {
    //                 $vendors = $service->vendors();
    //                 $service->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
    //             } catch (\Throwable $e) {
    //                 Log::warning('Unable to load vendors for service in dropdown (existing voucher path): ' . $service->id . ' - ' . $e->getMessage());
    //                 $service->vendors = collect();
    //             }
    //         }
    //         foreach ($allExtraServices as $extraService) {
    //             try {
    //                 $vendors = $extraService->vendors();
    //                 $extraService->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
    //             } catch (\Throwable $e) {
    //                 Log::warning('Unable to load vendors for extra service in dropdown (existing voucher path): ' . $extraService->id . ' - ' . $e->getMessage());
    //                 $extraService->vendors = collect();
    //             }
    //         }

    //         // Get service addresses - show all initially, filtering will be done via JavaScript
    //         $serviceAddresses = \App\Models\ServiceAddress::where('status', 1)
    //             ->with(['service', 'product', 'city.state', 'city.country'])
    //             ->get();

    //         // Get operation team members: only users whose user type is one of OPERATIONS_ROLES
    //         $operationRoleNames = UserType::OPERATIONS_ROLES;
    //         $operationTypeIds = UserType::whereIn('user_type', $operationRoleNames)->pluck('id')->toArray();

    //         $operationQuery = User::where('status', 1)
    //             ->select('id', 'name', 'email', 'contact_number')
    //             ->whereIn('user_type_id', $operationTypeIds);

    //         $currentUser = Auth::user();
    //         if ($currentUser && ! $currentUser->isSuperAdmin()) {
    //             $allowed = $currentUser->getUsersInHierarchy()->pluck('id')->toArray();
    //             if (!empty($allowed)) {
    //                 $operationQuery->whereIn('id', $allowed);
    //             } else {
    //                 $operationQuery->where('id', $currentUser->id);
    //             }
    //         }

    //         $operationTeam = $operationQuery->get();

    //         // Check if handler sections should be shown
    //         $showHandlerSections = false;
    //         $isAirAmbulance = false;
    //         foreach ($selectedServices as $service) {
    //             $products = $service->getProducts();
    //             foreach ($products as $product) {
    //                 if ($product->is_private || $product->is_airambulance) {
    //                     $showHandlerSections = true;
    //                     if ($product->is_airambulance) {
    //                         $isAirAmbulance = true;
    //                     }
    //                     break 2;
    //                 }
    //             }
    //         }

    //         return view('admin.pages.vouchers.generate-voucher', compact(
    //             'lead',
    //             'selectedServices',
    //             'selectedExtraServices',
    //             'allServices',
    //             'allExtraServices',
    //             'serviceAddresses',
    //             'operationTeam',
    //             'showHandlerSections',
    //             'isAirAmbulance',
    //             'voucher'
    //         ))->with('registration_link', $voucher->registrationLink());
    //     } catch (\Exception $e) {
    //         Log::error('Error showing existing voucher form: ' . $e->getMessage());
    //         throw $e;
    //     }
    // }

    /**
     * FIXED VERSION: Show existing voucher form with data from LeadVendorPayment
     * This version properly aggregates services from BOTH:
     * 1. Existing voucher (LeadVendorPaymentDetail)
     * 2. All approved follow-ups (including services added after voucher creation)
     */
    private function showExistingVoucherForm($lead, $existingVoucher)
    {
        try {
            // Fetch voucher with all related data including lead rides
            $voucher = Voucher::with([
                'operationTeamUser',
                'passengers',
                'vendorPayments.vendor',
                'vendorPayments.paymentDetails.service',
                'lead.activeVoucherRideSegments.serviceAddress.service',
                'lead.activeVoucherRideSegments.serviceAddress.city'
            ])->find($existingVoucher->id);

            // STEP 1: Get services already saved in the voucher (from LeadVendorPaymentDetail)
            // Store as a keyed array so we can preserve vendor assignments and amounts
            $voucherServiceIds = collect();
            $voucherExtraServiceIds = collect();
            $voucherServiceData = []; // Store vendor/amount info from voucher
            $voucherServiceRows = []; // Every saved vendor row per item (multi-vendor)

            $selectedVendorExtraGroups = [];
            foreach ($voucher->vendorPayments as $vendorPayment) {
                foreach ($vendorPayment->paymentDetails as $detail) {
                   if ($detail->is_extra_service) {

                $extraService =
                    ExtraService::find(
                        $detail->service_id
                    );

                /*
                |--------------------------------------------------------------------------
                | NEW vendor-only extra service
                |--------------------------------------------------------------------------
                */

                if (
                    $extraService
                    &&
                    $extraService->usage_scope
                        === ExtraService::SCOPE_VENDOR
                ) {

                    $vendorKey =
                        (string)
                        $vendorPayment->vendor_id;

                    if (
                        !isset(
                            $selectedVendorExtraGroups[
                                $vendorKey
                            ]
                        )
                    ) {

                        $selectedVendorExtraGroups[
                            $vendorKey
                        ] = [
                            'vendor_id' =>
                                $vendorPayment->vendor_id,

                            'items' => [],
                        ];
                    }

                    $selectedVendorExtraGroups[
                        $vendorKey
                    ]['items'][
                        $extraService->id
                    ] = [
                        'selected' => true,

                        'amount' =>
                            $detail
                                ->vendor_service_amount,
                    ];

                    /*
                    * IMPORTANT:
                    * Do not mix into Customer Extra Services.
                    */
                    continue;
                }


                /*
                |--------------------------------------------------------------------------
                | Existing / Customer ExtraService behaviour
                |--------------------------------------------------------------------------
                */

                $voucherExtraServiceIds->push(
                    $detail->service_id
                );

                $voucherServiceData[
                    'extra_' . $detail->service_id
                ] = [
                    'vendor_id' =>
                        $vendorPayment->vendor_id,

                    'amount' =>
                        $detail->service_amount,

                    'vendor_amount' =>
                        $detail
                            ->vendor_service_amount
                ];
                // Every row is kept so a multi-vendor item shows each vendor.
                $voucherServiceRows['extra_' . $detail->service_id][] =
                    $voucherServiceData['extra_' . $detail->service_id];

            } else {
                        $voucherServiceIds->push($detail->service_id);
                        $voucherServiceData['service_' . $detail->service_id] = [
                            'vendor_id' => $vendorPayment->vendor_id,
                            'amount' => $detail->service_amount,
                            'vendor_amount' => $detail->vendor_service_amount
                        ];
                        $voucherServiceRows['service_' . $detail->service_id][] =
                            $voucherServiceData['service_' . $detail->service_id];
                    }
                }
            }

            // Start with the voucher's LeadVendorPaymentDetail as the base.
            $allServiceIds = $voucherServiceIds
                ->unique()
                ->filter()
                ->values()
                ->all();

            $allExtraServiceIds = $voucherExtraServiceIds
                ->unique()
                ->filter()
                ->values()
                ->all();

            // STEP 2B: If there's a newer follow-up (created after the voucher) with
            // service info, treat it as the source of truth for WHICH services to display.
            // This handles both additions (new service after voucher) and deletions
            // (user removed a service and re-generated the voucher, which creates/updates
            // a follow-up with only the remaining services).
            // We only look at the LATEST such follow-up — older ones may still reference
            // services that were intentionally deleted.
            try {
                $latestFollowupAfterVoucher = $lead->leadFollowups()
                    ->where('created_at', '>', $voucher->created_at)
                    ->where(function ($q) {
                        $q->whereNotNull('extra_service_ids')
                            ->orWhereNotNull('service_ids');
                    })
                    ->orderBy('created_at', 'desc')
                    ->first();

                if ($latestFollowupAfterVoucher) {
                    // Use the latest follow-up's service selections as the definitive list.
                    // Voucher data ($voucherServiceData) is still used in STEP 4 for
                    // vendor assignments and amounts of services that were in the voucher.
                    $fuServiceIds = $this->cleanServiceIds($latestFollowupAfterVoucher->service_ids);
                    $fuExtraServiceIds = $this->cleanServiceIds($latestFollowupAfterVoucher->extra_service_ids);

                    if (!empty($fuServiceIds)) {
                        $allServiceIds = array_values(array_unique($fuServiceIds));
                    }

                    if (!empty($fuExtraServiceIds)) {
                        $allExtraServiceIds = array_values(array_unique($fuExtraServiceIds));
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Error merging follow-up services into existing voucher: ' . $e->getMessage());
            }

            $this->debugLog('Services for existing voucher (voucher + newer follow-ups merged)', [
                'voucher_id' => $voucher->id,
                'lead_id' => $lead->id,
                'voucher_services' => $allServiceIds,
                'voucher_extra_services' => $allExtraServiceIds
            ]);

            // STEP 4: Load actual service objects and apply amounts
            $selectedServices = collect();
            $selectedExtraServices = collect();

            // Load regular services
            foreach ($allServiceIds as $serviceId) {
                $service = Service::find($serviceId);
                if ($service) {
                    // Use voucher data if available (service was in original voucher)
                    $key = 'service_' . $serviceId;
                    if (isset($voucherServiceData[$key])) {
                        // One row per saved vendor allocation (was last-row-wins,
                        // which hid and then dropped other vendors on save).
                        foreach ($voucherServiceRows[$key] ?? [$voucherServiceData[$key]] as $row) {
                            $rowService = clone $service;
                            $rowService->vendor_id = $row['vendor_id'];
                            $rowService->amount = $row['amount'];
                            $rowService->vendor_amount = $row['vendor_amount'];
                            $selectedServices->push($rowService);
                        }
                        continue;
                    }
                    // New service added after voucher creation - use defaults
                    $service->amount = $service->service_amount;
                    // vendor_id will be null - user needs to assign vendor in UI
                    $selectedServices->push($service);
                }
            }

            // Load extra services
            foreach ($allExtraServiceIds as $extraServiceId) {
                $extraService = ExtraService::find($extraServiceId);
                if ($extraService) {
                    // Use voucher data if available (service was in original voucher)
                    $key = 'extra_' . $extraServiceId;
                    if (isset($voucherServiceData[$key])) {
                        foreach ($voucherServiceRows[$key] ?? [$voucherServiceData[$key]] as $row) {
                            $rowExtra = clone $extraService;
                            $rowExtra->vendor_id = $row['vendor_id'];
                            $rowExtra->amount = $row['amount'];
                            $rowExtra->vendor_amount = $row['vendor_amount'];
                            $selectedExtraServices->push($rowExtra);
                        }
                        continue;
                    }
                    // New extra service added after voucher creation - use defaults
                    $extraService->amount = $extraService->extra_service_amount;
                    // vendor_id will be null - user needs to assign vendor in UI
                    $selectedExtraServices->push($extraService);
                }
            }

            // STEP 5: Apply discounts from ALL followups' service_details (not just latest),
            // since services may come from different follow-ups. Later follow-ups take
            // priority for the same service/extra service.
            try {
                $allFollowups = $lead->leadFollowups()->orderBy('created_at', 'asc')->get();
                $mergedServiceDetails = [];

                foreach ($allFollowups as $fu) {
                    if ($fu->service_details) {
                        $fuDetails = is_string($fu->service_details)
                            ? json_decode($fu->service_details, true)
                            : $fu->service_details;
                        if (is_array($fuDetails)) {
                            foreach ($fuDetails as $d) {
                                $key = ($d['type'] ?? '') . '_' . ($d['id'] ?? '');
                                // Later follow-ups overwrite earlier ones for the same service
                                $mergedServiceDetails[$key] = $d;
                            }
                        }
                    }
                }

                $leadServiceDetails = array_values($mergedServiceDetails);

                // Restore saved Original Amount separately from customer/vendor amounts.
                foreach ($selectedServices as $service) {
                    $detail = $mergedServiceDetails['service_' . $service->id] ?? null;

                    $service->voucher_original_amount =
                        is_array($detail) &&
                        is_numeric($detail['original_amount'] ?? null)
                            ? (float) $detail['original_amount']
                            : null;
                }

                foreach ($selectedExtraServices as $extraService) {
                    $detail = $mergedServiceDetails[
                        'extra_service_' . $extraService->id
                    ] ?? null;

                    $extraService->voucher_original_amount =
                        is_array($detail) &&
                        is_numeric($detail['original_amount'] ?? null)
                            ? (float) $detail['original_amount']
                            : null;
                }

                if (!empty($leadServiceDetails)) {
                    // Apply discounts to regular services
                    foreach ($selectedServices as $service) {
                        $detail = collect($leadServiceDetails)->first(function ($d) use ($service) {
                            return ($d['type'] ?? null) === 'service' && ($d['id'] ?? null) == $service->id;
                        });
                        if ($detail && !isset($voucherServiceData['service_' . $service->id])) {
                            $orig = floatval($detail['original_amount'] ?? $service->service_amount ?? 0);
                            $disc = floatval($detail['discount_amount'] ?? 0);
                            $service->amount = max(0, $orig - $disc);
                        }
                    }

                    // Apply discounts to extra services
                    foreach ($selectedExtraServices as $extraService) {
                        $detail = collect($leadServiceDetails)->first(function ($d) use ($extraService) {
                            return ($d['type'] ?? null) === 'extra_service' && ($d['id'] ?? null) == $extraService->id;
                        });
                        if ($detail && !isset($voucherServiceData['extra_' . $extraService->id])) {
                            $orig = floatval($detail['original_amount'] ?? $extraService->extra_service_amount ?? 0);
                            $disc = floatval($detail['discount_amount'] ?? 0);
                            $extraService->amount = max(0, $orig - $disc);
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Unable to apply lead followup service_details to existing voucher amounts: ' . $e->getMessage());
            }

            // Load vendors for each service and extra service (ensure collections)
            foreach ($selectedServices as $service) {
                try {
                    $vendors = $service->vendors();
                    $service->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
                } catch (\Throwable $e) {
                    Log::warning('Unable to load vendors collection for service (existing voucher path): ' . $service->id . ' - ' . $e->getMessage());
                    $service->vendors = collect();
                }
            }
            foreach ($selectedExtraServices as $extraService) {
                try {
                    $vendors = $extraService->vendors();
                    $extraService->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
                } catch (\Throwable $e) {
                    Log::warning('Unable to load vendors collection for extra service (existing voucher path): ' . $extraService->id . ' - ' . $e->getMessage());
                    $extraService->vendors = collect();
                }
            }

            // Get all services and extra services for dropdown
            $allServices = Service::with(['extraServices' => function ($query) {
                $query->where('extra_services.status', 1)
                    ->select('extra_services.id', 'extra_services.extra_service', 'extra_services.extra_service_amount', 'extra_services.status');
            }])->where('status', 1)->get();
          $allExtraServices = ExtraService::customerVisible()
    ->where(function ($query) use ($allExtraServiceIds) {

        $query->where('status', 1);

        if (!empty($allExtraServiceIds)) {
            $query->orWhereIn(
                'id',
                $allExtraServiceIds
            );
        }

    })
    ->get();
            $serviceExtraServicesMap = $this->serviceExtraServicesMap($allServices);

            // Load vendors for dropdown services (ensure collections)
            foreach ($allServices as $service) {
                try {
                    $vendors = $service->vendors();
                    $service->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
                } catch (\Throwable $e) {
                    Log::warning('Unable to load vendors for service in dropdown (existing voucher path): ' . $service->id . ' - ' . $e->getMessage());
                    $service->vendors = collect();
                }
            }
            foreach ($allExtraServices as $extraService) {
                try {
                    $vendors = $extraService->vendors();
                    $extraService->vendors = $vendors instanceof \Illuminate\Support\Collection ? $vendors : collect($vendors);
                } catch (\Throwable $e) {
                    Log::warning('Unable to load vendors for extra service in dropdown (existing voucher path): ' . $extraService->id . ' - ' . $e->getMessage());
                    $extraService->vendors = collect();
                }
            }

            // Get service addresses - show all initially, filtering will be done via JavaScript
            $serviceAddresses = \App\Models\ServiceAddress::where('status', 1)
                ->with(['service', 'product', 'city.state', 'city.country'])
                ->get();

            // Get operation team members: only users whose user type is one of OPERATIONS_ROLES
            $operationRoleNames = UserType::OPERATIONS_ROLES;
            $operationTypeIds = UserType::whereIn('user_type', $operationRoleNames)->pluck('id')->toArray();

            $operationQuery = User::where('status', 1)
                ->select('id', 'name', 'email', 'contact_number')
                ->whereIn('user_type_id', $operationTypeIds);

            $currentUser = Auth::user();
            if ($currentUser && ! $currentUser->isSuperAdmin()) {
                $allowed = $currentUser->getUsersInHierarchy()->pluck('id')->toArray();
                if (!empty($allowed)) {
                    $operationQuery->whereIn('id', $allowed);
                } else {
                    $operationQuery->where('id', $currentUser->id);
                }
            }

            $operationTeam = $operationQuery->get();

            // Check if handler sections should be shown
            $showHandlerSections = false;
            $isAirAmbulance = false;
            foreach ($selectedServices as $service) {
                $products = $service->getProducts();
                foreach ($products as $product) {
                    if ($product->is_private || $product->is_airambulance) {
                        $showHandlerSections = true;
                        if ($product->is_airambulance) {
                            $isAirAmbulance = true;
                        }
                        break 2;
                    }
                }
            }

            $existingVendorExtraIds = [];

foreach (
    $selectedVendorExtraGroups
    as $group
) {

    $existingVendorExtraIds =
        array_merge(
            $existingVendorExtraIds,
            array_keys(
                $group['items'] ?? []
            )
        );
}

$existingVendorExtraIds =
    array_values(
        array_unique(
            $existingVendorExtraIds
        )
    );


$allVendorExtraServices =
    ExtraService::query()
        ->where(
            'usage_scope',
            ExtraService::SCOPE_VENDOR
        )
        ->where(function ($query) use ($existingVendorExtraIds) {

            $query->where(
                'status',
                1
            );

            if (
                !empty(
                    $existingVendorExtraIds
                )
            ) {

                $query->orWhereIn(
                    'id',
                    $existingVendorExtraIds
                );
            }
        })
        ->orderBy(
            'extra_service'
        )
        ->get();


$allVendors =
    Vendor::query()
        ->where('status', 1)
        ->orderBy('name')
        ->get();

            // Get pre-voucher passengers (from registration form) if they exist
            $preVoucherPassengers = $lead->preVoucherPassengers()
                ->whereNotNull('name')
                ->whereRaw("TRIM(name) != ''")
                ->get();

            return view('admin.pages.vouchers.generate-voucher', compact(
                'lead',
                'selectedServices',
                'selectedExtraServices',
                'allServices',
                'allExtraServices',
                'serviceExtraServicesMap',
                'serviceAddresses',
                'operationTeam',
                'showHandlerSections',
                'isAirAmbulance',
                'voucher',
                'preVoucherPassengers',
                'allVendorExtraServices',
                'allVendors',
                'selectedVendorExtraGroups',
            ))->with('registration_link', $voucher->registrationLink())
                ->with('vendorPricingMatrix', app(VendorPricingService::class)->matrix($allVendors));
        } catch (\Exception $e) {
            Log::error('Error showing existing voucher form: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Store voucher data
     */
    public function storeVoucher(Request $request)
    {
        $this->abortUnlessCanManageVoucher();
        $transactionLevel = DB::transactionLevel();

        try {
            // Filter out empty/null passengers from the request BEFORE validation
            if ($request->has('passengers') && is_array($request->passengers)) {
                $cleanedPassengers = [];
                foreach ($request->passengers as $passenger) {
                    // Only keep passengers that have name filled (age is optional)
                    if (!empty($passenger['name'])) {
                        $cleanedPassengers[] = $passenger;
                    }
                }
                // Replace the passengers array with cleaned version
                $request->merge(['passengers' => $cleanedPassengers]);

                $this->debugLog('Filtered passengers', [
                    'original_count' => count($request->passengers ?? []),
                    'cleaned_count' => count($cleanedPassengers)
                ]);
            }

            // Track and permanently delete any passengers the user removed in the UI (deleted_passenger_ids[])
            // We also keep the list so later transfer logic doesn't re-attach deleted pre-voucher passengers.
            $deletedPassengerIds = [];
            if ($request->has('deleted_passenger_ids')) {
                $deletedIds = array_filter((array) $request->input('deleted_passenger_ids'));
                $deletedPassengerIds = $deletedIds;
                if (!empty($deletedIds)) {
                    // LeadPassenger::whereIn('id', $deletedIds)->delete();
                    $this->debugLog('Deleted passengers via deleted_passenger_ids', ['deleted_ids' => $deletedIds]);
                }
            }
            // Define regex patterns as PHP variables to avoid escaping issues in inline rule strings
            $lettersRegex = '/^[\p{L}\s]+$/u'; // letters and spaces (unicode)
            // Do not use a fragile regex for narration (free-form user text). We'll validate narration as a string with a max length instead.

            // Custom validation with dynamic messages
            $rules = [
                'lead_id' => 'required|string|exists:leads,id',
                // Client name: only letters and spaces allowed (unicode letters supported)
                'client_name' => ['required', 'string', 'max:255'],
                'client_email' => 'required|email|max:255',
                'client_phone' => 'required|string|max:20',
                'client_whatsapp' => 'nullable|string|max:20',
                'operation_team_user_id' => 'required|exists:users,id',
                'services' => 'required|array|min:1',
                'services.*.service_id' => 'required|string|exists:services,id',
                'services.*.vendor_id' => 'required|exists:vendors,id',
                'services.*.amount' => 'required|numeric|min:0',
                'services.*.vendor_amount' => 'nullable|numeric|min:0',
                'extra_services' => 'nullable|array',
                'extra_services.*.extra_service_id' => 'required_with:extra_services|string|exists:extra_services,id',
                'extra_services.*.vendor_id' => 'required_with:extra_services|exists:vendors,id',
                'extra_services.*.amount' => 'required_with:extra_services|numeric|min:0',
                'extra_services.*.vendor_amount' => 'nullable|numeric|min:0',
                // Vendor-only Extra Services
                'vendor_extra_services' => 'nullable|array',

                'vendor_extra_services.*.vendor_id' =>
                    'nullable|exists:vendors,id',

                'vendor_extra_services.*.items' =>
                    'nullable|array',

                'vendor_extra_services.*.items.*.extra_service_id' =>
                    'nullable|string|exists:extra_services,id',

                'vendor_extra_services.*.items.*.selected' =>
                    'nullable|in:1',

                'vendor_extra_services.*.items.*.amount' =>
                    'nullable|numeric|min:0',
                'passengers' => 'required|array|min:1',
                'passengers.*.name' => 'required|string|max:255',
                'passengers.*.age' => 'nullable|integer|min:0|max:150',
                'passengers.*.contact_number' => 'nullable|string|max:20',
                'passengers.*.traveller_type' => 'nullable|string|in:adult,child,infant',
                'passengers.*.weight' => 'nullable|numeric|min:0|max:500',
                // Passenger document uploads: only images and pdf up to 5MB
                'passengers.*.front_document' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
                'passengers.*.back_document' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
                'extra_upload' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:2048',
                'rides' => 'nullable|array',
                'rides.*.id' => 'bail|required|uuid|distinct:ignore_case',
                'rides.*.is_tba' => 'nullable|boolean',
                'rides.*.service_date' => 'nullable|date',
                'rides.*.from_date' => 'nullable|date',
                'rides.*.to_date' => 'nullable|date',
                'rides.*.time_from' => 'nullable|date_format:H:i',
                'rides.*.time_to' => 'nullable|date_format:H:i',
                // Only letters and spaces allowed for city/contact person fields
                'rides.*.from_place' => ['nullable', 'string', 'max:255', 'regex:' . $lettersRegex],
                'rides.*.to_place' => ['nullable', 'string', 'max:255', 'regex:' . $lettersRegex],
                'rides.*.service_address_id' => 'nullable|exists:service_addresses,id',
                'rides.*.contact_person' => ['nullable', 'string', 'max:255', 'regex:' . $lettersRegex],
                'rides.*.contact_number' => 'nullable|string|max:20',
                // Handler and Additional person fields: names only letters/spaces, contacts numbers only
                'handler_person_name' => ['nullable', 'string', 'max:255', 'regex:' . $lettersRegex],
                'handler_person_phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]+$/'],
                'additional_person_name' => ['nullable', 'string', 'max:255', 'regex:' . $lettersRegex],
                'additional_person_phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]+$/'],
                'rides.*.total_time' => 'nullable|numeric',
                // Additional information: free-form text up to 2000 chars. Avoid regex to prevent PCRE errors on certain inputs.
                'naration' => ['nullable', 'string'],
            ];

            // Dynamic validation messages with row numbers
            $messages = [
                // Client Information Messages
                'client_name.required' => 'Client name is required.',
                'client_name.string' => 'Client name must be valid text.',
                'client_name.max' => 'Client name cannot exceed 255 characters.',
                //'client_name.regex' => 'Client name should contain only letters and spaces.',
                'client_email.required' => 'Client email is required.',
                'client_email.email' => 'Please enter a valid email address.',
                'client_email.max' => 'Client email cannot exceed 255 characters.',
                'client_phone.required' => 'Client phone number is required.',
                'client_phone.string' => 'Client phone must be valid text.',
                'client_phone.max' => 'Client phone cannot exceed 20 characters.',
                'client_whatsapp.string' => 'WhatsApp number must be valid text.',
                'client_whatsapp.max' => 'WhatsApp number cannot exceed 20 characters.',
                // Ride field messages for invalid characters
                'rides.*.from_place.regex' => 'Departure city should contain only letters and spaces.',
                'rides.*.to_place.regex' => 'Arrival city should contain only letters and spaces.',
                'rides.*.contact_person.regex' => 'Contact person should contain only letters and spaces.',
                'handler_person_name.regex' => 'Handler name should contain only letters and spaces.',
                'handler_person_name.max' => 'Handler name cannot exceed 255 characters.',
                'handler_person_phone.regex' => 'Handler contact should contain numbers only.',
                'handler_person_phone.max' => 'Handler contact cannot exceed 20 characters.',
                'additional_person_name.regex' => 'Additional person name should contain only letters and spaces.',
                'additional_person_name.max' => 'Additional person name cannot exceed 255 characters.',
                'additional_person_phone.regex' => 'Additional person contact should contain numbers only.',
                'additional_person_phone.max' => 'Additional person contact cannot exceed 20 characters.',
                // narration now validated by string length only

                // Operation Team Messages
                'operation_team_user_id.required' => 'Please select an operation team member.',
                'operation_team_user_id.exists' => 'Selected operation team member is invalid.',

                // Service & Vendor Messages
                'services.required' => 'At least one service must be added.',
                'services.min' => 'At least one service must be added.',

                // Passenger Messages
                'passengers.required' => 'At least one passenger must be added.',
                'passengers.min' => 'At least one passenger must be added.',

                // File Upload Messages
                'extra_upload.file' => 'Extra upload must be a file.',
                'extra_upload.mimes' => 'Extra upload must be a PDF, JPG, JPEG, or PNG file.',
                'extra_upload.max' => 'Extra upload file size cannot exceed 2MB.',
                // Passenger document messages (generic)
                'passengers.*.front_document.file' => 'Passenger front document must be a file.',
                'passengers.*.front_document.mimes' => 'Passenger front document must be JPG, JPEG, PNG, or PDF.',
                'passengers.*.front_document.max' => 'Passenger front document cannot exceed 5MB.',
                'passengers.*.back_document.file' => 'Passenger back document must be a file.',
                'passengers.*.back_document.mimes' => 'Passenger back document must be JPG, JPEG, PNG, or PDF.',
                'passengers.*.back_document.max' => 'Passenger back document cannot exceed 5MB.',
            ];

            // Add dynamic messages for services array
            if ($request->has('services')) {
                foreach ($request->services as $index => $service) {
                    $rowNumber = $index + 1;
                    $messages["services.{$index}.service_id.required"] = "Please select a service for row {$rowNumber}.";
                    $messages["services.{$index}.service_id.exists"] = "Selected service in row {$rowNumber} is invalid.";
                    $messages["services.{$index}.vendor_id.required"] = "Please select a vendor for row {$rowNumber}.";
                    $messages["services.{$index}.vendor_id.exists"] = "Selected vendor in row {$rowNumber} is invalid.";
                    $messages["services.{$index}.amount.required"] = "Service amount is required for row {$rowNumber}.";
                    $messages["services.{$index}.amount.numeric"] = "Service amount in row {$rowNumber} must be a number.";
                    $messages["services.{$index}.amount.min"] = "Service amount in row {$rowNumber} must be at least 0.";
                }
            }

            // Add dynamic messages for extra services array
            if ($request->has('extra_services')) {
                foreach ($request->extra_services as $index => $extraService) {
                    $rowNumber = $index + 1;
                    $messages["extra_services.{$index}.extra_service_id.required_with"] = "Please select an extra service for row {$rowNumber}.";
                    $messages["extra_services.{$index}.extra_service_id.exists"] = "Selected extra service in row {$rowNumber} is invalid.";
                    $messages["extra_services.{$index}.vendor_id.required_with"] = "Please select a vendor for extra service row {$rowNumber}.";
                    $messages["extra_services.{$index}.vendor_id.exists"] = "Selected vendor in extra service row {$rowNumber} is invalid.";
                    $messages["extra_services.{$index}.amount.required_with"] = "Extra service amount is required for row {$rowNumber}.";
                    $messages["extra_services.{$index}.amount.numeric"] = "Extra service amount in row {$rowNumber} must be a number.";
                    $messages["extra_services.{$index}.amount.min"] = "Extra service amount in row {$rowNumber} must be at least 0.";
                }
            }

            // Add dynamic messages for passengers array
            // Only relax passenger validation for the 'generate' action if no voucher exists yet for this lead.
            $action = $request->input('action');
            $existingVoucherForLead = null;
            if ($request->filled('lead_id')) {
                $existingVoucherForLead = Voucher::where('lead_id', $request->input('lead_id'))->first();
            }

            // if ($action === 'generate' && !$existingVoucherForLead) {
            //     // First-time generate: allow empty passenger fields so voucher can be created.
            //     $rules['passengers'] = 'nullable|array';
            //     $rules['passengers.*.name'] = 'nullable|string|max:255';
            //     $rules['passengers.*.age'] = 'nullable|integer|min:0|max:150';
            //     $rules['passengers.*.contact_number'] = 'nullable|string|max:20';
            //     $rules['passengers.*.traveller_type'] = 'nullable|string|in:adult,child,infant';
            //     $rules['passengers.*.weight'] = 'nullable|numeric|min:0|max:500';
            // } 
            if ($action === 'generate') {
                // First-time generate: allow empty passenger fields so voucher can be created.
                $rules['passengers'] = 'nullable|array';
                $rules['passengers.*.name'] = 'nullable|string|max:255';
                $rules['passengers.*.age'] = 'nullable|integer|min:0|max:150';
                $rules['passengers.*.contact_number'] = 'nullable|string|max:20';
                $rules['passengers.*.traveller_type'] = 'nullable|string|in:adult,child,infant';
                $rules['passengers.*.weight'] = 'nullable|numeric|min:0|max:500';
            } else {
                // Subsequent generates or other actions: enforce passenger required rules and messages
                $rules['passengers'] = 'required|array|min:1';
                $rules['passengers.*.name'] = 'required|string|max:255';
                $rules['passengers.*.age'] = 'nullable|integer|min:0|max:150';
                $rules['passengers.*.contact_number'] = 'nullable|string|max:20';
                $rules['passengers.*.traveller_type'] = 'nullable|string|in:adult,child,infant';
                $rules['passengers.*.weight'] = 'nullable|numeric|min:0|max:500';

                if ($request->has('passengers')) {
                    foreach ($request->passengers as $index => $passenger) {
                        $passengerNumber = $index + 1;
                        $messages["passengers.{$index}.name.required"] = "Passenger {$passengerNumber} name is required.";
                        $messages["passengers.{$index}.name.string"] = "Passenger {$passengerNumber} name must be valid text.";
                        $messages["passengers.{$index}.name.max"] = "Passenger {$passengerNumber} name cannot exceed 255 characters.";
                        $messages["passengers.{$index}.age.integer"] = "Passenger {$passengerNumber} age must be a valid number.";
                        $messages["passengers.{$index}.age.min"] = "Passenger {$passengerNumber} age must be at least 0.";
                        $messages["passengers.{$index}.age.max"] = "Passenger {$passengerNumber} age cannot exceed 150.";
                        $messages["passengers.{$index}.weight.numeric"] = "Passenger {$passengerNumber} weight must be a valid number.";
                        $messages["passengers.{$index}.weight.min"] = "Passenger {$passengerNumber} weight must be at least 0.";
                        $messages["passengers.{$index}.weight.max"] = "Passenger {$passengerNumber} weight cannot exceed 500 kg.";
                    }
                }
            }

            $validator = Validator::make($request->all(), $rules, $messages);

            // The same service/extra service may legitimately be split across
            // several vendors (one billable item, separate vendor liabilities).
            // The same item repeated for the SAME vendor is an accidental
            // duplicate: it would bill the customer twice (seen in legacy data
            // created by concurrent saves). Report it on the repeated row.
            $validator->after(function ($validator) use ($request) {
                foreach ([
                    ['services', 'service_id', Service::class, 'service', 'Service'],
                    ['extra_services', 'extra_service_id', ExtraService::class, 'extra_service', 'Extra service'],
                ] as [$field, $idKey, $model, $nameColumn, $label]) {
                    $seen = [];
                    foreach ((array) $request->input($field, []) as $index => $row) {
                        $itemId = (string) ($row[$idKey] ?? '');
                        $vendorId = (string) ($row['vendor_id'] ?? '');
                        if ($itemId === '' || $vendorId === '') {
                            continue;
                        }

                        $pair = $itemId . '|' . $vendorId;
                        if (!isset($seen[$pair])) {
                            $seen[$pair] = $index;
                            continue;
                        }

                        $itemName = $model::whereKey($itemId)->value($nameColumn) ?? $itemId;
                        $vendorName = \App\Models\Vendor::whereKey($vendorId)->value('name') ?? $vendorId;
                        $validator->errors()->add(
                            "{$field}.{$index}.{$idKey}",
                            "{$label} \"{$itemName}\" is already listed for vendor \"{$vendorName}\" in row "
                            . ((int) $seen[$pair] + 1) . '. Remove this duplicate row; use a different vendor '
                            . 'only for a genuine multi-vendor allocation.'
                        );
                    }
                }
            });

$validator->after(function ($validator) use ($request) {
    $groups = [
        [
            'key' => 'services',
            'id' => 'service_id',
            'model' => Service::class,
            'price_column' => 'service_amount',
        ],
        [
            'key' => 'extra_services',
            'id' => 'extra_service_id',
            'model' => ExtraService::class,
            'price_column' => 'extra_service_amount',
        ],
    ];

    foreach ($groups as $group) {
        $rows = $request->input($group['key'], []);

        if (!is_array($rows)) {
            continue;
        }

        $ids = collect($rows)
            ->filter(static fn ($row) => is_array($row))
            ->pluck($group['id'])
            ->filter()
            ->unique()
            ->all();

        $masterPrices = $group['model']::query()
            ->whereIn('id', $ids)
            ->pluck($group['price_column'], 'id');

        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }

            $id = (string) ($row[$group['id']] ?? '');

            if (
                $id === '' ||
                !$masterPrices->has($id)
            ) {
                continue;
            }

            // Existing ordinary amount validation still applies.
            $final = $row['amount'] ?? null;

            if (
                !is_numeric($final) ||
                !is_finite((float) $final) ||
                (float) $final < 0
            ) {
                $validator->errors()->add(
                    "{$group['key']}.{$index}.amount",
                    'Enter a valid Final Amount.'
                );
                continue;
            }

            // A genuine master price of 0 is NOT NULL.
            if ($masterPrices->get($id) !== null) {
                continue;
            }

            $original = $row['original_amount'] ?? null;

            if (
                !is_numeric($original) ||
                !is_finite((float) $original) ||
                (float) $original < 0 ||
                (float) $final > (float) $original
            ) {
                $validator->errors()->add(
                    "{$group['key']}.{$index}.original_amount",
                    'Original Amount is required and must be at least the Final Amount.'
                );
            }
        }
    }
});

            if ($validator->fails()) {
                // Log validation errors for debugging
                // dd($validator->errors()->toArray());
                Log::error('Voucher validation failed:', [
                    'errors' => $validator->errors()->toArray(),
                    'request_data' => $request->except(['_token', 'passengers.*.front_document', 'passengers.*.back_document', 'extra_upload'])
                ]);

                return redirect()->back()
                    ->withErrors($validator)
                    ->withInput()
                    ->with('error', 'Please check and fix the validation errors highlighted below.');
            }

            // Additional server-side date sanity checks: ensure to_date is same or after from_date for each ride
            if ($request->has('rides')) {
                $dateErrors = new \Illuminate\Support\MessageBag();
                foreach ($request->input('rides') ?? [] as $idx => $rideData) {
                    // skip if TBA
                    $isTba = isset($rideData['is_tba']) && ($rideData['is_tba'] == '1' || $rideData['is_tba'] === true);
                    if ($isTba) continue;

                    // If both from_date and to_date are provided, ensure to_date >= from_date
                    if (!empty($rideData['from_date']) && !empty($rideData['to_date'])) {
                        try {
                            $from = Carbon::parse($rideData['from_date'])->startOfDay();
                            $to = Carbon::parse($rideData['to_date'])->startOfDay();
                            if ($to->lt($from)) {
                                $dateErrors->add("rides.{$idx}.to_date", "To Date must be the same as or after From Date for trip " . ($idx + 1));
                            }
                        } catch (\Exception $e) {
                            // ignore parse errors here; base validator handles date format
                        }
                    }
                }

                if ($dateErrors->any()) {
                    // Merge with existing validator errors if any
                    return redirect()->back()->withErrors($dateErrors)->withInput()->with('error', 'Please fix the ride date errors.');
                }
            }

            DB::beginTransaction();

            // Serialize voucher saves per lead (same Lead-first lock order as
            // payment decisions/reversals) so concurrent saves cannot create
            // duplicate vouchers or duplicate vendor payment sets.
            Lead::whereKey($request->lead_id)->lockForUpdate()->first();

            // Legacy safety: a voucher holding two or more vendor-payment parents
            // for the SAME vendor (left by historical concurrent saves) cannot be
            // re-saved. The rebuild below keys old payment/refund history by
            // vendor, so one parent's history would overwrite the other's and be
            // orphaned or merged. Reject before any write until reconciled.
            $legacyVoucherId = Voucher::where('lead_id', $request->lead_id)->value('id');
            if ($legacyVoucherId) {
                $ambiguousVendorIds = LeadVendorPayment::duplicateParentVendorIds($legacyVoucherId);

                if ($ambiguousVendorIds->isNotEmpty()) {
                    $vendorNames = Vendor::whereIn('id', $ambiguousVendorIds->filter())->pluck('name')
                        ->when($ambiguousVendorIds->contains(null), fn ($names) => $names->push('No vendor'))
                        ->implode(', ');
                    DB::rollBack();
                    Log::warning('Voucher save blocked: duplicate vendor-payment parents', [
                        'voucher_id' => $legacyVoucherId,
                        'vendor_ids' => $ambiguousVendorIds->all(),
                    ]);

                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'This voucher has duplicate vendor-payment records for: ' . $vendorNames
                            . '. Saving is blocked to protect vendor payment and refund history; the duplicate '
                            . 'vendor-payment records require financial review and authorized reconciliation first.');
                }
            }

            // Update client information if it has changed
            $lead = Lead::with('client')->findOrFail($request->lead_id);
            $this->abortUnlessCanViewVoucherLead($lead);

            if (!$this->leadHasApprovedPayment($lead)) {
                DB::rollBack();
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'Voucher can be saved only after approved payment.');
            }

            if ($request->action === 'generate_and_send'
                && $lead->activeVoucherRideSegments()->doesntExist()
                && $lead->rideSegments()->cancelled()->exists()) {
                throw new \DomainException('Voucher delivery requires an active travel segment for this booking.');
            }

            $operationUser = User::with('userType')
                ->where('id', $request->operation_team_user_id)
                ->where('status', 1)
                ->first();

            if (
                !$operationUser ||
                !in_array(optional($operationUser->userType)->user_type, UserType::OPERATIONS_ROLES, true)
            ) {
                DB::rollBack();
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'Please select an active Operations user.');
            }

            $client = $lead->client;

            $clientUpdated = false;
            if ($client->name !== $request->client_name) {
                $client->name = $request->client_name;
                $clientUpdated = true;
            }
            if ($client->email !== $request->client_email) {
                $client->email = $request->client_email;
                $clientUpdated = true;
            }
            if ($client->contact_number !== $request->client_phone) {
                $client->contact_number = $request->client_phone;
                $clientUpdated = true;
            }
            if ($request->has('client_whatsapp') && $client->alternate_number !== $request->client_whatsapp) {
                $client->alternate_number = $request->client_whatsapp;
                $clientUpdated = true;
            }

            if ($clientUpdated) {
                $client->save();
                $this->debugLog('Client information updated for lead: ' . $request->lead_id);
            }

            // Update travel information if provided
            $this->updateTravelInformation($request, $lead);

            // Check if voucher already exists for this lead
            $existingVoucher = Voucher::where('lead_id', $request->lead_id)->first();

            if ($existingVoucher) {
                // Update existing voucher
                $voucherId = $existingVoucher->id;
                $oldVoucherValues = [
                    'status' => $existingVoucher->status,
                    'operation_team_user_id' => $existingVoucher->operation_team_user_id,
                    'naration' => $existingVoucher->naration,
                    'extra_upload' => $existingVoucher->extra_upload,
                ];

                // Handle extra upload first
                $extraUploadPath = $existingVoucher->extra_upload; // Keep existing path by default
                if ($request->hasFile('extra_upload')) {
                    // Delete old file if exists
                    if ($existingVoucher->extra_upload) {
                        Storage::disk('public')->delete($existingVoucher->extra_upload);
                    }

                    $file = $request->file('extra_upload');
                    $filename = SafeUploadName::make($file, 'extra_upload');
                    $extraUploadPath = $file->storeAs('vouchers/uploads', $filename, 'public');

                    // DEBUG: write stored path
                    try {
                        $debugPath = storage_path('logs/voucher-debug.txt');
                        $line = 'Existing voucher extra_upload saved: ' . ($extraUploadPath ?? 'null') . ' | exists_on_disk=' . (Storage::disk('public')->exists($extraUploadPath) ? 'yes' : 'no') . ' | time=' . date('c') . "\n";
                        @file_put_contents($debugPath, $line, FILE_APPEND | LOCK_EX);
                    } catch (\Throwable $e) {
                        // dd($e);
                        @file_put_contents('php://stderr', 'storeVoucher existing file write failed: ' . $e->getMessage() . "\n");
                    }
                }

                // Now update the voucher with all data including the upload path
                $existingVoucher->update([
                    'operation_team_user_id' => $request->operation_team_user_id,
                    'naration' => $request->naration,
                    'extra_upload' => $extraUploadPath,
                    'updated_at' => now(),
                    'registration_token' => $existingVoucher->registration_token ?? (string) Str::random(40)
                ]);

                app(ActivityAuditService::class)->record(
                    'voucher',
                    'updated',
                    $existingVoucher,
                    $oldVoucherValues,
                    [
                        'voucher_id' => $existingVoucher->id,
                        'status' => $existingVoucher->status,
                    ],
                    [
                        'lead_id' => $existingVoucher->lead_id,
                        'client_id' => $lead->client_id,
                    ]
                );

                // Collect existing LeadVendorPayment entries and their VendorPayment history so we can reassign
             $existingPayments =
    LeadVendorPayment::where(
        'voucher_id',
        $voucherId
    )->get();


$oldVendorPaymentsMap = [];

/*
|--------------------------------------------------------------------------
| NEW
|--------------------------------------------------------------------------
*/

$oldVendorRefundsMap = [];


$oldPaymentIds = [];


foreach ($existingPayments as $payment) {

    $key =
        is_null(
            $payment->vendor_id
        )
            ? 'null_vendor'
            : (string)
            $payment->vendor_id;


    /*
    |--------------------------------------------------------------------------
    | Existing vendor payment history
    |--------------------------------------------------------------------------
    */

    $oldVendorPaymentsMap[$key] =
        \App\Models\VendorPayment::where(
            'lead_vendor_payment_id',
            $payment->id
        )->get();


    /*
    |--------------------------------------------------------------------------
    | NEW: Vendor refund history
    |--------------------------------------------------------------------------
    */

    $oldVendorRefundsMap[$key] =
        \App\Models\VendorRefund::where(
            'lead_vendor_payment_id',
            $payment->id
        )->get();


    $oldPaymentIds[] =
        $payment->id;
}

                // Delete only passengers whose IDs were explicitly marked for deletion via deleted_passenger_ids
                // Do NOT delete all passengers; we'll update existing ones and create new ones below
                if (!empty($deletedPassengerIds)) {
                    LeadPassenger::whereIn('id', $deletedPassengerIds)
                        ->where('voucher_id', $voucherId)
                        ->delete();
                }
            } else {
                // Create new voucher
                $voucherId = (string) Str::uuid();
                $voucher = Voucher::create([
                    'id' => $voucherId,
                    'lead_id' => $request->lead_id,
                    'operation_team_user_id' => $request->operation_team_user_id,
                    'naration' => $request->naration,
                    'status' => 1,
                    'created_by' => auth()->id(),
                    'registration_token' => (string) Str::random(40)
                ]);

                app(ActivityAuditService::class)->record(
                    'voucher',
                    'generated',
                    $voucher,
                    [],
                    [
                        'voucher_id' => $voucher->id,
                        'status' => $voucher->status,
                    ],
                    [
                        'lead_id' => $voucher->lead_id,
                        'client_id' => $lead->client_id,
                    ]
                );

                // Handle extra upload for new voucher
                // if ($request->hasFile('extra_upload')) {
                //     $file = $request->file('extra_upload');
                //     $filename = time() . '_' . $file->getClientOriginalName();
                //     $path = $file->storeAs('vouchers/uploads', $filename, 'public');
                //     $voucher->update(['extra_upload' => $path]);

                //     try {
                //         $debugPath = storage_path('logs/voucher-debug.txt');
                //         $line = 'New voucher extra_upload saved: ' . ($path ?? 'null') . ' | exists_on_disk=' . (Storage::disk('public')->exists($path) ? 'yes' : 'no') . ' | time=' . date('c') . "\n";
                //         @file_put_contents($debugPath, $line, FILE_APPEND | LOCK_EX);
                //     } catch (\Throwable $e) {
                //         @file_put_contents('php://stderr', 'storeVoucher new file write failed: ' . $e->getMessage() . "\n");
                //     }
                // }

                if ($request->hasFile('extra_upload')) {

    $file = $request->file('extra_upload');
    $extension = strtolower($file->getClientOriginalExtension());

    if ($extension === 'pdf') {

        // Store PDF directly
        $filename = SafeUploadName::make($file, 'extra_upload');
        $path = $file->storeAs('vouchers/uploads', $filename, 'public');

    } else {

        // Convert image to PDF
        $image = imagecreatefromstring(file_get_contents($file->getRealPath()));

        if (!$image) {
            throw new \Exception('Unable to read uploaded image.');
        }

        $width  = imagesx($image);
        $height = imagesy($image);

        $orientation = $width > $height ? 'L' : 'P';

        $pdf = new \setasign\Fpdi\Fpdi($orientation, 'pt', [$width, $height]);

        $pdf->AddPage();

        $tempImage = storage_path('app/temp_' . uniqid() . '.jpg');

        imagejpeg($image, $tempImage, 100);
        imagedestroy($image);

        $pdf->Image($tempImage, 0, 0, $width, $height);

        $filename = (string) Str::uuid() . '.pdf';

        $relativePath = 'vouchers/uploads/' . $filename;
        $absolutePath = storage_path('app/public/' . $relativePath);

        if (!file_exists(dirname($absolutePath))) {
            mkdir(dirname($absolutePath), 0777, true);
        }

        $pdf->Output('F', $absolutePath);

        unlink($tempImage);

        $path = $relativePath;
    }

    $voucher->update([
        'extra_upload' => $path
    ]);
}
            }

            // Process all passengers from form: update existing ones (with IDs) and create new ones (without IDs)
            $lead = Lead::findOrFail($request->lead_id);

            if ($request->has('passengers') && is_array($request->passengers)) {
                foreach ($request->passengers as $index => $passengerData) {
                    // Skip passengers with empty name (age is optional)
                    if (empty($passengerData['name'])) {
                        continue;
                    }

                    // Skip passengers whose IDs were explicitly deleted via deleted_passenger_ids
                    if (!empty($passengerData['id']) && in_array($passengerData['id'], $deletedPassengerIds)) {
                        $this->debugLog('Skipping deleted passenger during form processing', ['passenger_id' => $passengerData['id']]);
                        continue;
                    }

                    // Determine if this is an existing passenger (has ID) or new (no ID)
                    if (!empty($passengerData['id'])) {
                        // Update existing passenger by ID
                        $passenger = LeadPassenger::query()
                            ->where(function ($query) use ($voucherId, $request) {
                                $query->where('voucher_id', $voucherId)
                                    ->orWhere(function ($query) use ($request) {
                                        $query->whereNull('voucher_id')
                                            ->where('lead_id', $request->lead_id);
                                    });
                            })
                            ->find($passengerData['id']);
                        if (!$passenger) {
                            throw new \InvalidArgumentException('The selected passenger does not belong to this booking.');
                        }
                        if ($passenger) {
                            $passenger->update([
                                'voucher_id' => $voucherId,
                                'name' => $passengerData['name'],
                                'age' => $passengerData['age'],
                                'contact_number' => $passengerData['contact_number'] ?? $passenger->contact_number,
                                'weight' => $passengerData['weight'] ?? $passenger->weight,
                            ]);

                            $this->debugLog('Updated existing passenger', ['passenger_id' => $passenger->id]);
                        }
                    } else {
                        // Create new passenger (no ID in form)
                        $passenger = LeadPassenger::create([
                            'id' => (string) Str::uuid(),
                            'voucher_id' => $voucherId,
                            'lead_id' => $request->lead_id,
                            'name' => $passengerData['name'],
                            'age' => $passengerData['age'],
                            'contact_number' => $passengerData['contact_number'] ?? null,
                            'weight' => $passengerData['weight'] ?? null,
                            'is_handler' => false,
                            'is_additional_person' => false,
                        ]);

                        $this->debugLog('Created new passenger', ['passenger_id' => $passenger->id]);
                    }

                    // Handle document uploads for both existing and new passengers
                    if ($request->hasFile("passengers.{$index}.front_document")) {
                        $file = $request->file("passengers.{$index}.front_document");
                        $filename = SafeUploadName::make($file, 'front');
                        $path = $file->storeAs('vouchers/documents', $filename, 'public');
                        $passenger->update(['front_document' => $path]);
                    }

                    if ($request->hasFile("passengers.{$index}.back_document")) {
                        $file = $request->file("passengers.{$index}.back_document");
                        $filename = SafeUploadName::make($file, 'back');
                        $path = $file->storeAs('vouchers/documents', $filename, 'public');
                        $passenger->update(['back_document' => $path]);
                    }
                }
            }

            // Store handler information if provided
            if ($request->has('handler_person_name') && !empty($request->handler_person_name)) {
                LeadPassenger::create([
                    'id' => (string) Str::uuid(),
                    'voucher_id' => $voucherId,
                    'name' => $request->handler_person_name,
                    'age' => 0, // Default age for handler
                    'contact_number' => $request->handler_person_phone ?? null,
                    //  'traveller_type' => 'adult',
                    'weight' => null,
                    'is_handler' => true,
                    'is_additional_person' => false,
                ]);
            }

            // Store additional person information if provided
            if ($request->has('additional_person_name') && !empty($request->additional_person_name)) {
                LeadPassenger::create([
                    'id' => (string) Str::uuid(),
                    'voucher_id' => $voucherId,
                    'name' => $request->additional_person_name,
                    'age' => 0, // Default age for additional person
                    'contact_number' => $request->additional_person_phone ?? null,
                    //'traveller_type' => 'adult',
                    'weight' => null,
                    'is_handler' => false,
                    'is_additional_person' => true,
                ]);
            }

            // Store service and vendor payment details
            // Group services and extra services by vendor so each vendor has a single LeadVendorPayment with summed totals
            $items = [];

            if ($request->has('services')) {
                foreach ($request->services as $serviceData) {
                    $items[] = [
                        'vendor_id' => $serviceData['vendor_id'] ?? null,
                        'service_id' => $serviceData['service_id'],
                        'service_amount' => $serviceData['amount'],
                        'vendor_service_amount' => $serviceData['vendor_amount'] ?? $serviceData['amount'],
                        'is_extra_service' => false,
                    ];
                }
            }

            if ($request->has('extra_services')) {
                foreach ($request->extra_services as $extraServiceData) {
                    $items[] = [
                        'vendor_id' => $extraServiceData['vendor_id'] ?? null,
                        // keep the same field stored previously for extra services
                        'service_id' => $extraServiceData['extra_service_id'],
                        'service_amount' => $extraServiceData['amount'],
                        'vendor_service_amount' => $extraServiceData['vendor_amount'] ?? $extraServiceData['amount'],
                        'is_extra_service' => true,
                    ];
                }
            }

            // Vendor-only extra services (validated and rendered by the form, and
            // reloaded from these detail rows) were never persisted, so every
            // voucher re-save deleted them. They are vendor liabilities only:
            // customer amount 0, excluded from customer invoices by scope.
            $vendorScopeExtraIds = ExtraService::query()
                ->where('usage_scope', ExtraService::SCOPE_VENDOR)
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->flip();

            foreach ((array) $request->input('vendor_extra_services', []) as $group) {
                $vendorId = $group['vendor_id'] ?? null;
                if (empty($vendorId)) {
                    continue;
                }

                foreach ((array) ($group['items'] ?? []) as $item) {
                    $extraId = (string) ($item['extra_service_id'] ?? '');
                    if (
                        ($item['selected'] ?? null) != 1
                        || $extraId === ''
                        || !isset($vendorScopeExtraIds[$extraId])
                    ) {
                        continue;
                    }

                    $items[] = [
                        'vendor_id' => $vendorId,
                        'service_id' => $extraId,
                        'service_amount' => 0,
                        'vendor_service_amount' => (float) ($item['amount'] ?? 0),
                        'is_extra_service' => true,
                    ];
                }
            }

            // Group by vendor_id (null vendors grouped together)
            $grouped = [];
            foreach ($items as $it) {
                $key = is_null($it['vendor_id']) ? 'null_vendor' : (string) $it['vendor_id'];
                if (!isset($grouped[$key])) {
                    $grouped[$key] = [
                        'vendor_id' => $it['vendor_id'],
                        'items' => [],
                        'total_service_amount' => 0,
                        'total_vendor_service_amount' => 0,
                    ];
                }

                $grouped[$key]['items'][] = $it;
                $grouped[$key]['total_service_amount'] += floatval($it['service_amount']);
                $grouped[$key]['total_vendor_service_amount'] += floatval($it['vendor_service_amount']);
            }

            // Create one LeadVendorPayment per vendor and attach all corresponding details
            $createdVendorPaymentIds = [];
            foreach ($grouped as $group) {
                $vendorPayment = LeadVendorPayment::create([
                    'id' => (string) Str::uuid(),
                    'lead_id' => $request->lead_id,
                    'voucher_id' => $voucherId,
                    'vendor_id' => $group['vendor_id'] ?? null,
                    'total_service_amount' => $group['total_service_amount'],
                    'total_vendor_service_amount' => $group['total_vendor_service_amount'],
                    'payment_status' => 1 // Assuming 1 means pending
                ]);

                // Save created id by vendor key so we can reassign old vendor payments if present
                $createdKey = is_null($vendorPayment->vendor_id) ? 'null_vendor' : (string) $vendorPayment->vendor_id;
                $createdVendorPaymentIds[$createdKey] = $vendorPayment->id;

                foreach ($group['items'] as $detail) {
                    LeadVendorPaymentDetail::create([
                        'id' => (string) Str::uuid(),
                        'lead_vendor_payment_id' => $vendorPayment->id,
                        'service_id' => $detail['service_id'],
                        'service_amount' => $detail['service_amount'],
                        'vendor_service_amount' => $detail['vendor_service_amount'],
                        'is_extra_service' => $detail['is_extra_service'],
                        'status' => 1 // Assuming 1 means pending
                    ]);
                }
            }

            // Reassign any historical VendorPayment records from old LeadVendorPayment ids to the newly created ones
            if (!empty($oldVendorPaymentsMap)) {
                foreach ($oldVendorPaymentsMap as $vendorKey => $vendorPayments) {
                    if (isset($createdVendorPaymentIds[$vendorKey]) && $vendorPayments->isNotEmpty()) {
                        $newLeadVendorPaymentId = $createdVendorPaymentIds[$vendorKey];
                        foreach ($vendorPayments as $hist) {
                            try {
                                $hist->lead_vendor_payment_id = $newLeadVendorPaymentId;
                                $hist->save();
                            } catch (\Exception $e) {
                                Log::warning('Could not reassign vendor payment history: ' . $e->getMessage());
                            }
                        }
                    }
                }

                /*
|--------------------------------------------------------------------------
| Reassign historical VendorRefund records
|--------------------------------------------------------------------------
*/

if (!empty($oldVendorRefundsMap)) {

    foreach (
        $oldVendorRefundsMap
        as $vendorKey => $vendorRefunds
    ) {

        if (
            !isset(
                $createdVendorPaymentIds[
                    $vendorKey
                ]
            )
            ||
            $vendorRefunds->isEmpty()
        ) {

            continue;
        }


        $newLeadVendorPaymentId =
            $createdVendorPaymentIds[
                $vendorKey
            ];


        foreach (
            $vendorRefunds
            as $refund
        ) {

            try {

                $refund->lead_vendor_payment_id =
                    $newLeadVendorPaymentId;

                $refund->save();


            } catch (\Throwable $e) {

                Log::warning(
                    'Could not reassign vendor refund history',
                    [
                        'vendor_refund_id' =>
                            $refund->id,

                        'old_vendor_key' =>
                            $vendorKey,

                        'new_lead_vendor_payment_id' =>
                            $newLeadVendorPaymentId,

                        'error' =>
                            $e->getMessage(),
                    ]
                );


                /*
                 * Important:
                 * Do not silently lose accounting records.
                 */

                throw $e;
            }
        }
    }
}

                // A vendor with recorded payments/refunds cannot be dropped from the
                // voucher: its old LeadVendorPayment would be deleted and that
                // history orphaned. Roll back instead (use vendor refund/cancellation).
                foreach (array_keys($oldVendorPaymentsMap + $oldVendorRefundsMap) as $vendorKey) {
                    $hasHistory = ($oldVendorPaymentsMap[$vendorKey] ?? collect())->isNotEmpty()
                        || ($oldVendorRefundsMap[$vendorKey] ?? collect())->isNotEmpty();

                    if ($hasHistory && !isset($createdVendorPaymentIds[$vendorKey])) {
                        throw new \RuntimeException(
                            'A vendor with recorded vendor payments or refunds cannot be removed from this voucher. '
                            . 'Record a vendor refund or cancellation instead.'
                        );
                    }
                }

                // Recreated rows start as pending; restore the stored status derived
                // from the carried-over payment/refund history (same rule as
                // VendorPaymentController) so a correction does not reset a paid vendor.
                foreach ($createdVendorPaymentIds as $vendorKey => $newLeadVendorPaymentId) {
                    $carried = ($oldVendorPaymentsMap[$vendorKey] ?? collect())->isNotEmpty()
                        || ($oldVendorRefundsMap[$vendorKey] ?? collect())->isNotEmpty();

                    if ($carried) {
                        $recreated = LeadVendorPayment::find($newLeadVendorPaymentId);
                        $recreated?->update(['payment_status' => $recreated->derived_payment_status]);
                    }
                }

                // After reassigning historical VendorPayment rows, delete old details and old LeadVendorPayment rows
                if (!empty($oldPaymentIds)) {
                    foreach ($oldPaymentIds as $oldId) {
                        LeadVendorPaymentDetail::where('lead_vendor_payment_id', $oldId)->delete();
                        LeadVendorPayment::where('id', $oldId)->delete();
                    }
                }
            }

            // Check for new services added to voucher and create follow-up entry if needed
            $this->createFollowUpForAddedServices($request, $lead, $existingVoucher);

            DB::commit();

            $successMessage = $existingVoucher ? 'Voucher updated successfully!' : 'Voucher generated successfully!';

            // Send registration link via WhatsApp for newly created vouchers
            // if (!$existingVoucher) {
            //     try {
            //         $voucher = Voucher::with('lead.client')->find($voucherId);
            //         if ($voucher) {
            //             $link = $voucher->registrationLink();
            //             if ($link) {
            //                 $clientName = $voucher->lead->client->name ?? 'Customer';
            //                 $whatsAppNumber = $voucher->lead->client->contact_number ?? null;

            //                 if (!empty($whatsAppNumber)) {
            //                     $whatsAppTemplate = 'Registration Link';
            //                     $whatsAppData = [$clientName, $link]; // {{1}} = name, {{2}} = link

            //                     $message = $this->sendMessageController->sendWhatsAppMessage(3, $whatsAppTemplate, $whatsAppData, $whatsAppNumber, $link);

            //                     if (isset($message['result']) && $message['result'] == false) {
            //                         Log::warning('WhatsApp registration link sending failed during voucher creation', [
            //                             'voucher' => $voucher->id, 
            //                             'message' => $message['message'] ?? 'Unknown error'
            //                         ]);
            //                     } else {
            //                         $this->debugLog('Registration link sent via WhatsApp during voucher creation', ['voucher' => $voucher->id]);
            //                     }
            //                 }
            //             }
            //         }
            //     } catch (\Exception $e) {
            //         Log::error('Error sending registration link during voucher creation: ' . $e->getMessage());
            //         // Don't fail the whole process for WhatsApp error
            //     }
            // }

            // Handle different actions
            if ($request->action === 'generate_and_send') {
                return $this->generateAndSendVoucherPdf($voucherId, $request);
            } else if ($request->action === 'generate') {
                // Redirect back to form with success message
                return redirect()->route('admin.vouchers.form', $request->lead_id)->with('success', $successMessage);
            } else {
                return redirect()->route('admin.vouchers.pdf', $voucherId)->with('success', $successMessage);
            }
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack($transactionLevel);
            }
            Log::error('Error storing voucher: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            return redirect()->back()
                ->with('error', 'Error processing voucher: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Generate voucher PDF
     */
    public function generateVoucherPdf(Request $request, $voucher_id)
    {
        try {
            $voucher = Voucher::with([
                'lead.client.country',
                'lead.client.city',
                'lead.activeVoucherRideSegments.serviceAddress.service',
                'lead.activeVoucherRideSegments.serviceAddress.city',
                'passengers',
                'operationTeamUser',
                'vendorPayments.vendor',
                'vendorPayments.paymentDetails.service',
                'lead.latestFollowup'
            ])->findOrFail($voucher_id);

            $this->abortUnlessCanManageVoucher();
            $this->abortUnlessCanViewVoucher($voucher);

            // Compute pending amount from PaymentAuditTrail (approved payments)
            // Ensure we fetch the actual latest followup (most recently created)
            $latestFollowup = $voucher->lead->leadFollowups()->orderBy('created_at', 'desc')->first();
            // Prefer followup total_amount; fallback to vendorPayments total_service_amount
            $totalAmount = optional($latestFollowup)->total_amount ?? $voucher->vendorPayments->sum('total_service_amount');
            $followupIds = $voucher->lead->leadFollowups->pluck('id')->toArray();
            $approvedPaid = 0;
            if (!empty($followupIds)) {
                $approvedPaid = PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
                    ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                    ->sum('paid_amount');
            }
            $pendingAmount = max(0, $totalAmount - $approvedPaid);
            // Generate PDF using DomPDF with regular voucher template
            $pdf = PDF::loadView('admin.pages.pdf.regular-voucher-pdf', compact('voucher', 'pendingAmount'));
            $pdf->setPaper('A4', 'portrait');

            // Resolve extra upload to a local filesystem path (same logic as generateAndSendVoucherPdf)
            $extraPdfPath = null;
            if ($voucher->extra_upload) {
                $extra = $voucher->extra_upload;
                if (filter_var($extra, FILTER_VALIDATE_URL)) {
                    $parsedPath = parse_url($extra, PHP_URL_PATH) ?: '';
                    $storagePrefix = '/storage/';
                    if (strpos($parsedPath, $storagePrefix) === 0) {
                        $relative = substr($parsedPath, strlen($storagePrefix));
                        $candidate = storage_path('app/public/' . ltrim($relative, '/'));
                    } else {
                        $relative = ltrim($parsedPath, '/');
                        $candidate = public_path($relative);
                        if (!file_exists($candidate)) {
                            $candidate = storage_path('app/public/' . $relative);
                        }
                    }
                } else {
                    $candidate = storage_path('app/public/' . ltrim($extra, '/'));
                }

                // if (isset($candidate) && file_exists($candidate)) {
                //     $extraPdfPath = $candidate;
                // } else {
                //     $extraPdfPath = null;
                //     Log::warning('Extra PDF path could not be resolved to a local file: ' . $voucher->extra_upload);
                // }
                if (isset($candidate) && file_exists($candidate)) {

             // Verify it is really a PDF
                $fp = fopen($candidate, 'rb');
                $header = fread($fp, 5);
                fclose($fp);

                if ($header === '%PDF-') {
                    $extraPdfPath = $candidate;
                } else {
                    Log::warning('extra_upload is not a valid PDF: ' . $candidate);
                    $extraPdfPath = null;
                }

            } else {

                $extraPdfPath = null;
            }
            }

            // Decide response disposition: preview (inline) when ?preview=1 is present
            $isPreview = $request->query('preview') ? true : false;

            // If extra is a PDF file, merge it; otherwise return DomPDF download/stream
            if ($extraPdfPath && file_exists($extraPdfPath)) {
                // Save base voucher temporarily
                $tempPath = storage_path('app/public/vouchers/temp-' . $voucher->id . '.pdf');
                if (!file_exists(dirname($tempPath))) {
                    mkdir(dirname($tempPath), 0777, true);
                }
                $pdf->save($tempPath);

                // Merge using FPDI
                $fpdi = new Fpdi();

                // Add voucher pages
                $pageCount = $fpdi->setSourceFile($tempPath);
                for ($i = 1; $i <= $pageCount; $i++) {
                    $templateId = $fpdi->importPage($i);
                    $size = $fpdi->getTemplateSize($templateId);
                    $fpdi->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $fpdi->useTemplate($templateId);
                }

                // Add extra pages
                $pageCount = $fpdi->setSourceFile($extraPdfPath);
                for ($i = 1; $i <= $pageCount; $i++) {
                    $templateId = $fpdi->importPage($i);
                    $size = $fpdi->getTemplateSize($templateId);
                    $fpdi->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $fpdi->useTemplate($templateId);
                }

                // Output merged PDF as download or inline preview
                $merged = $fpdi->Output('S');
                @unlink($tempPath);

                $disposition = $isPreview ? 'inline' : 'attachment';

                return response($merged, 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => $disposition . '; filename="voucher-' . $voucher->id . '.pdf"'
                ]);
            }

            // Fallback: return DomPDF download when there's no extra PDF or it couldn't be resolved
            if ($isPreview) {
                return $pdf->stream('voucher-' . $voucher->id . '.pdf');
            }

            return $pdf->download('voucher-' . $voucher->id . '.pdf');
        } catch (\Exception $e) {
            Log::error('Error generating voucher PDF: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error generating PDF: ' . $e->getMessage());
        }
    }

    /**
     * Generate and send voucher PDF
     */
    public function generateAndSendVoucherPdf($voucher_id, $request)
    {
        try {
            $voucher = Voucher::with([
                'lead.client.country',
                'lead.client.city',
                'lead.activeVoucherRideSegments.serviceAddress.service',
                'lead.activeVoucherRideSegments.serviceAddress.city',
                'passengers',
                'operationTeamUser',
                'vendorPayments.vendor',
                'vendorPayments.paymentDetails.service',
                'lead.latestFollowup'
            ])->findOrFail($voucher_id);

            if ($this->voucherTravelWasCancelled($voucher)) {
                return redirect()->back()->with('error', 'Voucher saved. Delivery requires an active travel segment for this booking.');
            }
            $itineraryVersion = VoucherItineraryVersion::forLead($voucher->lead);

            // File name + storage path on the public disk (storage/app/public/vouchers)
            $storePath = $this->voucherDeliveryPdfPath($voucher);
            $fullStoragePath = storage_path('app/public/' . $storePath);

            // Ensure the storage vouchers directory exists
            if (!file_exists(dirname($fullStoragePath))) {
                mkdir(dirname($fullStoragePath), 0777, true);
            }

            // Compute pending amount from PaymentAuditTrail (approved payments)
            // Ensure we fetch the actual latest followup (most recently created)
            $latestFollowup = $voucher->lead->leadFollowups()->orderBy('created_at', 'desc')->first();
            // Prefer followup total_amount; fallback to vendorPayments total_service_amount
            $totalAmount = optional($latestFollowup)->total_amount ?? $voucher->vendorPayments->sum('total_service_amount');
            $followupIds = $voucher->lead->leadFollowups->pluck('id')->toArray();
            $approvedPaid = 0;
            if (!empty($followupIds)) {
                $approvedPaid = PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
                    ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                    ->sum('paid_amount');
            }
            $pendingAmount = max(0, $totalAmount - $approvedPaid);

            // Generate PDF using DomPDF with regular voucher template
            $pdf = PDF::loadView('admin.pages.pdf.regular-voucher-pdf', compact('voucher', 'pendingAmount'));

            // Set paper size and orientation
            $pdf->setPaper('A4', 'portrait');

            // Resolve extra upload to a local filesystem path.
            // The stored value might be a relative storage path (e.g. "vouchers/..."),
            // or a full URL (e.g. http://localhost/storage/vouchers/...).
            $extraPdfPath = null;
            if ($voucher->extra_upload) {
                $extra = $voucher->extra_upload;

                // If it's a full URL, try to extract the path component and map to storage/public
                if (filter_var($extra, FILTER_VALIDATE_URL)) {
                    $parsedPath = parse_url($extra, PHP_URL_PATH) ?: '';
                    // If URL contains "/storage/" prefix (default Laravel public storage), strip it
                    $storagePrefix = '/storage/';
                    if (strpos($parsedPath, $storagePrefix) === 0) {
                        $relative = substr($parsedPath, strlen($storagePrefix));
                        $candidate = storage_path('app/public/' . ltrim($relative, '/'));
                    } else {
                        // Otherwise try mapping the URL path directly to public (fallback)
                        $relative = ltrim($parsedPath, '/');
                        $candidate = public_path($relative);
                        if (!file_exists($candidate)) {
                            $candidate = storage_path('app/public/' . $relative);
                        }
                    }
                } else {
                    // Not a URL: assume it's a relative storage path
                    $candidate = storage_path('app/public/' . ltrim($extra, '/'));
                }

                if (isset($candidate) && file_exists($candidate)) {
                    $extraPdfPath = $candidate;
                } else {
                    // If the resolved candidate doesn't exist, null it so merging is skipped
                    $extraPdfPath = null;
                    Log::warning('Extra PDF path could not be resolved to a local file: ' . $voucher->extra_upload);
                }
            }

            // Create merged (or base) voucher PDF file and return its full storage path
            $fullStoragePath = $this->saveVoucherPdfWithOptionalExtra($voucher, $pdf, $storePath);

            // Return public URL built from the public disk. This will produce
            // a URL like /storage/vouchers/voucher-....pdf which maps to
            // storage/app/public/vouchers via the storage:link symlink.
            $filePath = asset('storage/' . $storePath);

            $ride = $voucher->lead->activeVoucherRideSegments->first();

            // Data
            $data = [
                'voucher_id'     => $voucher->id,
                'client_name'    => $voucher->lead->client->name, // Client Name
                'service'        => $voucher->vendorPayments->first()?->paymentDetails->first()?->service?->service ?? 'N/A', // Service
                'pickup_date'    => $this->pickupDateLabel($ride), // Pickup Date
                'pickup_time'    => $this->pickupTimeLabel($ride), // Pickup Time
                'product'        => $voucher->vendorPayments->first()?->paymentDetails->first()?->service?->products->first()->product ?? 'N/A', // Product
                'location'       => $ride?->serviceAddress?->address ?? 'N/A',
                'contact_person' => $ride?->serviceAddress?->contact_person_name ?? 'N/A',
                'contact_number' => $ride?->serviceAddress?->contact_number ?? 'N/A',
                'map_link'       => $ride?->serviceAddress?->map_link ?? 'N/A',
                'naration'       => $voucher->naration ?? 'N/A', // Naration
            ];
            $whatsAppdata = [
                $data['client_name'],
                $data['service'],
                $data['pickup_date'],
                $data['pickup_time'],
                $data['product'],
                $data['location'],
                $data['contact_person'],
                $data['contact_number'],
                $data['map_link'],
                $data['naration'],
            ];

            // Prefer the client's WhatsApp/alternate number if available, otherwise use contact number
            $whatsAppNumber = !empty($voucher->lead->client->alternate_number)
                ? $voucher->lead->client->alternate_number
                : $voucher->lead->client->contact_number;
            // $whatsAppNumber = '+91-9870029314'; // Uncomment this line for local testing

            $type = 2; // message with file
            $whatsAppTemplate = 'customer_whatsapp_msg_0e';
            // Ensure $filePath is the public URL to the generated voucher file
            $filePath = asset('storage/' . $storePath);
            // Example fallback:
            // $filePath = 'https://webaccertionaviation.pleximus.co.in/storage/vouchers/documents/1755523270_front_image.png';

            // Send email (validate recipient)
            $emailTemplate = 'emails.voucher';
            // Use a descriptive booking confirmation subject instead of exposing the voucher id
            $subject = 'Booking Confirmation for ' . ($data['client_name'] ?? 'Client');
            $recipientEmail = $voucher->lead->client->email ?? null;
            if (empty($recipientEmail) || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                Log::warning('Invalid or missing recipient email for voucher send', ['voucher' => $voucher->id, 'email' => $recipientEmail]);
                return redirect()->back()->with('error', 'Client email is not available or invalid. Cannot send voucher email.');
            }
            SendVoucherNotification::dispatch($voucher->id, 'email', [
                'ride_ids' => $voucher->lead->activeVoucherRideSegments->modelKeys(),
                'itinerary_version' => $itineraryVersion,
                'pdf_path' => $storePath,
                'pdf_sha256' => hash_file('sha256', $fullStoragePath),
                'recipient' => $recipientEmail,
                'template' => $emailTemplate,
                'subject' => $subject,
                'data' => $data,
                'file' => $fullStoragePath,
            ]);
            SendVoucherNotification::dispatch($voucher->id, 'whatsapp', [
                'ride_ids' => $voucher->lead->activeVoucherRideSegments->modelKeys(),
                'itinerary_version' => $itineraryVersion,
                'pdf_path' => $storePath,
                'pdf_sha256' => hash_file('sha256', $fullStoragePath),
                'method' => 'sendWhatsAppMessage',
                'args' => [$type, $whatsAppTemplate, $whatsAppdata, $whatsAppNumber, $filePath],
            ]);

            // Return immediately; actual sending happens in queue jobs.
            return redirect()->back()->with('success', 'Voucher generated and queued for sending.');
        } catch (\Exception $e) {
            Log::error('Error generating and sending voucher PDF: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error generating PDF: ' . $e->getMessage());
        }
    }

    /**
     * Send voucher PDF via email
     */
    public function sendVoucherPdf($voucher_id)
    {
        try {
            $voucher = Voucher::with([
                'lead.client.country',
                'lead.client.city',
                'lead.activeVoucherRideSegments.serviceAddress',
                'passengers',
                'vendorPayments.paymentDetails.service'
            ])->findOrFail($voucher_id);

            $this->abortUnlessCanManageVoucher();
            $this->abortUnlessCanViewVoucher($voucher);

            if ($this->voucherTravelWasCancelled($voucher)) {
                return response()->json(['success' => false, 'message' => 'Voucher delivery requires an active travel segment for this booking.'], 422);
            }
            $itineraryVersion = VoucherItineraryVersion::forLead($voucher->lead);

            // File name + storage path on public disk
            $storePath = $this->voucherDeliveryPdfPath($voucher);
            $fullStoragePath = storage_path('app/public/' . $storePath);

            if (!file_exists(dirname($fullStoragePath))) {
                mkdir(dirname($fullStoragePath), 0777, true);
            }

            // Compute pending amount from PaymentAuditTrail (approved payments)
            // Ensure we fetch the actual latest followup (most recently created)
            $latestFollowup = $voucher->lead->leadFollowups()->orderBy('created_at', 'desc')->first();
            $totalAmount = optional($latestFollowup)->total_amount ?? $voucher->vendorPayments->sum('total_service_amount');
            $followupIds = $voucher->lead->leadFollowups->pluck('id')->toArray();
            $approvedPaid = 0;
            if (!empty($followupIds)) {
                $approvedPaid = PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
                    ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                    ->sum('paid_amount');
            }
            $pendingAmount = max(0, $totalAmount - $approvedPaid);

            // Generate PDF and save (merge if extra exists)
            $pdf = PDF::loadView('admin.pages.pdf.regular-voucher-pdf', compact('voucher', 'pendingAmount'));
            $pdf->setPaper('A4', 'portrait');
            $fullStoragePath = $this->saveVoucherPdfWithOptionalExtra($voucher, $pdf, $storePath);

            // Prepare email data (reuse same structure used elsewhere)
            $ride = $voucher->lead->activeVoucherRideSegments->first();
            $pickup_date = $this->pickupDateLabel($ride);
            $pickup_time = $this->pickupTimeLabel($ride);

            $data = [
                'voucher_id'     => $voucher->id,
                'client_name'    => $voucher->lead->client->name,
                'service'        => $voucher->vendorPayments->first()?->paymentDetails->first()?->service?->service ?? 'N/A',
                'pickup_date'    => $pickup_date,
                'pickup_time'    => $pickup_time,
                'product'        => $voucher->vendorPayments->first()?->paymentDetails->first()?->service?->products->first()->product ?? 'N/A',
                'location'       => $ride?->serviceAddress?->address ?? 'N/A',
                'contact_person' => $ride?->serviceAddress?->contact_person_name ?? 'N/A',
                'contact_number' => $ride?->serviceAddress?->contact_number ?? 'N/A',
                'map_link'       => $ride?->serviceAddress?->map_link ?? 'N/A',
                'naration'       => $voucher->naration ?? 'N/A',
            ];

            // Attach local storage path
            $fileUrl = $fullStoragePath; // attach local path

            $emailTemplate = 'emails.voucher';
            // Use a descriptive booking confirmation subject instead of exposing the voucher id
            $subject = 'Booking Confirmation for ' . ($data['client_name'] ?? 'Client');

            $recipientEmail = $voucher->lead->client->email ?? null;
            if (empty($recipientEmail) || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                Log::warning('Invalid or missing recipient email for voucher PDF send', ['voucher' => $voucher->id, 'email' => $recipientEmail]);
                // Do not unlink immediately; external providers may still fetch the file.
                // Optionally schedule cleanup of old voucher files.
                return response()->json(['success' => false, 'message' => 'Client email is not available or invalid. Cannot send voucher email.'], 400);
            }
            SendVoucherNotification::dispatch($voucher->id, 'email', [
                'ride_ids' => $voucher->lead->activeVoucherRideSegments->modelKeys(),
                'itinerary_version' => $itineraryVersion,
                'pdf_path' => $storePath,
                'pdf_sha256' => hash_file('sha256', $fullStoragePath),
                'recipient' => $recipientEmail,
                'template' => $emailTemplate,
                'subject' => $subject,
                'data' => $data,
                'file' => $fileUrl,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Voucher email has been queued for sending'
            ]);
        } catch (\Exception $e) {
            Log::error('Error sending voucher: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            return response()->json([
                'success' => false,
                'message' => 'Error sending voucher: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate voucher PDF and send via WhatsApp (AJAX)
     */
    public function sendVoucherWhatsApp($voucher_id)
    {
        try {

            $voucher = Voucher::with(['lead.client', 'lead.activeVoucherRideSegments.serviceAddress', 'vendorPayments.paymentDetails.service'])->findOrFail($voucher_id);

            $this->abortUnlessCanManageVoucher();
            $this->abortUnlessCanViewVoucher($voucher);

            if ($this->voucherTravelWasCancelled($voucher)) {
                return response()->json(['success' => false, 'message' => 'Voucher delivery requires an active travel segment for this booking.'], 422);
            }
            $itineraryVersion = VoucherItineraryVersion::forLead($voucher->lead);

            // Compute pending amount from PaymentAuditTrail (approved payments)
            // Ensure we fetch the actual latest followup (most recently created)
            $latestFollowup = $voucher->lead->leadFollowups()->orderBy('created_at', 'desc')->first();
            $totalAmount = optional($latestFollowup)->total_amount ?? $voucher->vendorPayments->sum('total_service_amount');
            $followupIds = $voucher->lead->leadFollowups->pluck('id')->toArray();
            $approvedPaid = 0;
            if (!empty($followupIds)) {
                $approvedPaid = PaymentAuditTrail::whereIn('lead_followup_id', $followupIds)
                    ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
                    ->sum('paid_amount');
            }

            $pendingAmount = max(0, $totalAmount - $approvedPaid);
            // Generate PDF to public storage temporarily
            // Save PDF to public disk so remote providers can fetch via /storage/...
            $storePath = $this->voucherDeliveryPdfPath($voucher);
            $fullStoragePath = storage_path('app/public/' . $storePath);
            if (!file_exists(dirname($fullStoragePath))) {
                mkdir(dirname($fullStoragePath), 0777, true);
            }

            $pdf = PDF::loadView('admin.pages.pdf.regular-voucher-pdf', compact('voucher', 'pendingAmount'));
            $pdf->setPaper('A4', 'portrait');
            $fullStoragePath = $this->saveVoucherPdfWithOptionalExtra($voucher, $pdf, $storePath);

            // Build data for WhatsApp - provide the 10 template variables expected by the template
            $firstVendorPayment = $voucher->vendorPayments->first();
            $firstDetail = $firstVendorPayment ? $firstVendorPayment->paymentDetails->first() : null;
            $serviceObj = $firstDetail ? ($firstDetail->service ?? null) : null;

            $ride = $voucher->lead->activeVoucherRideSegments->first();
            $pickup_date = $this->pickupDateLabel($ride);
            $pickup_time = $this->pickupTimeLabel($ride);

            $serviceName = $serviceObj->service ?? ($serviceObj->service_name ?? 'N/A');
            $productName = 'N/A';
            if ($serviceObj && isset($serviceObj->products) && $serviceObj->products->first()) {
                $productName = $serviceObj->products->first()->product ?? 'N/A';
            }

            $location = $ride && $ride->serviceAddress ? ($ride->serviceAddress->address ?? 'N/A') : 'N/A';
            $contact_person = $ride && $ride->serviceAddress ? ($ride->serviceAddress->contact_person_name ?? 'N/A') : 'N/A';
            $contact_number = $ride && $ride->serviceAddress ? ($ride->serviceAddress->contact_number ?? 'N/A') : 'N/A';
            $map_link = $ride && $ride->serviceAddress ? ($ride->serviceAddress->map_link ?? 'N/A') : 'N/A';

            $whatsAppdata = [
                $voucher->lead->client->name ?? 'Customer',           // client_name
                $serviceName,                                         // service
                $pickup_date,                                         // pickup_date
                $pickup_time,                                         // pickup_time
                $productName,                                         // product
                $location,                                            // location
                $contact_person,                                      // contact_person
                $contact_number,                                      // contact_number
                $map_link,                                            // map_link
                $voucher->naration ?? 'N/A',                          // naration
            ];

            // Ensure template variables are strings and exact count required by template
            $whatsAppdata = array_map(function ($v) {
                if (is_null($v)) return '';
                if (is_array($v) || is_object($v)) {
                    return json_encode($v);
                }
                return (string) $v;
            }, $whatsAppdata);

            // Validate WhatsApp number
            $whatsAppNumber = !empty($voucher->lead->client->alternate_number) ? $voucher->lead->client->alternate_number : $voucher->lead->client->contact_number;
            if (empty($whatsAppNumber)) {
                Log::warning('Missing WhatsApp number for voucher', ['voucher' => $voucher->id]);
                return response()->json(['success' => false, 'message' => 'Client WhatsApp number is not available'], 400);
            }

            $whatsAppNumber = WhatsAppPhoneNumber::e164(
                $whatsAppNumber,
                $voucher->lead->client->whatsapp_country_code
                    ?: $voucher->lead->client->contact_country_code
                    ?: null
            );

            $filePath = asset('storage/' . $storePath);
            $filename = 'voucher-' . $voucher->id . '.pdf';

            if (config('crm.debug_flow_logs')) {
                $this->debugLog('Queueing voucher WhatsApp via WhatsCRM Vouchers Account', [
                    'voucher' => $voucher->id,
                    'template' => 'customer_whatsapp_msg_ke',
                ]);
            }

            SendVoucherNotification::dispatch($voucher->id, 'whatsapp', [
                'ride_ids' => $voucher->lead->activeVoucherRideSegments->modelKeys(),
                'itinerary_version' => $itineraryVersion,
                'pdf_path' => $storePath,
                'pdf_sha256' => hash_file('sha256', $fullStoragePath),
                'method' => 'sendWhatsCrmVoucherMessage',
                'args' => [$whatsAppNumber, $whatsAppdata, $filePath, $filename, 'customer_whatsapp_msg_ke'],
            ]);

            return response()->json(['success' => true, 'message' => 'WhatsApp send queued']);
        } catch (\Exception $e) {
            Log::error('Error sending voucher via WhatsApp: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Delete the extra_upload attachment for a voucher
     */
    public function deleteAttachment(Request $request, $voucher_id)
    {
        try {
            $voucher = Voucher::findOrFail($voucher_id);

            $this->abortUnlessCanManageVoucher();
            $this->abortUnlessCanViewVoucher($voucher);

            if (empty($voucher->extra_upload)) {
                return redirect()->back()->with('error', 'No attachment found for this voucher.');
            }

            // Delete from public disk if exists
            try {
                if (Storage::disk('public')->exists($voucher->extra_upload)) {
                    Storage::disk('public')->delete($voucher->extra_upload);
                }
            } catch (\Throwable $e) {
                // Log and continue to null the DB reference
                Log::warning('Failed deleting voucher extra_upload file from disk: ' . $e->getMessage());
            }

            $voucher->extra_upload = null;
            //  $voucher->created_by = auth()->id() ?? $voucher->created_by;
            $voucher->save();

            return redirect()->back()->with('success', 'Attachment deleted successfully.');
        } catch (\Exception $e) {
            Log::error('Error deleting voucher attachment: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error deleting attachment: ' . $e->getMessage());
        }
    }

    /**
     * Resend registration link to client email and WhatsApp
     */
    public function resendRegistrationLink($voucher_id)
    {
        try {
            $voucher = Voucher::with('lead.client')->findOrFail($voucher_id);

            $this->abortUnlessCanManageVoucher();
            $this->abortUnlessCanViewVoucher($voucher);

            $link = $voucher->registrationLink();
            if (!$link) {
                return response()->json(['success' => false, 'message' => 'Registration link not available'], 400);
            }

            $emailTemplate = 'emails.registration_link';
            // Use a clearer subject for registration emails and avoid including the voucher id
            $subject = 'Passenger Registration Link for ' . ($voucher->lead->client->name ?? 'Client');
            $data = ['registration_link' => $link, 'client_name' => $voucher->lead->client->name];

            $recipientEmail = $voucher->lead->client->email ?? null;
            $whatsAppNumber = !empty($voucher->lead->client->alternate_number)
                ? $voucher->lead->client->alternate_number
                : $voucher->lead->client->contact_number;

            if (!empty($whatsAppNumber)) {
                $whatsAppNumber = WhatsAppPhoneNumber::e164(
                    $whatsAppNumber,
                    $voucher->lead->client->whatsapp_country_code
                        ?: $voucher->lead->client->contact_country_code
                        ?: null
                );
            }

            $this->debugLog('Resend registration link request', [
                'voucher' => $voucher->id,
                'email' => $recipientEmail,
                'whatsapp_number' => $whatsAppNumber,
                'link' => $link,
            ]);

            if (empty($recipientEmail) || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                Log::warning('Invalid or missing recipient email for resend registration link', ['voucher' => $voucher->id, 'email' => $recipientEmail]);
                return response()->json(['success' => false, 'message' => 'Client email is not available or invalid. Cannot resend registration link.'], 400);
            }
            SendVoucherNotification::dispatch($voucher->id, 'email', [
                'recipient' => $recipientEmail,
                'template' => $emailTemplate,
                'subject' => $subject,
                'data' => $data,
                'file' => null,
            ]);

            if (!empty($whatsAppNumber)) {
                SendVoucherNotification::dispatch($voucher->id, 'whatsapp', [
                    'method' => 'sendWhatsCrmRegistrationLinkMessage',
                    'args' => [$whatsAppNumber, [$voucher->lead->client->name, $link]],
                ]);
            }

            return response()->json(['success' => true, 'message' => 'Registration link queued for sending']);
        } catch (\Exception $e) {
            Log::error('Error resending registration link: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Send registration link via WhatsApp only
     */
    public function sendRegistrationLinkWhatsApp($voucher_id)
    {
        try {
            $voucher = Voucher::with('lead.client')->findOrFail($voucher_id);

            $this->abortUnlessCanManageVoucher();
            $this->abortUnlessCanViewVoucher($voucher);

            $link = $voucher->registrationLink();
            if (!$link) {
                return response()->json(['success' => false, 'message' => 'Registration link not available'], 400);
            }

            $clientName = $voucher->lead->client->name ?? 'Customer';
            $whatsAppNumber = !empty($voucher->lead->client->alternate_number) ? $voucher->lead->client->alternate_number : $voucher->lead->client->contact_number;

            $this->debugLog('Send registration link via WhatsApp-only request', [
                'voucher' => $voucher->id,
                'whatsapp_number' => $whatsAppNumber,
                'link' => $link,
            ]);

            if (empty($whatsAppNumber)) {
                return response()->json(['success' => false, 'message' => 'Client WhatsApp number is not available'], 400);
            }

            $whatsAppNumber = WhatsAppPhoneNumber::e164(
                $whatsAppNumber,
                $voucher->lead->client->whatsapp_country_code
                    ?: $voucher->lead->client->contact_country_code
                    ?: null
            );

            // Send WhatsApp with Registration Link template via WhatsCRM
            // Body values expected by sendWhatsCrmRegistrationLinkMessage: [client_name, full_link]
            $whatsAppData = [$clientName, $link];

            SendVoucherNotification::dispatch($voucher->id, 'whatsapp', [
                'method' => 'sendWhatsCrmRegistrationLinkMessage',
                'args' => [$whatsAppNumber, $whatsAppData],
            ]);

            return response()->json(['success' => true, 'message' => 'Registration link sent via WhatsApp successfully']);
        } catch (\Exception $e) {
            Log::error('Error sending registration link via WhatsApp: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    private function voucherTravelWasCancelled(Voucher $voucher): bool
    {
        return $voucher->lead->activeVoucherRideSegments->isEmpty()
            && $voucher->lead->rideSegments()->cancelled()->exists();
    }

    private function voucherDeliveryPdfPath(Voucher $voucher): string
    {
        return 'vouchers/voucher-' . $voucher->id . '-' . Str::uuid() . '.pdf';
    }

    private function pickupDateLabel($ride): string
    {
        if (!$ride || empty($ride->from_date)) {
            return '';
        }

        try {
            return Carbon::parse($ride->from_date)->format('jS F, Y');
        } catch (\Throwable $exception) {
            return '';
        }
    }

    private function pickupTimeLabel($ride): string
    {
        return app(BookingTravelDetailService::class)->rideTime($ride);
    }

    /**
     * Update travel information if provided in request
     */
    private function updateTravelInformation(Request $request, $lead)
    {
        // Lightweight test schemas may omit lead_followups (no completed ride then).
        $rideDetailsLocked = \Illuminate\Support\Facades\Schema::hasTable('lead_followups')
            && $lead->leadFollowups()
                ->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)
                ->exists();

        try {
            $updated = false;

            // Handle ride segments (travel information)
            if ($rides = $request->input('rides') ?? []) {
                $rideIds = array_map('strtolower', array_column($rides, 'id'));
                $segments = $lead->activeVoucherRideSegments()
                    ->whereKey($rideIds)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($rides as $rideData) {
                    if (!$segments->has(strtolower($rideData['id'] ?? ''))) {
                        throw new \DomainException(
                            'Travel segment is missing, cancelled, or belongs to another booking. Please refresh the voucher form.'
                        );
                    }
                }

                foreach ($rides as $rideData) {
                    $rideSegment = $segments->get(strtolower($rideData['id']));

                    $isTba = isset($rideData['is_tba']) &&
                        ($rideData['is_tba'] == '1' || $rideData['is_tba'] === true);

                    $rideSegment->is_tba = $isTba;

                    if ($isTba) {
                        $serviceDate = $rideData['service_date'] ?? null;
                        $fromDate = $rideData['from_date'] ?? $serviceDate;
                        $toDate = $rideData['to_date'] ?? $serviceDate ?? $fromDate;

                        if (!$rideSegment->from_date && $fromDate) {
                            $rideSegment->from_date = $fromDate . ' 00:00:00';
                        }

                        if (!$rideSegment->to_date && $toDate) {
                            $rideSegment->to_date = $toDate . ' 00:00:00';
                        }
                    } else {
                        // Handle date and time combination
                        $fromDate = null;
                        $toDate = null;

                        if (isset($rideData['service_date'])) {
                            // Single service date (same day service)
                            $serviceDate = $rideData['service_date'];
                            $fromTime = $rideData['time_from'] ?? null;
                            $toTime = $rideData['time_to'] ?? null;

                            $fromDate = $serviceDate . ' ' . ($fromTime ?: '00:00') . ':00';
                            $toDate = $serviceDate . ' ' . ($toTime ?: '00:00') . ':00';
                        } else {
                            // Multiple day service
                            if (isset($rideData['from_date'])) {
                                $fromDate = $rideData['from_date'] . ' ' . (($rideData['time_from'] ?? null) ?: '00:00') . ':00';
                            }
                            if (isset($rideData['to_date'])) {
                                $toDate = $rideData['to_date'] . ' ' . (($rideData['time_to'] ?? null) ?: '00:00') . ':00';
                            }
                        }

                        $rideSegment->from_date = $fromDate;
                        $rideSegment->to_date = $toDate;
                    }

                    // Update other ride details
                    if (isset($rideData['from_place'])) {
                        $rideSegment->from_place = $rideData['from_place'];
                    }
                    if (isset($rideData['to_place'])) {
                        $rideSegment->to_place = $rideData['to_place'];
                    }
                    if (isset($rideData['service_address_id'])) {
                        $rideSegment->service_address_id = $rideData['service_address_id'];
                    }
                    if (array_key_exists('total_time', $rideData)) {
                        $rideSegment->total_time = $rideData['total_time'];
                    }

                    // Completed rides are immutable (Wave 2 rule; no status or
                    // role may reopen them). Amount corrections stay allowed, but
                    // ride details posted with the voucher must be unchanged.
                    if ($rideDetailsLocked) {
                        $changed = collect(array_keys($rideSegment->getDirty()))
                            ->reject(fn ($key) => $key === 'updated_at')
                            ->reject(fn ($key) => $key === 'total_time'
                                && (float) $rideSegment->getOriginal('total_time') === (float) $rideSegment->total_time);

                        if (!$rideSegment->exists || $changed->isNotEmpty()) {
                            throw new \DomainException(
                                'Ride details of a completed ride cannot be changed.'
                            );
                        }
                    }

                    if (!$rideSegment->save()) {
                        throw new \DomainException('The travel segment could not be saved. Please refresh the voucher form.');
                    }

                    // Update service address contact information if provided
                    if (isset($rideData['service_address_id']) && $rideData['service_address_id']) {
                        $serviceAddress = ServiceAddress::find($rideData['service_address_id']);
                        if ($serviceAddress) {
                            $contactUpdated = false;

                            // Update contact person if provided and different
                            if (
                                isset($rideData['contact_person']) &&
                                $serviceAddress->contact_person_name !== $rideData['contact_person']
                            ) {
                                $serviceAddress->contact_person_name = $rideData['contact_person'];
                                $contactUpdated = true;
                            }

                            // Update contact number if provided and different
                            if (
                                isset($rideData['contact_number']) &&
                                $serviceAddress->contact_number !== $rideData['contact_number']
                            ) {
                                $serviceAddress->contact_number = $rideData['contact_number'];
                                $contactUpdated = true;
                            }

                            if (
                                isset($rideData['map_link']) &&
                                $serviceAddress->map_link !== $rideData['map_link']
                            ) {
                                $serviceAddress->map_link = $rideData['map_link'];
                                $contactUpdated = true;
                            }

                            if ($contactUpdated) {
                                $serviceAddress->save();
                                $this->debugLog('Service address contact updated for address: ' . $serviceAddress->id);
                            }
                        }
                    }

                    $updated = true;
                }
            }

            if ($updated) {
                $this->debugLog('Travel information updated for lead: ' . $lead->id);
            }

            return $updated;
        } catch (\Exception $e) {
            Log::error('Error updating travel information: ' . $e->getMessage());
            throw $e;
        }
    }

    protected function cleanServiceIds($ids)
    {
        if (empty($ids)) {
            return [];
        }

        if (is_array($ids)) {
            return array_map('strval', $ids);
        }

        // Remove escaped quotes if present
        $cleaned = str_replace('\"', '"', $ids);

        // Handle cases where the string might be double-encoded
        if (str_starts_with($cleaned, '"[')) {
            $cleaned = trim($cleaned, '"');
        }

        $decoded = json_decode($cleaned, true);

        return is_array($decoded) ? array_map('strval', $decoded) : [];
    }

    protected function saveVoucherPdfWithOptionalExtra($voucher, $pdf, $storePath)
    {
        // Ensure target directory exists
        $fullStoragePath = storage_path('app/public/' . $storePath);
        if (!file_exists(dirname($fullStoragePath))) {
            mkdir(dirname($fullStoragePath), 0777, true);
        }

        // Resolve extra_upload (if present) to local file
        $extraPdfPath = null;
        if (!empty($voucher->extra_upload)) {
            $extra = $voucher->extra_upload;
            if (filter_var($extra, FILTER_VALIDATE_URL)) {
                $parsedPath = parse_url($extra, PHP_URL_PATH) ?: '';
                $storagePrefix = '/storage/';
                if (strpos($parsedPath, $storagePrefix) === 0) {
                    $relative = substr($parsedPath, strlen($storagePrefix));
                    $candidate = storage_path('app/public/' . ltrim($relative, '/'));
                } else {
                    $relative = ltrim($parsedPath, '/');
                    $candidate = public_path($relative);
                    if (!file_exists($candidate)) {
                        $candidate = storage_path('app/public/' . $relative);
                    }
                }
            } else {
                $candidate = storage_path('app/public/' . ltrim($extra, '/'));
            }

            if (isset($candidate) && file_exists($candidate)) {
                $extraPdfPath = $candidate;
            } else {
                Log::warning('Extra PDF could not be resolved for voucher ' . $voucher->id . ': ' . $voucher->extra_upload);
                $extraPdfPath = null;
            }
        }

        if ($extraPdfPath && file_exists($extraPdfPath)) {
            // Save base voucher temporarily then merge
            $tempPath = $fullStoragePath . '.tmp';
            if (!file_exists(dirname($tempPath))) {
                mkdir(dirname($tempPath), 0777, true);
            }
            $pdf->save($tempPath);

            try {
                $fpdi = new Fpdi();
                // Add voucher pages
                $pageCount = $fpdi->setSourceFile($tempPath);
                for ($i = 1; $i <= $pageCount; $i++) {
                    $templateId = $fpdi->importPage($i);
                    $size = $fpdi->getTemplateSize($templateId);
                    $fpdi->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $fpdi->useTemplate($templateId);
                }

                // Add extra pages
                $pageCount = $fpdi->setSourceFile($extraPdfPath);
                for ($i = 1; $i <= $pageCount; $i++) {
                    $templateId = $fpdi->importPage($i);
                    $size = $fpdi->getTemplateSize($templateId);
                    $fpdi->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $fpdi->useTemplate($templateId);
                }

                // Save merged PDF to public storage
                file_put_contents($fullStoragePath, $fpdi->Output('S'));
            } catch (\Exception $e) {
                // If merge fails for any reason, fallback to saving base PDF only and log
                Log::error('FPDI merge failed for voucher ' . $voucher->id . ': ' . $e->getMessage());
                file_put_contents($fullStoragePath, $pdf->output());
            }

            @unlink($tempPath);
        } else {
            // No extra PDF, save base voucher only
            file_put_contents($fullStoragePath, $pdf->output());
        }

        return $fullStoragePath;
    }

    // Test Message
    public function sendTestMessage(Request $request)
    {
        $data = [
            'Bilal Shaikh',
            'TEST Service',
            '12:00 PM',
            'Mumbai',
            'TEST'
        ];

        $message = $this->sendMessageController->sendWhatsAppMessages(1, 'whatsapp_reminder', $data, '+91-9168272192');

        return response()->json(['message' => $message]);
    }

/**
 * Synchronize voucher service/extra-service changes back to LeadFollowup.
 *
 * IMPORTANT BUSINESS RULES:
 * - Voucher customer amount is authoritative for this booking.
 * - Vendor amount stays separate and is stored in LeadVendorPaymentDetail.
 * - Service/ExtraService master prices are NEVER changed here.
 * - Lead/follow-up status is NEVER changed by voucher save.
 * - Amount-only changes must also update the follow-up.
 */
private function createFollowUpForAddedServices(
    Request $request,
    $lead,
    $existingVoucher = null
) {
    try {
        $latestFollowup = $lead->leadFollowups()
            ->orderBy('created_at', 'desc')
            ->first();

        /*
        |--------------------------------------------------------------------------
        | 1. Build current Voucher service IDs + customer-facing amounts
        |--------------------------------------------------------------------------
        */

        $currentServiceIds = [];
        $currentExtraServiceIds = [];

        $currentServiceAmounts = [];
        $currentExtraServiceAmounts = [];

        $currentServiceOriginals = [];
       $currentExtraServiceOriginals = [];

       
if ($request->has('services') && is_array($request->services)) {
    foreach ($request->services as $serviceData) {
        if (empty($serviceData['service_id'])) {
            continue;
        }

        $serviceId = (string) $serviceData['service_id'];

        $currentServiceIds[] = $serviceId;

        // One billable item may be split across vendors: its customer amount
        // is the sum of its rows (same as the invoice), never the last row.
        $currentServiceAmounts[$serviceId] =
            ($currentServiceAmounts[$serviceId] ?? 0.0)
            + (isset($serviceData['amount'])
                ? (float) $serviceData['amount']
                : 0.0);

        // Must be inside foreach: capture each service separately.
        if (
            array_key_exists('original_amount', $serviceData)
            && $serviceData['original_amount'] !== null
            && $serviceData['original_amount'] !== ''
        ) {
            // Original is an item-level value repeated on each vendor row.
            $currentServiceOriginals[$serviceId] = max(
                $currentServiceOriginals[$serviceId] ?? 0.0,
                (float) $serviceData['original_amount']
            );
        }
    }
}

if (
    $request->has('extra_services')
    && is_array($request->extra_services)
) {
    foreach ($request->extra_services as $extraServiceData) {
        if (empty($extraServiceData['extra_service_id'])) {
            continue;
        }

        $extraServiceId =
            (string) $extraServiceData['extra_service_id'];

        $currentExtraServiceIds[] = $extraServiceId;

        $currentExtraServiceAmounts[$extraServiceId] =
            ($currentExtraServiceAmounts[$extraServiceId] ?? 0.0)
            + (isset($extraServiceData['amount'])
                ? (float) $extraServiceData['amount']
                : 0.0);

        // Capture every extra service, not only the last row.
        if (
            array_key_exists('original_amount', $extraServiceData)
            && $extraServiceData['original_amount'] !== null
            && $extraServiceData['original_amount'] !== ''
        ) {
            $currentExtraServiceOriginals[$extraServiceId] = max(
                $currentExtraServiceOriginals[$extraServiceId] ?? 0.0,
                (float) $extraServiceData['original_amount']
            );
        }
    }
}

        $currentServiceIds = array_values(
            array_unique($currentServiceIds)
        );

        $currentExtraServiceIds = array_values(
            array_unique($currentExtraServiceIds)
        );

        /*
        |--------------------------------------------------------------------------
        | 2. Read existing service IDs from latest follow-up
        |--------------------------------------------------------------------------
        */

        $followupServiceIds = [];
        $followupExtraServiceIds = [];

        if ($latestFollowup) {
            $followupServiceIds = $this->cleanServiceIds(
                $latestFollowup->service_ids ?? []
            );

            $followupExtraServiceIds = $this->cleanServiceIds(
                $latestFollowup->extra_service_ids ?? []
            );
        }

        /*
        |--------------------------------------------------------------------------
        | 3. Detect service additions/removals
        |--------------------------------------------------------------------------
        */

        $newServiceIds = array_diff(
            $currentServiceIds,
            $followupServiceIds
        );

        $newExtraServiceIds = array_diff(
            $currentExtraServiceIds,
            $followupExtraServiceIds
        );

        $removedServiceIds = array_diff(
            $followupServiceIds,
            $currentServiceIds
        );

        $removedExtraServiceIds = array_diff(
            $followupExtraServiceIds,
            $currentExtraServiceIds
        );

        /*
        |--------------------------------------------------------------------------
        | 4. Read latest follow-up pricing details
        |--------------------------------------------------------------------------
        */

        $existingServiceDetails = [];

        if ($latestFollowup && $latestFollowup->service_details) {
            $decoded = is_string($latestFollowup->service_details)
                ? json_decode(
                    $latestFollowup->service_details,
                    true
                )
                : $latestFollowup->service_details;

            if (is_array($decoded)) {
                foreach ($decoded as $detail) {
                    $key =
                        ($detail['type'] ?? '')
                        . '_'
                        . ($detail['id'] ?? '');

                    $existingServiceDetails[$key] = $detail;
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | 5. Detect amount-only changes
        |--------------------------------------------------------------------------
        |
        | Example:
        |
        | Yacht remains selected
        | ₹30,000 -> ₹28,000
        |
        | Old code would miss this because service ID did not change.
        |
        */

        $hasAmountChanges = false;

        foreach ($currentServiceAmounts as $serviceId => $submittedAmount) {
            $key = 'service_' . $serviceId;

            if (!isset($existingServiceDetails[$key])) {
                // A legacy follow-up may list the service but not its pricing
                // detail. Treat it as requiring synchronization so the voucher
                // can repair the incomplete historical row.
                if (in_array($serviceId, $followupServiceIds, true)) {
                    $hasAmountChanges = true;
                    break;
                }

                // New service is handled by the ID-difference check below.
                continue;
            }

            $detail = $existingServiceDetails[$key];

            $originalAmount = (float) (
                $detail['original_amount'] ?? 0
            );

            $discountAmount = (float) (
                $detail['discount_amount'] ?? 0
            );

            $existingCustomerAmount = max(
                0,
                $originalAmount - $discountAmount
            );

            if (
                abs(
                    $existingCustomerAmount
                    - (float) $submittedAmount
                ) > 0.009
            ) {
                $hasAmountChanges = true;
                break;
            }
        }

        if (!$hasAmountChanges) {
            foreach (
                $currentExtraServiceAmounts
                as $extraServiceId => $submittedAmount
            ) {
                $key = 'extra_service_' . $extraServiceId;

                if (!isset($existingServiceDetails[$key])) {
                    if (in_array($extraServiceId, $followupExtraServiceIds, true)) {
                        $hasAmountChanges = true;
                        break;
                    }

                    continue;
                }

                $detail = $existingServiceDetails[$key];

                $originalAmount = (float) (
                    $detail['original_amount'] ?? 0
                );

                $discountAmount = (float) (
                    $detail['discount_amount'] ?? 0
                );

                $existingCustomerAmount = max(
                    0,
                    $originalAmount - $discountAmount
                );

                if (
                    abs(
                        $existingCustomerAmount
                        - (float) $submittedAmount
                    ) > 0.009
                ) {
                    $hasAmountChanges = true;
                    break;
                }
            }
        }

        if (!$hasAmountChanges) {
    foreach ([
        ['service_', $currentServiceOriginals],
        ['extra_service_', $currentExtraServiceOriginals],
    ] as [$prefix, $originals]) {
        foreach ($originals as $id => $submittedOriginal) {
            $key = $prefix . $id;

            if (
                isset($existingServiceDetails[$key]) &&
                abs(
                    (float) ($existingServiceDetails[$key]['original_amount'] ?? 0)
                    - $submittedOriginal
                ) > 0.009
            ) {
                $hasAmountChanges = true;
                break 2;
            }
        }
    }
}

        $hasChanges =
            !empty($newServiceIds)
            || !empty($newExtraServiceIds)
            || !empty($removedServiceIds)
            || !empty($removedExtraServiceIds)
            || $hasAmountChanges;

        if (!$hasChanges) {
            Log::info(
                'No voucher service/amount changes to sync to follow-up',
                [
                    'lead_id' => $lead->id,
                    'services' => $currentServiceIds,
                    'extra_services' => $currentExtraServiceIds,
                ]
            );

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | 6. Build audit note
        |--------------------------------------------------------------------------
        */

        $action = $existingVoucher
            ? 'updated'
            : 'created';

        $notesAddition =
            "Services/Extra Services changed in voucher "
            . "(voucher {$action}):\n";

        if (!empty($newServiceIds)) {
            $names = Service::whereIn(
                'id',
                $newServiceIds
            )
                ->get()
                ->map(function ($service) {
                    return $service->service
                        ?? $service->service_name
                        ?? null;
                })
                ->filter()
                ->values()
                ->toArray();

            if (!empty($names)) {
                $notesAddition .=
                    "• New Services: "
                    . implode(', ', $names)
                    . "\n";
            }
        }

        if (!empty($newExtraServiceIds)) {
            $names = ExtraService::whereIn(
                'id',
                $newExtraServiceIds
            )
                ->pluck('extra_service')
                ->filter()
                ->values()
                ->toArray();

            if (!empty($names)) {
                $notesAddition .=
                    "• New Extra Services: "
                    . implode(', ', $names)
                    . "\n";
            }
        }

        if (!empty($removedServiceIds)) {
            $names = Service::whereIn(
                'id',
                $removedServiceIds
            )
                ->get()
                ->map(function ($service) {
                    return $service->service
                        ?? $service->service_name
                        ?? null;
                })
                ->filter()
                ->values()
                ->toArray();

            if (!empty($names)) {
                $notesAddition .=
                    "• Removed Services: "
                    . implode(', ', $names)
                    . "\n";
            }
        }

        if (!empty($removedExtraServiceIds)) {
            $names = ExtraService::whereIn(
                'id',
                $removedExtraServiceIds
            )
                ->pluck('extra_service')
                ->filter()
                ->values()
                ->toArray();

            if (!empty($names)) {
                $notesAddition .=
                    "• Removed Extra Services: "
                    . implode(', ', $names)
                    . "\n";
            }
        }

        if ($hasAmountChanges) {
            $notesAddition .=
                "• Customer service amount(s) updated\n";
        }

        $notesAddition .=
            "(Changed during voucher {$action} on "
            . now()->format('Y-m-d H:i')
            . ")";

        /*
        |--------------------------------------------------------------------------
        | 7. Build authoritative service_details from Voucher amounts
        |--------------------------------------------------------------------------
        |
        | Example:
        |
        | Master price = 35,000
        | Sales price  = 30,000
        | Ops changes  = 28,000
        |
        | original_amount = 35,000
        | discount_amount = 7,000
        | displayed/final = 28,000
        |
        | This keeps existing service_details compatibility.
        |
        */

        $serviceAmountTotal = 0;
        $serviceDetailsArray = [];

        if (!empty($currentServiceIds)) {
            $services = Service::whereIn(
                'id',
                $currentServiceIds
            )->get();

            foreach ($services as $service) {
                $serviceId = (string) $service->id;
                $key = 'service_' . $serviceId;

                $submittedAmount = array_key_exists(
                    $serviceId,
                    $currentServiceAmounts
                )
                    ? (float) $currentServiceAmounts[$serviceId]
                    : (float) ($service->service_amount ?? 0);

                $masterAmount =
                    (float) ($service->service_amount ?? 0);

                $previousOriginalAmount = isset($existingServiceDetails[$key])
                    ? (float) ($existingServiceDetails[$key]['original_amount'] ?? 0)
                    : 0.0;

             $originalAmount = array_key_exists(
            $serviceId,
            $currentServiceOriginals
        )
            ? max(
                $submittedAmount,
                (float) $currentServiceOriginals[$serviceId]
            )
            : max(
                $masterAmount,
                $previousOriginalAmount,
                $submittedAmount
            );

                $discountAmount = max(
                    0,
                    $originalAmount - $submittedAmount
                );

                $serviceDetailsArray[] = [
                    'id' => $service->id,
                    'type' => 'service',
                    'name' =>
                        $service->service
                        ?? $service->service_name
                        ?? 'Service',
                    'original_amount' => $originalAmount,
                    'discount_amount' => $discountAmount,
                ];

                $serviceAmountTotal += $originalAmount;
            }
        }

        if (!empty($currentExtraServiceIds)) {
            $extraServices = ExtraService::whereIn(
                'id',
                $currentExtraServiceIds
            )->get();

            foreach ($extraServices as $extraService) {
                $extraServiceId =
                    (string) $extraService->id;

                $key =
                    'extra_service_'
                    . $extraServiceId;

                $submittedAmount = array_key_exists(
                    $extraServiceId,
                    $currentExtraServiceAmounts
                )
                    ? (float) (
                        $currentExtraServiceAmounts[
                            $extraServiceId
                        ]
                    )
                    : (float) (
                        $extraService->extra_service_amount
                        ?? 0
                    );

                $masterAmount = (float) (
                    $extraService->extra_service_amount
                    ?? 0
                );

                $previousOriginalAmount = isset($existingServiceDetails[$key])
                    ? (float) ($existingServiceDetails[$key]['original_amount'] ?? 0)
                    : 0.0;

            $originalAmount = array_key_exists(
            $extraServiceId,
            $currentExtraServiceOriginals
            )
            ? max(
                $submittedAmount,
                (float) $currentExtraServiceOriginals[$extraServiceId]
            )
            : max(
                $masterAmount,
                $previousOriginalAmount,
                $submittedAmount
            );

                $discountAmount = max(
                    0,
                    $originalAmount - $submittedAmount
                );

                $serviceDetailsArray[] = [
                    'id' => $extraService->id,
                    'type' => 'extra_service',
                    'name' =>
                        $extraService->extra_service
                        ?? 'Extra Service',
                    'original_amount' => $originalAmount,
                    'discount_amount' => $discountAmount,
                ];

                $serviceAmountTotal += $originalAmount;
            }
        }

        $totalDiscount = array_sum(
            array_column(
                $serviceDetailsArray,
                'discount_amount'
            )
        );

        $totalAmount = max(
            0,
            $serviceAmountTotal - $totalDiscount
        );

        /*
        |--------------------------------------------------------------------------
        | 8. Decide whether to update current follow-up or create audit follow-up
        |--------------------------------------------------------------------------
        |
        | KEEP existing behavior:
        | Active/Initiated + recent + not payment locked => update.
        |
        | Otherwise create another follow-up preserving EXACT status.
        |
        */

        $shouldUpdateLatest = false;

        if ($latestFollowup) {
            $updateableStatuses = [0, 1];

            $isUpdateableStatus = in_array(
                (int) $latestFollowup->status,
                $updateableStatuses,
                true
            );

            $hasAuditLock = false;

            try {
                $hasAuditLock =
                    \App\Models\PaymentAuditTrail::where(
                        'lead_followup_id',
                        $latestFollowup->id
                    )
                        ->whereIn(
                            'payment_status',
                            [1, 2]
                        )
                        ->exists();
            } catch (\Exception $e) {
                Log::warning(
                    'Could not check audit lock status: '
                    . $e->getMessage()
                );
            }

            $isRecent =
                $latestFollowup->created_at
                    ->gt(
                        now()->subHours(48)
                    );

            // An explicit Sales pricing revision is booking-price history;
            // record the Operations correction as a new follow-up instead of
            // overwriting it in place.
            $isSalesPricingRevision =
                $latestFollowup->pricing_revision === true;

            $shouldUpdateLatest =
                $isUpdateableStatus
                && !$hasAuditLock
                && $isRecent
                && !$isSalesPricingRevision;
        }

        /*
        |--------------------------------------------------------------------------
        | 9. UPDATE existing follow-up WITHOUT touching status
        |--------------------------------------------------------------------------
        */

        if ($shouldUpdateLatest) {
            $currentNotes = trim(
                (string) $latestFollowup->followup_note
            );

            $updatedNotes = $currentNotes !== ''
                ? $currentNotes
                    . "\n\n---\n"
                    . $notesAddition
                : $notesAddition;

            $latestFollowup->update([
                'followup_note' => $updatedNotes,

                'service_ids' =>
                    !empty($currentServiceIds)
                        ? json_encode(
                            $currentServiceIds
                        )
                        : null,

                'extra_service_ids' =>
                    !empty($currentExtraServiceIds)
                        ? json_encode(
                            $currentExtraServiceIds
                        )
                        : null,

                'service_amount' =>
                    $serviceAmountTotal,

                'discount_amount' =>
                    $totalDiscount,

                'total_amount' =>
                    $totalAmount,

                'service_details' =>
                    json_encode(
                        $serviceDetailsArray
                    ),

                'updated_at' => now(),
                'pricing_revision' => true,

                // IMPORTANT:
                // DO NOT put 'status' here.
            ]);

            Log::info(
                'Voucher amounts synced to existing follow-up without changing status',
                [
                    'lead_id' => $lead->id,
                    'followup_id' => $latestFollowup->id,
                    'status' => $latestFollowup->status,
                    'service_amount' =>
                        $serviceAmountTotal,
                    'discount_amount' =>
                        $totalDiscount,
                    'total_amount' =>
                        $totalAmount,
                ]
            );

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | 10. CREATE follow-up while preserving EXACT latest status
        |--------------------------------------------------------------------------
        */

        $latestFollowupForLead =
            \App\Models\LeadFollowup::where(
                'lead_id',
                $lead->id
            )
                ->orderBy(
                    'created_at',
                    'desc'
                )
                ->first();

        /*
         * NEVER fallback from status 10/11 etc. to Active.
         *
         * Whatever the latest status is, preserve it.
         */
        $preservedStatus =
            $latestFollowupForLead
                && $latestFollowupForLead->status !== null
                    ? (int) $latestFollowupForLead->status
                    : 1;

        $followupData = [
            'id' => (string) Str::uuid(),

            'lead_id' => $lead->id,

            'followup_note' =>
                $notesAddition,

            /*
             * CRITICAL:
             * Voucher change cannot alter lead status.
             */
            'status' =>
                $preservedStatus,

            'followed_by' =>
                auth()->id(),

            'next_followup_date' =>
                $latestFollowupForLead
                    ? $latestFollowupForLead->next_followup_date
                    : null,

            'service_ids' =>
                !empty($currentServiceIds)
                    ? json_encode(
                        $currentServiceIds
                    )
                    : null,

            'extra_service_ids' =>
                !empty($currentExtraServiceIds)
                    ? json_encode(
                        $currentExtraServiceIds
                    )
                    : null,

            'service_amount' =>
                $serviceAmountTotal,

            'discount_amount' =>
                $totalDiscount,

            'total_amount' =>
                $totalAmount,

            'service_details' =>
                json_encode(
                    $serviceDetailsArray
                ),
                'pricing_revision' => true,
        ];

        $newFollowup =
            \App\Models\LeadFollowup::create(
                $followupData
            );

        Log::info(
            'Voucher amounts synced by creating follow-up while preserving status',
            [
                'lead_id' => $lead->id,
                'followup_id' =>
                    $newFollowup->id,
                'preserved_status' =>
                    $preservedStatus,
                'service_amount' =>
                    $serviceAmountTotal,
                'discount_amount' =>
                    $totalDiscount,
                'total_amount' =>
                    $totalAmount,
            ]
        );
    } catch (\Throwable $e) {
        Log::error(
            'Voucher service/follow-up synchronization failed',
            [
                'lead_id' =>
                    $lead->id ?? null,

                'message' =>
                    $e->getMessage(),

                'stack_trace' =>
                    $e->getTraceAsString(),
            ]
        );

        throw $e;
    }
}

    private function serviceExtraServicesMap($services): array
    {
        return $services->mapWithKeys(function ($service) {
            $extraServiceIds = $service->relationLoaded('extraServices')
                ? $service->extraServices->pluck('id')
                : $service->extraServices()
                    ->where('extra_services.status', 1)
                    ->pluck('extra_services.id');

            return [
                $service->id => $extraServiceIds->map(fn ($id) => (string) $id)->values()->all(),
            ];
        })->toArray();
    }

    /**
     * Get service addresses filtered by selected services
     */
    public function     getServiceAddresses(Request $request)
    {
        try {
            $serviceIds = $request->input('service_ids', []);

            if (empty($serviceIds)) {
                return response()->json([
                    'success' => true,
                    'addresses' => []
                ]);
            }

            $serviceAddresses = ServiceAddress::where('status', 1)
                ->with(['service', 'product', 'city.state', 'city.country'])
                ->whereIn('service_id', $serviceIds)
                ->get();

            return response()->json([
                'success' => true,
                'addresses' => $serviceAddresses
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching service addresses: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch service addresses'
            ], 500);
        }
    }
}
