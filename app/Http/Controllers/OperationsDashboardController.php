<?php

namespace App\Http\Controllers;

use App\Models\LeadFollowup;
use App\Models\OperationCase;
use App\Models\OperationCaseActivity;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\UserType;
use App\Services\Operations\OperationCaseService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OperationsDashboardController extends Controller
{
    public function index(Request $request)
    {
        $filters = $this->workFilters($request);
        $types = $this->visibleCaseTypes();
        if ($request->filled('download')) {
            $selection = $request->validate(['download' => 'required|in:xlsx,csv',
                'work_status' => 'nullable|in:completed,in_progress,pending,total',
                'work_type' => 'nullable|in:' . implode(',', $types)]);
            return \Maatwebsite\Excel\Facades\Excel::download(
                new \App\Exports\OperationsWorkExport($filters, $types, $selection['work_status'] ?? 'total', $selection['work_type'] ?? null),
                'operations-work-' . now()->format('Y-m-d') . '.' . $selection['download']);
        }
        $data = app(\App\Services\Operations\OperationsWorkSummaryService::class)->dashboard($filters, $types);
        $rows = app(\App\Services\Operations\OperationsWorkSummaryService::class)->details($filters, $types, 'total', null);
        return view('admin.pages.operations.dashboard', $data + [
            'rows' => $rows, 'serviceNames' => $this->workServiceNames($rows),
            'filters' => $filters,
            'operationUsers' => $this->operationUsers(),
            'caseTypes' => $types,
            'caseStatuses' => $this->caseStatuses(),
        ]);
    }

    public function workDetails(Request $request)
    {
        $selection = $request->validate([
            'work_status' => 'nullable|in:completed,in_progress,pending,total',
            'work_type' => 'nullable|in:' . implode(',', $this->visibleCaseTypes()),
            'page' => 'nullable|integer|min:1|max:1000000',
        ]);
        $filters = $this->workFilters($request);
        $status = $selection['work_status'] ?? 'total';
        $type = $selection['work_type'] ?? null;
        $rows = app(\App\Services\Operations\OperationsWorkSummaryService::class)
            ->details($filters, $this->visibleCaseTypes(), $status, $type);
        $serviceNames = $this->workServiceNames($rows);
        $title = ($type ? ucwords(str_replace('_', ' ', $type)) . ' - ' : '')
            . ($status === 'total' ? 'All cases worked' : ucwords(str_replace('_', ' ', $status)));
        return response()->json([
            'success' => true, 'title' => $title, 'total' => $rows->total(),
            'html' => view('admin.pages.operations.partials.work-details', compact('rows', 'serviceNames'))->render(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function workFilters(Request $request): array
    {
        if (!$request->has('date_filter') && !$request->filled('from_date') && !$request->filled('to_date')) {
            $request->merge(['date_filter' => 'today']);
        }
        return $this->filters($request);
    }

    private function workServiceNames($rows)
    {
        $ids = collect($rows->items())->flatMap(fn ($row) => $row->lead?->service_ids_array ?? [])->unique();
        return $ids->isEmpty() ? collect() : Service::whereIn('id', $ids)->pluck('service', 'id');
    }

   public function queue(Request $request, string $type)
{
    abort_unless(
        in_array(
            $type,
            OperationCase::validTypes(),
            true
        ),
        404
    );

    $filters =
        $this->filters(
            $request
        );

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    |
    | Keep the existing Operations relations unchanged.
    |
    | For the Review queue only, also load ReviewConversation.
    | The Review Agent already stores:
    |
    | customer_replied
    | sentiment = positive / negative / neutral / uncertain
    |
    | No additional AI call is required on dashboard load.
    |
    */

    $relations = [
        'lead.client',
        'lead.representative',
        'lead.rideSegments',
        'assignee',
    ];

    if ($type === 'review') {
        $relations[] =
            'reviewConversation';
    }

    $cases =
        OperationCase::with(
            $relations
        )
        ->where(
            'type',
            $type
        )
        ->whereNull(
            'completed_at'
        )
        ->where('status', '!=', OperationCase::STATUS_COMPLETED);

    $unfilteredCases = clone $cases;
    $this->applyCaseFilters(
        $cases,
        $filters,
        'opened_at'
    );

    if ($type === OperationCase::TYPE_REVIEW) {
        $selection = $request->validate([
            'segment' => 'nullable|in:all,waiting,negative,positive,neutral,unknown,not_sent,unassigned',
        ]);
        $filters['segment'] = $selection['segment'] ?? 'all';
        $presenter = app(\App\Services\Operations\ReviewQueueService::class);
        $summary = $presenter->summary(clone $cases);
        $summary['unassigned'] = (clone $unfilteredCases)->whereNull('assigned_to')->count();
        if ($filters['segment'] === 'unassigned') {
            $cases = clone $unfilteredCases;
        }
        $presenter->filter($cases, $filters['segment']);
        $cases->withMax('activities', 'created_at');
        $cases = $cases->with('reviewConversation.whatsappConversation')
            ->oldest('opened_at')->orderBy('id')->paginate($filters['per_page'])->withQueryString();
        $tableData = $this->leadTableData($cases);

        return view('admin.pages.operations.review-queue', array_merge($tableData, [
            'cases' => $cases, 'filters' => $filters, 'summary' => $summary,
            'operationUsers' => $this->operationUsers(), 'caseStatuses' => $this->caseStatuses(),
            'presenter' => $presenter,
        ]));
    }

    $cases =
        $cases
            ->latest(
                'opened_at'
            )
            ->paginate(
                $filters['per_page']
            )
            ->withQueryString();

    return view(
        $type === OperationCase::TYPE_CUSTOMER_CALL
            ? 'admin.pages.operations.customer-call-queue'
            : 'admin.pages.operations.queue',
        array_merge(
            [
                'cases' =>
                    $cases,

                'type' =>
                    $type,

                'filters' =>
                    $filters,

                'operationUsers' =>
                    $this->operationUsers(),

                'caseStatuses' =>
                    $this->caseStatuses(),
            ],
            $this->leadTableData(
                $cases
            )
        )
    );
}

    public function start(OperationCase $case, OperationCaseService $service)
    {
        $service->start($case, auth()->user());

        return back()->with('success', 'Operations case started.');
    }

    public function complete(
        Request $request,
        OperationCase $case,
        OperationCaseService $service
    ) {
        $data = $request->validate([
            'note' => 'nullable|string|max:5000',
        ]);

        $service->complete($case, auth()->user(), $data['note'] ?? null);

        return back()->with('success', 'Operations case completed.');
    }

    public function completeReview(
    Request $request,
    OperationCase $case,
    OperationCaseService $service
) {
    $data = $request->validate([
        'note' => 'nullable|string|max:5000',
    ]);

    $service->completeReview(
        $case,
        $request->user(),
        $data['note'] ?? null
    );

    return back()->with(
        'success',
        'Review completed. Image Collection is now pending.'
    );
}

public function completeImageCollection(
    Request $request,
    OperationCase $case,
    OperationCaseService $service
) {
    $data = $request->validate([
        'note' => 'nullable|string|max:5000',
    ]);

    $service->completeImageCollection(
        $case,
        $request->user(),
        $data['note'] ?? null
    );

    return back()->with(
        'success',
        'Image Collection completed. Review case closed.'
    );
}

    public function history(Request $request)
    {
        $filters = $this->filters($request);
        $cases = OperationCase::with(['lead.client', 'lead.representative', 'lead.rideSegments', 'assignee'])
            ->whereNotNull('completed_at');

        $this->applyCaseFilters(
            $cases,
            $filters,
            'completed_at',
            includeCancelledTravel: true
        );

        $cases = $cases
            ->latest('completed_at')
            ->paginate($filters['per_page'])
            ->withQueryString();

        return view('admin.pages.operations.history', array_merge([
            'cases' => $cases,
            'filters' => $filters,
            'operationUsers' => $this->operationUsers(),
            'caseTypes' => $this->visibleCaseTypes(),
            'caseStatuses' => $this->caseStatuses(),
        ], $this->leadTableData($cases)));
    }

    public function cancelReview(
    Request $request,
    OperationCase $case,
    OperationCaseService $service
) {
    $data = $request->validate([
        'reason' => 'required|string|max:5000',
    ]);

    $service->cancelReview(
        $case,
        $request->user(),
        $data['reason']
    );

    return back()->with(
        'success',
        'Review cancelled because the review was not received. Image Collection is now pending.'
    );
}


public function cancelImageCollection(
    Request $request,
    OperationCase $case,
    OperationCaseService $service
) {
    $data = $request->validate([
        'reason' => 'required|string|max:5000',
    ]);

    $service->cancelImageCollection(
        $case,
        $request->user(),
        $data['reason']
    );

    return back()->with(
        'success',
        'Image Collection cancelled. Review workflow closed.'
    );
}

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'date_filter' => 'nullable|in:today,yesterday,monthly,custom',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date|after_or_equal:from_date',
            'type' => 'nullable|in:' . implode(',', OperationCase::validTypes()),
            'status' => 'nullable|in:' . implode(',', $this->caseStatuses()),
            'operations_user_id' => 'nullable|uuid',
            'completed_by' => 'nullable|uuid',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|in:10,25,50,100',
            'from_service_date' => 'nullable|date',
            'to_service_date' => 'nullable|date|after_or_equal:from_service_date',
            'from_created_date' => 'nullable|date',
            'to_created_date' => 'nullable|date|after_or_equal:from_created_date',
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'representative_user_id' => 'nullable|uuid',
            'lead_status' => 'nullable|string|max:10',
            'service_ids' => 'nullable|string|max:64',
            'product_ids' => 'nullable|string|max:64',
        ]);

        [$dateFilter, $fromDate, $toDate] = $this->dateRangeFilters($data);

        return [
            'date_filter' => $dateFilter,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'type' => $data['type'] ?? null,
            'status' => $data['status'] ?? null,
            'operations_user_id' => $data['operations_user_id'] ?? null,
            'completed_by' => $data['completed_by'] ?? null,
            'search' => $data['search'] ?? null,
            'per_page' => (int) ($data['per_page'] ?? 25),
            'from_service_date' => $data['from_service_date'] ?? null,
            'to_service_date' => $data['to_service_date'] ?? null,
            'from_created_date' => $data['from_created_date'] ?? null,
            'to_created_date' => $data['to_created_date'] ?? null,
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'representative_user_id' => $data['representative_user_id'] ?? null,
            'lead_status' => $data['lead_status'] ?? null,
            'service_ids' => $data['service_ids'] ?? null,
            'product_ids' => $data['product_ids'] ?? null,
        ];
    }

    private function dateRangeFilters(array $data): array
    {
        $dateFilter = $data['date_filter'] ?? null;
        $today = Carbon::now();

        if ($dateFilter === 'today') {
            return [
                $dateFilter,
                $today->toDateString(),
                $today->toDateString(),
            ];
        }

        if ($dateFilter === 'yesterday') {
            $yesterday = $today->copy()->subDay();

            return [
                $dateFilter,
                $yesterday->toDateString(),
                $yesterday->toDateString(),
            ];
        }

        if ($dateFilter === 'monthly') {
            return [
                $dateFilter,
                $today->copy()->startOfMonth()->toDateString(),
                $today->copy()->endOfMonth()->toDateString(),
            ];
        }

        $fromDate = $data['from_date'] ?? null;
        $toDate = $data['to_date'] ?? null;

        return [
            $dateFilter ?: (($fromDate || $toDate) ? 'custom' : null),
            $fromDate,
            $toDate,
        ];
    }

    private function applyCaseFilters($query, array $filters, string $dateColumn, bool $includeCancelledTravel = false): void
    {
        if (!empty($filters['from_date'])) {
            $query->whereDate($dateColumn, '>=', $filters['from_date']);
        }

        if (!empty($filters['to_date'])) {
            $query->whereDate($dateColumn, '<=', $filters['to_date']);
        }

        if (!empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['operations_user_id'])) {
            $query->where('assigned_to', $filters['operations_user_id']);
        }

     if (!empty($filters['search'])) {

    $search = trim((string) $filters['search']);

    if ($search !== '') {

        $driver = $query->getModel()
            ->getConnection()
            ->getDriverName();

        $operator = $driver === 'pgsql'
            ? 'ILIKE'
            : 'LIKE';

        $query->where(function ($q) use ($search, $driver, $operator) {

            if ($driver === 'pgsql') {

                $q->whereRaw(
                    'CAST(lead_id AS TEXT) ILIKE ?',
                    ["%{$search}%"]
                );

            } else {

                $q->where(
                    'lead_id',
                    'like',
                    "%{$search}%"
                );
            }

            $q->orWhere(
                'note',
                $operator,
                "%{$search}%"
            );

            $q->orWhereHas(
                'lead.client',
                function ($clientQuery) use ($search, $operator) {

                    $clientQuery
                        ->where('name', $operator, "%{$search}%")
                        ->orWhere(
                            'contact_number',
                            $operator,
                            "%{$search}%"
                        )
                        ->orWhere(
                            'email',
                            $operator,
                            "%{$search}%"
                        );
                }
            );

            $q->orWhereHas(
                'lead.representative',
                function ($userQuery) use ($search, $operator) {

                    $userQuery->where(
                        'name',
                        $operator,
                        "%{$search}%"
                    );
                }
            );
        });
    }
}

        $this->applyLeadFilters($query, $filters, $includeCancelledTravel);
    }

    /**
     * Same lead filters as the Leads page, applied to the lead behind a case.
     */
    private function applyLeadFilters($query, array $filters, bool $includeCancelledTravel): void
    {
        $travel = $includeCancelledTravel ? 'lead.rideSegments' : 'lead.activeVoucherRideSegments';
        if (!empty($filters['from_service_date'])) {
            $from = Carbon::parse($filters['from_service_date'])->startOfDay();

            $query->whereHas($travel, fn ($q) => $q->where('from_date', '>=', $from));
        }

        if (!empty($filters['to_service_date'])) {
            $to = Carbon::parse($filters['to_service_date'])->endOfDay();

            $query->whereHas($travel, fn ($q) => $q->where('to_date', '<=', $to));
        }

        if (!empty($filters['from_created_date'])) {
            $from = Carbon::parse($filters['from_created_date'])->startOfDay();

            $query->whereHas('lead', fn ($q) => $q->where('created_at', '>=', $from));
        }

        if (!empty($filters['to_created_date'])) {
            $to = Carbon::parse($filters['to_created_date'])->endOfDay();

            $query->whereHas('lead', fn ($q) => $q->where('created_at', '<=', $to));
        }

        foreach (['name' => 'name', 'email' => 'email', 'phone' => 'contact_number'] as $input => $column) {
            if (!empty($filters[$input])) {
                $query->whereHas(
                    'lead.client',
                    fn ($q) => $q->where($column, 'like', '%' . $filters[$input] . '%')
                );
            }
        }

        if (!empty($filters['representative_user_id'])) {
            $query->whereHas(
                'lead',
                fn ($q) => $q->where('representative_user_id', $filters['representative_user_id'])
            );
        }

        // Lead status = status of the lead's latest follow-up ('na' = no follow-up yet).
        if (isset($filters['lead_status']) && $filters['lead_status'] !== '') {
            $status = strtolower(trim($filters['lead_status']));

            $query->whereHas('lead', function ($leadQuery) use ($status) {
                if (in_array($status, ['na', 'n/a'], true)) {
                    $leadQuery->whereNotExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('lead_followups as lf')
                            ->whereColumn('lf.lead_id', 'leads.id');
                    });

                    return;
                }

                $leadQuery->whereIn('leads.id', function ($sub) use ($status) {
                    $sub->select('lf.lead_id')
                        ->from('lead_followups as lf')
                        ->where('lf.status', $status)
                        ->whereRaw(
                            'lf.created_at = (SELECT MAX(lf2.created_at) FROM lead_followups as lf2 WHERE lf2.lead_id = lf.lead_id)'
                        );
                });
            });
        }

        foreach (['service_ids', 'product_ids'] as $column) {
            if (!empty($filters[$column])) {
                // Ids are UUIDs stored inside a JSON array, so a text match is enough.
                $query->whereHas(
                    'lead',
                    fn ($q) => $q->whereRaw(
                        'CAST(leads.' . $column . ' AS TEXT) LIKE ?',
                        ['%' . $filters[$column] . '%']
                    )
                );
            }
        }
    }

    /**
     * Data the Leads-style table and filter card need.
     */
    private function leadTableData($cases): array
    {
        $leadIds = collect($cases->items())->pluck('lead_id')->filter()->unique()->all();

        $latestFollowups = LeadFollowup::query()
            ->whereIn('lead_id', $leadIds)
            ->select('id', 'lead_id', 'status')
            ->orderByDesc('created_at')
            ->get()
            ->unique('lead_id')
            ->keyBy('lead_id');

        return [
            'latestFollowups' => $latestFollowups,
            'services' => Service::where('status', 1)->orderBy('service')->get(['id', 'service']),
            'products' => Product::where('status', 1)->orderBy('product')->get(['id', 'product']),
            'staff' => User::query()
                ->where('status', 1)
                ->whereHas('userType', fn ($q) => $q->whereIn('user_type', UserType::SALES_ROLES))
                ->orderBy('name')
                ->get(['id', 'name']),
            'leadStatusOptions' => [
                0 => 'Initiated',
                1 => 'Active',
                2 => 'Cancelled',
                3 => 'Full Payment Received',
                4 => 'Partial Payment Received',
                5 => 'Ride Completed',
                6 => 'Pending',
                7 => 'Reschedule',
                8 => 'Approved',
                9 => 'Rejected',
            ],
        ];
    }

    private function operationUsers()
    {
        return User::query()
            ->with('userType')
            ->where('status', 1)
            ->whereHas('userType', function ($query) {
                $query->whereIn(
                    'user_type',
                    UserType::OPERATIONS_ROLES
                );
            })
            ->orderBy('name')
            ->get(['id', 'name', 'user_type_id']);
    }

    private function caseStatuses(): array
    {
        return [
            OperationCase::STATUS_PENDING,
            OperationCase::STATUS_IN_PROGRESS,
            OperationCase::STATUS_COMPLETED,
        ];
    }

    private function visibleCaseTypes(): array
    {
        return array_values(array_filter(
            OperationCase::validTypes(),
            fn (string $type) => !in_array($type, [OperationCase::TYPE_CANCELLED, OperationCase::TYPE_VENDOR_FOLLOWUP], true)
        ));
    }
}
