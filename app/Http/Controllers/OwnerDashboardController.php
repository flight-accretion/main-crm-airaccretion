<?php

namespace App\Http\Controllers;

use App\Services\Owner\OwnerAttendanceService;
use App\Services\Owner\OwnerDashboardService;
use App\Services\Owner\OwnerReportingPeriod;
use App\Services\SidebarPendingCounts;
use Carbon\Carbon;
use Illuminate\Http\Request;

class OwnerDashboardController extends Controller
{
    private OwnerDashboardService $dashboard;
    private SidebarPendingCounts $pendingCounts;

    public function __construct(OwnerDashboardService $dashboard, SidebarPendingCounts $pendingCounts)
    {
        $this->dashboard = $dashboard;
        $this->pendingCounts = $pendingCounts;
    }

    public function index(Request $request)
    {
        $period = OwnerReportingPeriod::resolve($request);

        $data = $this->dashboard->overviewForPeriod($period);

        // Reuse the period's Owner booking dataset already built for the
        // headline cards (same period, same rules) instead of recalculating.
        $data['productReport'] = $this->dashboard->filteredProductSales(
            $period['start'],
            $this->productFilters($request),
            $data['productSales'] ?? null,
            $period['last_day']
        );
        unset($data['productSales']);

        $data['quickLinks'] = [
            'payment_review' => $this->pendingCounts->countFor($request->user(), 'payment_approval'),
            'customer_refunds' => $this->pendingCounts->countFor($request->user(), 'customer_refund'),
            'vendor_refunds' => $this->pendingCounts->countFor($request->user(), 'account_vendor_refund'),
        ];

        return response()
            ->view('admin.pages.dashboards.owner-dashboard', $data)
            ->header('Cache-Control', 'private, no-store');
    }


private function productFilters(Request $request): array
{
    $filters = $request->validate([
        'scope' => 'nullable|in:company,managers,people',
        'manager_id' => 'nullable|uuid',
        'person_id' => 'nullable|string|max:50',
        'product' => 'nullable|string|max:100',
    ]);

    $scope = $filters['scope'] ?? 'company';
    $personId = $filters['person_id'] ?? '';

    if (
        $personId !== ''
        && $personId !== 'unassigned'
        && !\Illuminate\Support\Str::isUuid($personId)
    ) {
        abort(422, 'Invalid salesperson.');
    }

    return [
        'scope' => $scope,

        'manager_id' => $scope === 'managers'
            ? ($filters['manager_id'] ?? '')
            : '',

        'person_id' => $scope !== 'company'
            ? $personId
            : '',

        'product' => $filters['product'] ?? '',
    ];
}


public function productDetails(Request $request)
{
    $period = OwnerReportingPeriod::resolve($request);

    $month = $period['start']->copy();

    $report = $this->dashboard
        ->filteredProductSales(
            $period['start'],
            $this->productFilters($request),
            null,
            $period['last_day']
        );

    return response()
        ->view(
            'admin.pages.dashboards.owner-product-sales',
            compact('month', 'report', 'period')
        )
        ->header('Cache-Control', 'private, no-store');
}

public function productData(Request $request)
{
    $period = OwnerReportingPeriod::resolve($request);

    $report = $this->dashboard
        ->filteredProductSales(
            $period['start'],
            $this->productFilters($request),
            null,
            $period['last_day']
        );

    return response()
        ->json([
            'report' => $report,
            'period_label' => $period['label'],
            'details_url' => route(
                'admin.owner.sales-by-product',
                array_filter(array_merge($period['query'], $report['filters']))
            ),
        ])
        ->header('Cache-Control', 'private, no-store');
}

    /**
     * T-057 attendance popup data (JSON). Owner-only by route middleware;
     * read-only; periods are resolved and validated server-side in IST.
     */
    public function attendanceData(Request $request, OwnerAttendanceService $attendance)
    {
        $validated = $request->validate([
            'period' => ['nullable', 'string', 'in:' . implode(',', OwnerAttendanceService::PERIODS)],
            'week' => ['nullable', 'string', 'max:10'],
            'month' => ['nullable', 'string', 'max:7'],
            'year' => ['nullable', 'string', 'max:4'],
            'from' => ['nullable', 'string', 'max:10'],
            'to' => ['nullable', 'string', 'max:10'],
            'employee' => ['nullable', 'string', 'max:64'],
            'department' => ['nullable', 'string', 'in:' . implode(',', array_keys(OwnerAttendanceService::DEPARTMENTS))],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        $period = $attendance->resolvePeriod($validated);
        $report = $attendance->report(
            $period,
            array_intersect_key($validated, array_flip(['employee', 'department'])),
            true,
            (int) ($validated['page'] ?? 1)
        );

        return response()
            ->json($report, $report['state'] === 'error' ? 503 : 200)
            ->header('Cache-Control', 'private, no-store');
    }

}
