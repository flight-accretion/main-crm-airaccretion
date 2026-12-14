<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\OperationCase;
use App\Models\User;
use App\Models\UserType;
use App\Models\Vendor;
use App\Services\Operations\VendorFollowupService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Services\Operations\VendorBillFollowupService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use function App\Helpers\getRepresentativeIds;

class OperationsVendorFollowupController extends Controller
{
    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $base = OperationCase::query()
            ->with(['lead.client', 'lead.representative', 'lead.rideSegments', 'assignee', 'creator', 'completedBy'])
            ->where('type', OperationCase::TYPE_VENDOR_FOLLOWUP);
        $base->withMax('activities', 'created_at');

        $this->applyFilters($base, $filters);

        $countsBase = clone $base;
        $openCounts = (clone $base)->whereNull('completed_at')
            ->where('status', '!=', OperationCase::STATUS_COMPLETED);
        $counts = [
            'open' => (clone $openCounts)->count(),
            'overdue' => (clone $openCounts)->whereDate('next_followup_at', '<', now()->toDateString())->count(),
            'today' => (clone $openCounts)->whereDate('next_followup_at', now()->toDateString())->count(),
            'upcoming' => (clone $openCounts)->whereDate('next_followup_at', '>', now()->toDateString())->count(),
            'closed' => (clone $countsBase)->whereNotNull('completed_at')->count(),
            'all' => (clone $countsBase)->count(),
           
            'completed' => (clone $countsBase)
                ->whereNotNull('completed_at')
                ->where(function ($q) {
                    $q->where('metadata->resolution', 'confirmed')
                    ->orWhere(
                        'metadata->resolution',
                        'bill_collected'
                    );
                })
                ->count(),
            'cancelled' => (clone $countsBase)->whereNotNull('completed_at')->where('metadata->resolution', 'cancelled')->count(),
            'completed_week' => (clone $countsBase)->where('metadata->resolution', 'confirmed')->whereBetween('completed_at', [now()->startOfWeek(), now()->endOfWeek()])->count(),
            'age_2_7' => (clone $openCounts)->where('opened_at', '>=', now()->subDays(7)->startOfDay())->where('opened_at', '<', now()->subDay()->startOfDay())->count(),
            'age_over_7' => (clone $openCounts)->where('opened_at', '<', now()->subDays(7)->startOfDay())->count(),
        ];

        $query = clone $base;
        $this->applyBucket($query, $filters['bucket']);

        $cases = $query
            ->orderByRaw('CASE WHEN completed_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('next_followup_at')
            ->orderByDesc('opened_at')
            ->orderBy('id')
            ->paginate($filters['per_page'])
            ->withQueryString();

        return view('admin.pages.operations.vendor-followups.index', [
            'cases' => $cases,
            'filters' => $filters,
            'counts' => $counts,
            'canManage' => $this->canManage($request->user()),
            'vendorsById' => Vendor::whereIn('id', $cases->getCollection()->map(fn($case) => data_get($case->metadata, 'vendor_id'))->filter()->unique())->get(['id', 'name', 'contact_number'])->keyBy('id'),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $query = OperationCase::query()
            ->with(['lead.client', 'assignee', 'creator', 'completedBy'])
            ->where('type', OperationCase::TYPE_VENDOR_FOLLOWUP);

        $this->applyFilters($query, $filters);
        $this->applyBucket($query, $filters['bucket']);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Lead ID', 'Client', 'Vendor', 'Purpose', 'Status', 'Resolution', 'Follow-up Date', 'Assigned To', 'Created By']);

            $query->orderByDesc('opened_at')->chunk(200, function ($cases) use ($out) {
                foreach ($cases as $case) {
                    fputcsv($out, [
                        $case->lead_id,
                        optional(optional($case->lead)->client)->name,
                        data_get($case->metadata, 'vendor_name_snapshot'),
                        data_get($case->metadata, 'purpose'),
                        $case->status,
                        data_get($case->metadata, 'resolution') ?: 'open',
                        optional($case->next_followup_at)->format('Y-m-d'),
                        optional($case->assignee)->name,
                        optional($case->creator)->name,
                    ]);
                }
            });

            fclose($out);
        }, 'vendor-followups.csv');
    }

    public function redirectCreate(Lead $lead)
    {
        return redirect()->route('admin.operations.vendor-followups.create', $lead);
    }

    public function create(Request $request, Lead $lead)
    {
        $this->abortUnlessCanManage($request);
        $lead->loadMissing(['client', 'rideSegments']);
        $tentativeRideAt = $this->tentativeRideAt($lead);

        return view('admin.pages.operations.vendor-followups.create', [
            'lead' => $lead,
            'vendors' => $this->vendors(),
            'operationUsers' => $this->operationUsers(),
            'tentativeRideAt' => $tentativeRideAt,
            'suggestedFollowupDate' => $this->suggestedFollowupDate($tentativeRideAt),
            'interestNames' => array_merge($lead->product_names ?: [], $lead->service_names ?: []),
        ]);
    }

    public function store(Request $request, Lead $lead, VendorFollowupService $service)
    {
        $this->abortUnlessCanManage($request);
        $data = $request->validate([
            'vendor_id' => ['required', 'uuid', 'exists:vendors,id'],
            'assigned_to' => ['nullable', 'uuid', 'exists:users,id'],
            'purpose' => ['required', \Illuminate\Validation\Rule::in(VendorFollowupService::PURPOSES)],
            'tentative_ride_at' => ['nullable', 'date'],
            'followup_date' => ['required', 'date', 'after_or_equal:today'],
            'remarks' => ['nullable', 'string', 'max:5000'],
        ]);

        $vendor = Vendor::query()->where('status', 1)->findOrFail($data['vendor_id']);
        $assignedTo = !empty($data['assigned_to'])
            ? User::query()->where('status', 1)->findOrFail($data['assigned_to'])
            : $request->user();

        $case = $service->create($lead, $vendor, $request->user(), $assignedTo, $data);

        return redirect()
            ->route('admin.operations.vendor-followups.show', $case)
            ->with('success', 'Vendor Follow-up created.');
    }

    public function show(Request $request, OperationCase $case)
    {
        $this->abortUnlessVendorFollowup($case);
        $case->loadMissing(['lead.client', 'lead.representative', 'lead.rideSegments', 'assignee', 'creator', 'completedBy', 'activities.user']);

        return view('admin.pages.operations.vendor-followups.show', [
            'case' => $case,
            'canManage' => $this->canManage($request->user()),
            'isClosed' => (bool) $case->completed_at,
        ]);
    }

    public function reschedule(Request $request, OperationCase $case, VendorFollowupService $service)
    {
        $this->abortUnlessCanManage($request);
        $this->abortUnlessVendorFollowup($case);
        
        $data = $request->validate([
            'followup_date' => ['required', 'date', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'max:5000'],
            'followup_kind' => [
                'sometimes',
                'required',
                \Illuminate\Validation\Rule::in(['timeslot', 'refund']),
            ],
        ]);

        $service->reschedule(
            $case,
            $request->user(),
            $data['followup_date'],
            $data['reason'],
            $data['followup_kind'] ?? null
        );

        return back()->with('success', 'Vendor Follow-up rescheduled.');
    }

    public function complete(Request $request, OperationCase $case, VendorFollowupService $service)
    {
        $this->abortUnlessCanManage($request);
        $this->abortUnlessVendorFollowup($case);
        abort_if(data_get($case->metadata, 'kind') === VendorBillFollowupService::KIND, 404);
        $data = $request->validate([
            'confirmed_ride_date' => ['required', 'date'],
            'confirmed_ride_time' => ['required', 'date_format:H:i'],
            'vendor_response' => ['required', 'string', 'max:5000'],
        ]);

        $service->complete($case, $request->user(), $data);

        return back()->with('success', 'Vendor Follow-up completed.');
    }

    public function completeBill(
        Request $request,
        OperationCase $case,
        VendorBillFollowupService $service
    ) {
        $this->abortUnlessCanManage($request);

        $this->abortUnlessVendorFollowup($case);

        abort_unless(
            data_get($case->metadata, 'kind')
                === VendorBillFollowupService::KIND,
            404
        );

        $request->validate([
            'reimbursment_from_customer' => [
                'nullable',
                'boolean',
            ],
        ]);

        $reimbursement = $request->boolean(
            'reimbursment_from_customer'
        );

        if ($reimbursement) {
            $service->complete(
                $case,
                $request->user(),
                [],
                true
            );

            return back()->with(
                'success',
                'Vendor bill follow-up completed.'
            );
        }

        // Preserve compatibility with existing single-file requests.
        $files = $request->file('vendor_bill');

        if ($files instanceof \Illuminate\Http\UploadedFile) {
            $request->files->set('vendor_bill', [$files]);
        }

        $request->validate([
            'vendor_bill' => [
                'required',
                'array',
                'min:1',
                'max:10',
            ],
           'vendor_bill.*' => [
            'required',
            'file',
            'mimes:pdf,jpg,jpeg,png',
            'max:10240',
           ],
        ], [
            'vendor_bill.required' =>
                'Please upload at least one vendor bill.',
            'vendor_bill.max' =>
                'You can upload a maximum of 10 vendor bills.',
            'vendor_bill.*.max' =>
                'Each vendor bill must not exceed 10 MB.',
            'vendor_bill.*.mimes' =>
                'Only PDF, JPG, JPEG and PNG files are supported.',
        ]);

        $service->complete(
            $case,
            $request->user(),
            $request->file('vendor_bill', []),
            false
        );

        return back()->with(
            'success',
            'Vendor bill follow-up completed.'
        );
    }

        public function downloadBill(
            Request $request,
            OperationCase $case
        ): BinaryFileResponse {
            $this->abortUnlessVendorFollowup($case);

            abort_unless(
                data_get($case->metadata, 'kind')
                    === VendorBillFollowupService::KIND,
                404
            );

            $user = $request->user();

            abort_unless($user, 401);

            $role = $user->userType?->user_type;

            $allowed = $role === UserType::SUPER_ADMIN
                || $role === UserType::OWNER
                || in_array($role, UserType::OPERATIONS_ROLES, true)
                || in_array($role, UserType::ACCOUNTS_ROLES, true);

            abort_unless($allowed, 403);

            $lead = $case->lead;

            abort_unless($lead, 404);

            if (in_array($role, UserType::ACCOUNTS_ROLES, true)) {
                abort_unless(
                    \App\Support\LeadDetailAccess::canViewRideBooking(
                        $user,
                        $lead
                    ),
                    403
                );
            } else {
                // Match the lead-scope check used by ClientController.
                $representatives = getRepresentativeIds($user);

                if ($representatives !== null) {
                    if ($representatives instanceof
                        \Illuminate\Support\Collection) {
                        $representatives = $representatives->all();
                    }

                    $representatives = array_map(
                        'strval',
                        (array) $representatives
                    );

                    abort_unless(
                        in_array(
                            (string) $lead->representative_user_id,
                            $representatives,
                            true
                        ),
                        403
                    );
                }
            }

            $path = data_get($case->metadata, 'bill_path');

            abort_unless(
                is_string($path)
                && str_starts_with($path, 'vendor-bills/')
                && !str_contains($path, '..'),
                404
            );

            $disk = Storage::disk('local');

            abort_unless($disk->exists($path), 404);

            $originalName = basename(
                (string) (
                    data_get($case->metadata, 'bill_original_name')
                    ?: 'vendor-bill'
                )
            );

         
            $filePath = $disk->path($path);

            if ($request->boolean('preview')) {
                $mime = $disk->mimeType($path);

                abort_unless(
                    in_array(
                        $mime,
                        ['application/pdf', 'image/jpeg', 'image/png'],
                        true
                    ),
                    415,
                    'Bill preview is not supported for this file.'
                );

                $response = response()->file($filePath, [
                    'Content-Type' => $mime,
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'private, no-store',
                ]);

                $response->setContentDisposition(
                    'inline',
                    $originalName
                );

                return $response;
            }

            $response = response()->download(
                $filePath,
                $originalName
            );

            $response->headers->set(
                'Cache-Control',
                'private, no-store'
            );

            return $response;

        }

    public function cancel(Request $request, OperationCase $case, VendorFollowupService $service)
    {
        $this->abortUnlessCanManage($request);
        $this->abortUnlessVendorFollowup($case);
        abort_if(
            data_get($case->metadata, 'kind') === VendorBillFollowupService::KIND,
            403,
            'Vendor Bill Collection tasks cannot be cancelled through the vendor confirmation workflow.'
        );
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);

        $service->cancel($case, $request->user(), $data['reason']);

        return redirect()
            ->route('admin.operations.vendor-followups.index')
            ->with('success', 'Vendor Follow-up cancelled.');
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'bucket' => ['nullable', 'in:open,overdue,today,upcoming,completed,cancelled,all,age_2_7,age_over_7'],
            'search' => ['nullable', 'string', 'max:255'],
            'vendor_id' => ['nullable', 'uuid'],
            'assigned_to' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'in:10,25,50,100'],
            'kind' => ['nullable', 'in:vendor_bill,standard'],
        ]);

        return [
            'bucket' => $data['bucket'] ?? 'open',
            'search' => trim((string) ($data['search'] ?? '')),
            'vendor_id' => $data['vendor_id'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? null,
            'per_page' => (int) ($data['per_page'] ?? 25),
            'kind' => $data['kind'] ?? null,
        ];
    }

    private function applyFilters($query, array $filters): void
    {

        if (($filters['kind'] ?? null) === 'vendor_bill') {
            $query->where(
                'metadata->kind',
                VendorBillFollowupService::KIND
            );
        } elseif (($filters['kind'] ?? null) === 'standard') {
            $query->where(function ($q) {
                $q->whereNull('metadata->kind')
                ->orWhere(
                    'metadata->kind',
                    '!=',
                    VendorBillFollowupService::KIND
                );
            });
        }

        if ($filters['vendor_id']) {
            $query->where('metadata->vendor_id', $filters['vendor_id']);
        }

        if ($filters['assigned_to']) {
            $query->where('assigned_to', $filters['assigned_to']);
        }

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $operator = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($q) use ($search, $operator) {
                $q->whereRaw('CAST(lead_id AS TEXT) '.$operator.' ?', ["%{$search}%"])
                    ->orWhere('metadata->vendor_name_snapshot', $operator, "%{$search}%")
                    ->orWhereHas('lead.client', function ($clientQuery) use ($search, $operator) {
                        $clientQuery->where('name', $operator, "%{$search}%")
                            ->orWhere('contact_number', $operator, "%{$search}%");
                    });
            });
        }
    }

    private function applyBucket($query, string $bucket): void
    {   
        if ($bucket === 'all') {
            return;
        }

        if ($bucket === 'completed') {
            $query->whereNotNull('completed_at');

            $query->where(function ($q) {
                $q->where('metadata->resolution', 'confirmed')
                ->orWhere(
                    'metadata->resolution',
                    'bill_collected'
                );
            });

            return;
        }

        if ($bucket === 'cancelled') {
            $query->whereNotNull('completed_at')
                ->where('metadata->resolution', 'cancelled');
            return;
        }

        $query->whereNull('completed_at')->where('status', '!=', OperationCase::STATUS_COMPLETED);

        if ($bucket === 'overdue') {
            $query->whereDate('next_followup_at', '<', now()->toDateString());
        } elseif ($bucket === 'today') {
            $query->whereDate('next_followup_at', now()->toDateString());
        } elseif ($bucket === 'upcoming') {
            $query->whereDate('next_followup_at', '>', now()->toDateString());
        } elseif ($bucket === 'age_2_7') {
            $query->where('opened_at', '>=', now()->subDays(7)->startOfDay())->where('opened_at', '<', now()->subDay()->startOfDay());
        } elseif ($bucket === 'age_over_7') {
            $query->where('opened_at', '<', now()->subDays(7)->startOfDay());
        }
    }

    private function vendors()
    {
        return Vendor::query()
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name', 'contact_number']);
    }

    private function operationUsers()
    {
        return User::query()
            ->with('userType')
            ->where('status', 1)
            ->whereHas('userType', function ($query) {
                $query->whereIn('user_type', UserType::OPERATIONS_ROLES);
            })
            ->orderBy('name')
            ->get(['id', 'name', 'user_type_id']);
    }

    private function tentativeRideAt(Lead $lead): ?Carbon
    {
        $ride = $lead->rideSegments
            ->filter(fn ($segment) => !empty($segment->from_date))
            ->sortBy('from_date')
            ->first();

        return $ride && $ride->from_date ? Carbon::parse($ride->from_date) : null;
    }

    private function suggestedFollowupDate(?Carbon $tentativeRideAt): Carbon
    {
        $today = now()->startOfDay();

        if (!$tentativeRideAt) {
            return $today;
        }

        $rideDate = $tentativeRideAt->copy()->startOfDay();

        return $today->diffInDays($rideDate, false) > 10
            ? $rideDate->subDays(7)
            : $today;
    }

    private function canManage(?User $user): bool
    {
        $role = $user?->authorizationRole();

        return $role === UserType::SUPER_ADMIN
            || in_array($role, UserType::OPERATIONS_ROLES, true);
    }

    private function abortUnlessCanManage(Request $request): void
    {
        abort_unless($this->canManage($request->user()), 403);
    }

    private function abortUnlessVendorFollowup(OperationCase $case): void
    {
        abort_unless($case->type === OperationCase::TYPE_VENDOR_FOLLOWUP, 404);
    }
}
