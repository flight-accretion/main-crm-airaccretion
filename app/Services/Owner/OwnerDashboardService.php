<?php

namespace App\Services\Owner;

use App\Http\Controllers\DashboardController;
use App\Models\CallSummaryIntegration;
use App\Models\EmailLeadLog;
use App\Models\KpiMetricSnapshot;
use App\Models\LeadAiScore;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\LeadRide;
use App\Models\OperationCase;
use App\Models\PaymentAuditTrail;
use App\Models\SalesDailyUpdate;
use App\Models\SalesExecutiveAssignment;
use App\Models\User;
use App\Models\UserType;
use App\Models\WhatsAppAiReplyBatch;
use App\Services\Accounts\AccountsHomeService;
use App\Services\TargetResolverService;
use App\Services\Reports\ProfitLossSummaryService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use App\Services\Sales\SalesBookingCohortService;
use App\Models\Product;
use App\Services\Kpi\KpiDashboardService;

/**
 * Aggregates the Owner dashboard. Every section delegates to the existing
 * module services/queries — this class adds no new business rules.
 * Fragile probes (automation, source buckets) degrade to null, never to a 500.
 */
class OwnerDashboardService
{
    private AccountsHomeService $accounts;
    private TargetResolverService $targets;
    private ProfitLossSummaryService $profitLoss;

    public function __construct(AccountsHomeService $accounts, TargetResolverService $targets, ProfitLossSummaryService $profitLoss)
    {
        $this->accounts = $accounts;
        $this->targets = $targets;
        $this->profitLoss = $profitLoss;
    }

    public function overview(Carbon $month): array
    {
        return $this->overviewForPeriod(OwnerReportingPeriod::forMonth($month));
    }

    /**
     * Owner overview for a resolved OwnerReportingPeriod (Monthly or Custom).
     * Period-bound sections use the half-open range [start, end); pending,
     * operations and automation are point-in-time and ignore the period.
     */
    public function overviewForPeriod(array $period): array
    {
        $month = $period['start']->copy();
        $previousPeriod = OwnerReportingPeriod::previous($period);

        // Pending queues and the single-month cash figures come from Accounts.
        $accounts = $this->accounts->forMonth($month);
        if ($period['months'] > 1) {
            $accounts['money'] = array_merge(
                $accounts['money'],
                $this->accounts->cashForPeriod($period['start'], $period['end'])
            );
            $accounts['previous'] = $this->accounts->cashForPeriod($previousPeriod['start'], $previousPeriod['end']);
        }

        $profitLoss = $this->profitLoss->forPeriod($period['start'], $period['last_day']);
        $previousProfitLoss = $this->profitLoss->forPeriod($previousPeriod['start'], $previousPeriod['last_day']);

        return [
            'month' => $month,
            'period' => $period,
            'health' => $this->health($accounts['money'], $accounts['previous'], $period, $profitLoss, $previousProfitLoss),
            'attention' => $this->attention($accounts['pending']),
            'salesChart' => $this->salesChart($period),
            'sources' => $this->leadSources($period),
            'funnel' => $this->funnel($period),
            'attainment' => $this->managerAttainment($period),
            'operations' => $this->operations(),
            'automation' => $this->automation(),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* KPI row                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * @param array|Carbon $period A resolved OwnerReportingPeriod, or a month (single-month period).
     */
    private function health(array $money, array $previous, $period, array $profitLoss, array $previousProfitLoss): array
    {
        if ($period instanceof Carbon) {
            $period = OwnerReportingPeriod::forMonth($period);
        }

        $paidOut = $money['vendor_paid'] + $money['customer_refunded'];
        $paidOutPrev = $previous['vendor_paid'] + $previous['customer_refunded'];
        $activeBookings = app(SalesBookingCohortService::class)
            ->effectiveLeadIdsForPeriod(
                $period['start']->copy(),
                $period['last_day']->copy()
            )
            ->unique()
            ->count();

        return [
            // Keep the legacy keys as realized cash profit for other consumers.
            'profit_loss' => $profitLoss['commission'],
            'profit_loss_delta' => $this->delta($profitLoss['commission'], $previousProfitLoss['commission']),
            'booking_profit' => $profitLoss['booking_profit'],
            'booking_profit_delta' => $this->delta($profitLoss['booking_profit'], $previousProfitLoss['booking_profit']),
            'booking_profit_review_pending' => (int) ($profitLoss['cancellation_review_pending'] ?? 0),
            'realized_profit' => $profitLoss['commission'],
            'net' => $money['net'],
            'net_delta' => $this->delta($money['net'], $previous['net']),
            'collected' => $money['collected'],
            'collected_delta' => $this->delta($money['collected'], $previous['collected']),
            'paid_out' => $paidOut,
            'paid_out_delta' => $this->delta($paidOut, $paidOutPrev),
            'active_bookings' => $activeBookings,
        ];
    }

    private function delta(?float $current, ?float $previous): ?float
    {
        if (!$previous || $previous <= 0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    /* ------------------------------------------------------------------ */
    /* Needs attention                                                     */
    /* ------------------------------------------------------------------ */

    private function attention(array $pending): array
    {
        $age = function ($value) {
            return $value ? max(0, (int) Carbon::parse($value)->startOfDay()->diffInDays(today())) : null;
        };

        return [
            'payments' => [
                'count' => $pending['payments'],
                'amount' => $pending['payment_amount'],
                'oldest_days' => $age($pending['payment_oldest'] ?? null),
            ],
            'vendor_overdue' => [
                'count' => $pending['vendor_overdue'],
                'amount' => $pending['vendor_overdue_amount'],
            ],
            'customer_refunds' => [
                'count' => $pending['customer_refunds'],
                'amount' => $pending['customer_amount'],
                'oldest_days' => $age($pending['customer_oldest'] ?? null),
            ],
            'vendor_refunds' => [
                'count' => $pending['vendor_refunds'],
                'amount' => $pending['vendor_refund_amount'],
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Sales chart (company / managers / people)                           */
    /* ------------------------------------------------------------------ */

   
        private function salesChart(array $period): array
        {
            $start = $period['start']->copy();
            $end = $period['last_day']->copy();

            // Do not include dates beyond today.
            if ($end->gt(today())) {
                $end = today();
            }

            // A Custom range of several months is charted per month so the
            // query count stays proportional to the months, not the days.
            if ($period['months'] > 1) {
                return $this->monthlySalesChart($start, $end);
            }

            $managers = $this->salesManagers();

            // Sales managers can own leads as well as manage teams.
            // Preserve existing manager/individual ownership scopes.
            $people = $this->salesPeople();

            $managerSeries = [];

            foreach ($managers as $manager) {
                $managerSeries[] = [
                    'name' => $manager->name,
                    'data' => $this->dailySales(
                        $start,
                        $end,
                        $this->teamRepIds($manager)
                    ),
                ];
            }

            $personSeries = [];

            foreach ($people as $person) {
                $personSeries[$person['id']] = [
                    'name' => $person['name'],
                    'data' => $this->dailySales(
                        $start,
                        $end,
                        [$person['id']]
                    ),
                ];
            }

            return [
                'days' => $this->dayRange($start, $end),
                'company' => $this->dailySales($start, $end, null),
                'managers' => $managerSeries,
                'people' => $personSeries,
                'people_options' => $people,
            ];
        }


public function productSales(
    Carbon $month,
    ?Carbon $to = null,
    bool $analytics = false
): array {
    $from = $to !== null
        ? $month->copy()->startOfDay()
        : $month->copy()->startOfMonth();

    $to = $to !== null
        ? $to->copy()->endOfDay()
        : $month->copy()->endOfMonth();

    $leadIds = app(SalesBookingCohortService::class)
        ->leadIdsForPeriod($from, $to);

    $empty = [
        'total' => 0.0,
        'bookings' => 0,
        'received' => 0.0,
        'vendor_cost' => 0.0,
        'rows' => [],
    ];

    if ($leadIds->isEmpty()) {
        return [
            'company' => $empty,
            'people' => [],
        ];
    }

    // Match the latest eligible financial follow-up
    // selection already used by ProfitLossSummaryService.
    $latest = LeadFollowup::query()
        ->when(!$analytics, fn ($query) => $query->with('enquiry.leadVendorPayments.vendor'))
        ->whereIn('lead_id', $leadIds->all())
        ->whereIn(
            'status',
            LeadFollowup::FINANCIAL_REPORT_STATUSES
        )
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->get()
        ->groupBy('lead_id')
        ->map(fn ($rows) => $rows->first());

    $achievements = app(\App\Services\Sales\SalesAchievementService::class)
        ->breakdownForFollowups(LeadFollowup::whereIn('lead_id', $leadIds->all())->get())
        ->keyBy('lead_id');

    if (!$analytics) {
        $pricingSnapshots = LeadFollowup::latestPricingSnapshotsForLeads($leadIds->all());
        if ($pricingSnapshots instanceof \Illuminate\Database\Eloquent\Collection) {
            $pricingSnapshots->load('enquiry.leadVendorPayments.vendor');
        }
    }

    $leads = Lead::query()
        ->when($analytics, fn ($query) => $query->with('leadVendorPayments.vendor'))
        ->whereIn('id', $leadIds->all())
        ->get(['id', 'product_ids', 'representative_user_id']);

    $allProductIds = [];

    foreach ($leads as $lead) {
        foreach ($lead->product_ids_array as $id) {
            $allProductIds[] = (string) $id;
        }
    }

    $products = Product::query()
        ->whereIn('id', array_values(array_unique($allProductIds)))
        ->pluck('product', 'id');

    $company = $empty;
    $people = [];

    $receivedByLead = app(
    \App\Services\EffectiveCustomerPayments::class
)->approvedTotalsByLead($leadIds);

$businessStatuses = LeadFollowup::query()
    ->whereIn('lead_id', $leadIds->all())
    ->whereNotIn(
        'status',
        LeadFollowup::FOLLOWUP_ONLY_STATUSES
    )
    ->orderByDesc('created_at')
    ->orderByDesc('id')
    ->get(['lead_id', 'status'])
    ->groupBy('lead_id')
    ->map(fn ($items) => (int) $items->first()->status);

    // Accumulate exactly one revenue amount per booking.
   
$addBooking = function (
    array &$summary,
    string $key,
    string $label,
    float $amount,
    float $received,
    float $vendorCost
): void {
    $summary['total'] += $amount;
    $summary['bookings']++;
    $summary['received'] += $received;
    $summary['vendor_cost'] += $vendorCost;

    if (!isset($summary['rows'][$key])) {
        $summary['rows'][$key] = [
            'key' => $key,
            'product' => $label,
            'count' => 0,
            'amount' => 0.0,
            'received' => 0.0,
            'vendor_cost' => 0.0,
        ];
    }

    $summary['rows'][$key]['count']++;
    $summary['rows'][$key]['amount'] += $amount;
    $summary['rows'][$key]['received'] += $received;
    $summary['rows'][$key]['vendor_cost'] += $vendorCost;
};

   foreach ($leads as $lead) {
    $businessStatus = $businessStatuses->get($lead->id);

    if (
        $analytics
        && $businessStatus === LeadFollowup::STATUS_CANCELLED
    ) {
        continue;
    }

    $received = (float) $receivedByLead->get(
        $lead->id,
        0
    );

    if ($analytics && $received <= 0) {
        continue;
    }

    $followup = $latest->get($lead->id);

        if (!$followup) {
            continue;
        }

        if ($analytics) {
            // Effective cash is already loaded for the cohort. Only vendor cost
            // is needed here from the booking P&L calculation.
            [$vendorCost] = $this->profitLoss->vendorFinancials($lead->leadVendorPayments);
            $vendorCost = round($vendorCost, 2);
        } else {
            $pricing = $pricingSnapshots->get($lead->id);
            $financial = $this->profitLoss->forFollowup($pricing ?? $followup);
            if (empty($financial['has_approved_payment'])) {
                continue;
            }
            $vendorCost = (float) $financial['vendor_cost'];
        }

        // Achieved sales: the same fee-adjusted, count-once amount used by
        // Targets, Sales dashboards and notifications (SalesAchievementService).
        $amount = (float) ($achievements->get((string) $lead->id)['amount'] ?? 0);

        $ids = array_values(array_unique(array_map(
            'strval',
            $lead->product_ids_array
        )));

        if (count($ids) === 1) {
            $id = $ids[0];
            $key = 'product:' . $id;
            $label = $products->get($id, 'Unknown product');
        } elseif (count($ids) > 1) {
            $key = 'multiple';
            $label = 'Multiple products - unallocated';
        } else {
            $key = 'unknown';
            $label = 'Product not assigned';
        }

        $addBooking(
            $company,
            $key,
            $label,
            $amount,
            $received,
            $vendorCost
        );

        $repId = (string) ($lead->representative_user_id ?? '');

        $personKey = $repId !== '' ? $repId : 'unassigned';

        if (!isset($people[$personKey])) {
            $people[$personKey] = $empty;
        }

        $addBooking(
        $people[$personKey],
        $key,
        $label,
        $amount,
        $received,
        $vendorCost
      );
    }

    $repIds = array_values(array_filter(
        array_keys($people),
        fn ($id) => $id !== 'unassigned'
    ));

    $names = User::query()
        ->whereIn('id', $repIds)
        ->pluck('name', 'id');

    $finish = function (array $summary): array {
        $summary['total'] = round($summary['total'], 2);

        $rows = array_values($summary['rows']);

        foreach ($rows as &$row) {
            $row['amount'] = round($row['amount'], 2);
            $row['share'] = $summary['total'] > 0
                ? round($row['amount'] / $summary['total'] * 100, 1)
                : 0;
        }

        unset($row);

        usort($rows, fn ($a, $b) =>
            $b['amount'] <=> $a['amount']
        );

        $summary['rows'] = $rows;

        return $summary;
    };

    $resultPeople = [];

    foreach ($people as $id => $summary) {
        $resultPeople[] = [
            'id' => $id,
            'name' => $id === 'unassigned'
                ? 'Unassigned'
                : $names->get($id, 'Unknown salesperson'),
            'summary' => $finish($summary),
        ];
    }

    usort($resultPeople, fn ($a, $b) =>
        $b['summary']['total'] <=> $a['summary']['total']
    );

    return [
        'company' => $finish($company),
        'people' => $resultPeople,
    ];
}


public function filteredProductSales(
    Carbon $month,
    array $filters = [],
    ?array $source = null,
    ?Carbon $to = null
): array {
    $from = $to !== null
        ? $month->copy()->startOfDay()
        : $month->copy()->startOfMonth();

    $end = $to !== null
        ? $to->copy()->endOfDay()
        : $month->copy()->endOfMonth();

    $source = $source ?? $this->productSales(
        $from,
        $end,
        true
    );

    $scope = $filters['scope'] ?? 'company';
    $managerId = $filters['manager_id'] ?? '';
    $personId = $filters['person_id'] ?? '';
    $productKey = $filters['product'] ?? '';

    $people = collect($source['people'] ?? []);
    $salesManagers = collect($this->salesManagers());
    $assignments = $salesManagers->isEmpty()
        ? collect()
        : SalesExecutiveAssignment::active()
            ->whereIn('manager_id', $salesManagers->pluck('id'))
            ->whereHas('salesExecutive', fn ($query) => $query->where('status', 1))
            ->get(['manager_id', 'sales_executive_id'])
            ->groupBy('manager_id');

    $managers = $salesManagers->map(fn ($manager) => [
        'id' => (string) $manager->id,
        'name' => $manager->name,
        'members' => $assignments->get($manager->id, collect())
            ->pluck('sales_executive_id')
            ->push($manager->id)
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all(),
    ]);

    $personOptions = $this->activeSalesPeopleQuery()->get(['id', 'name'])
        ->map(fn ($person) => [
            'id' => (string) $person['id'],
            'name' => $person['name'],
        ])
        ->concat(
            $people->map(fn ($person) => [
                'id' => (string) $person['id'],
                'name' => $person['name'],
            ])
        )
        ->unique('id')
        ->sortBy('name')
        ->values();

   $productOptions = Product::query()
    ->orderBy('product')
    ->get(['id', 'product'])
    ->map(fn ($product) => [
        'key' => 'product:' . $product->id,
        'product' => $product->product,
        'count' => 0,
        'amount' => 0.0,
    ])
    ->concat(collect([
        [
            'key' => 'multiple',
            'product' => 'Multiple products - unallocated',
            'count' => 0,
            'amount' => 0.0,
        ],
        [
            'key' => 'unknown',
            'product' => 'Product not assigned',
            'count' => 0,
            'amount' => 0.0,
        ],
    ]))
    ->values();

    if (
    $productKey !== '' &&
    !$productOptions->contains('key', $productKey)
) {
    abort(422, 'Invalid product.');
}

    if ($managerId &&
        !$managers->contains('id', $managerId)) {
        abort(422, 'Invalid manager.');
    }

    if ($personId &&
        !$personOptions->contains('id', $personId)) {
        abort(422, 'Invalid salesperson.');
    }

    $selectedPeople = $people;

    if ($scope === 'managers') {
        $selectedManagers = $managerId
            ? $managers->where('id', $managerId)
            : $managers;

        $memberIds = $selectedManagers
            ->pluck('members')
            ->flatten()
            ->unique()
            ->values()
            ->all();

        $selectedPeople = $people->filter(
            fn ($person) => in_array(
                (string) $person['id'],
                $memberIds,
                true
            )
        );
    }

    if ($personId && $scope !== 'company') {
        $selectedPeople = $selectedPeople->filter(
            fn ($person) =>
                (string) $person['id'] === $personId
        );
    }

    $details = [];
    $rows = [];

    foreach ($selectedPeople as $person) {
        foreach ($person['summary']['rows'] as $row) {

            $key = $row['key'];

            if ($productKey && $productKey !== $key) {
                continue;
            }

            if (!isset($rows[$key])) {
                $rows[$key] = [
                'key' => $key,
                'product' => $row['product'],
                'count' => 0,
                'amount' => 0.0,
                'received' => 0.0,
                'vendor_cost' => 0.0,
            ];
            }

            $rows[$key]['count'] += $row['count'];
            $rows[$key]['amount'] += $row['amount'];

            $rows[$key]['received'] +=
    (float) ($row['received'] ?? 0);

$rows[$key]['vendor_cost'] +=
    (float) ($row['vendor_cost'] ?? 0);

            $teams = $managers->filter(
                fn ($manager) => in_array(
                    (string) $person['id'],
                    $manager['members'],
                    true
                )
            )->pluck('name')->implode(', ');

            $details[] = [
                'person' => $person['name'],
                'team' => $teams ?: 'Unassigned team',
                'product' => $row['product'],
                'key' => $key,
                'count' => $row['count'],
                'amount' => $row['amount'],
            ];
        }
    }

    $rows = array_values($rows);

    $total = round(array_sum(
        array_column($rows, 'amount')
    ), 2);

    $bookings = array_sum(
        array_column($rows, 'count')
    );

    // Preserve existing company-level calculations.
    if ($scope === 'company' && !$productKey) {
        $rows = $source['company']['rows'];
        $total = $source['company']['total'];
        $bookings = $source['company']['bookings'];
    }

    foreach ($rows as &$row) {
        $row['amount'] = round($row['amount'], 2);
        $row['share'] = $total > 0
            ? round($row['amount'] / $total * 100, 1)
            : 0;
    }
    unset($row);

    usort($rows, fn ($a, $b) =>
        $b['amount'] <=> $a['amount']
    );

    usort($details, fn ($a, $b) =>
        $b['amount'] <=> $a['amount']
    );


$receivedTotal = round(
    array_sum(array_column($rows, 'received')),
    2
);

$vendorCostTotal = round(
    array_sum(array_column($rows, 'vendor_cost')),
    2
);

$profitAmount = round(
    $receivedTotal - $vendorCostTotal,
    2
);

$profitPercentage = $receivedTotal > 0
    ? round(
        ($profitAmount / $receivedTotal) * 100,
        2
    )
    : null;

$totalLeads = $this->productAnalyticsLeadCount(
    $from,
    $end,
    $scope,
    $managerId,
    $personId,
    $productKey,
    $managers->values()->all()
);

$bookingPercentage = $totalLeads > 0
    ? round(
        ($bookings / $totalLeads) * 100,
        2
    )
    : null;


   
return [
    'total' => $total,
    'bookings' => $bookings,

    'received' => $receivedTotal,
    'vendor_cost' => $vendorCostTotal,
    'profit_amount' => $profitAmount,
    'profit_percentage' => $profitPercentage,

    'total_leads' => $totalLeads,
    'booking_percentage' => $bookingPercentage,

    'rows' => $rows,
    'details' => $details,
    'managers' => $managers->values()->all(),
    'people' => $personOptions->all(),
    'products' => $productOptions->all(),

    'filters' => [
        'scope' => $scope,
        'manager_id' => $managerId,
        'person_id' => $personId,
        'product' => $productKey,
    ],
];
}


private function productAnalyticsLeadCount(
    Carbon $from,
    Carbon $to,
    string $scope,
    ?string $managerId,
    ?string $personId,
    ?string $productKey,
    array $managers
): int {
    $query = Lead::query()
        ->where(
            'created_at',
            '>=',
            $from->copy()->startOfDay()
        )
        ->where(
            'created_at',
            '<',
            $to->copy()->startOfDay()->addDay()
        );

    if ($scope === 'managers') {
        $teams = collect($managers);

        if ($managerId) {
            $teams = $teams->where('id', $managerId);
        }

        $memberIds = $teams
            ->pluck('members')
            ->flatten()
            ->unique()
            ->values()
            ->all();

        $query->whereIn(
            'representative_user_id',
            $memberIds
        );
    }

    if ($scope !== 'company' && $personId) {
        if ($personId === 'unassigned') {
            $query->whereNull(
                'representative_user_id'
            );
        } else {
            $query->where(
                'representative_user_id',
                $personId
            );
        }
    }

    if (!$productKey) {
        return (int) $query->count();
    }

    $count = 0;

    foreach (
        $query->select(['id', 'product_ids'])->cursor()
        as $lead
    ) {
        $ids = array_values(array_unique(
            array_map(
                'strval',
                $lead->product_ids_array
            )
        ));

        if (count($ids) === 1) {
            $key = 'product:' . $ids[0];
        } elseif (count($ids) > 1) {
            $key = 'multiple';
        } else {
            $key = 'unknown';
        }

        if ($key === $productKey) {
            $count++;
        }
    }

    return $count;
}

    /**
     * Same series as salesChart, bucketed per calendar month over [start, end].
     */
    private function monthlySalesChart(Carbon $start, Carbon $end): array
    {
        $buckets = [];
        for ($month = $start->copy()->startOfMonth(); $month->lte($end); $month->addMonthNoOverflow()) {
            $next = $month->copy()->addMonthNoOverflow();
            $buckets[] = [$month->copy(), $next->gt($end) ? $end->copy()->addDay() : $next];
        }

        $series = function (?array $repIds) use ($buckets): array {
            return array_map(
                fn ($bucket) => app(\App\Services\EffectiveCustomerPayments::class)->cashForPeriod($bucket[0], $bucket[1], $repIds),
                $buckets
            );
        };

        $people = $this->salesPeople();

        return [
            'days' => array_map(fn ($bucket) => $bucket[0]->format('M Y'), $buckets),
            'company' => $series(null),
            'managers' => array_map(fn ($manager) => [
                'name' => $manager->name,
                'data' => $series($this->teamRepIds($manager)),
            ], $this->salesManagers()),
            'people' => collect($people)->mapWithKeys(fn ($person) => [
                $person['id'] => ['name' => $person['name'], 'data' => $series([$person['id']])],
            ])->all(),
            'people_options' => $people,
        ];
    }

    private function dayRange(Carbon $start, Carbon $end): array
    {
        $days = [];
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $days[] = $day->format('d M');
        }
        return $days;
    }

    /**
     * Daily approved booking value attributed by lead owner.
     * Uses the payment_audit_trail → lead_followups → leads chain, summed by paid_date.
     */
    private function dailySales(Carbon $start, Carbon $end, ?array $repIds): array
    {
        $series = [];
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $series[] = app(\App\Services\EffectiveCustomerPayments::class)->cashForPeriod($day, $day->copy()->addDay(), $repIds);
        }
        return $series;
    }

    private function salesManagers(): array
    {
        return User::where('status', 1)
            ->whereHas('userType', function ($q) {
                $q->whereIn('user_type', [UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER]);
            })
            ->orderBy('name')
            ->get()
            ->all();
    }

    private function activeSalesPeopleQuery(): Builder
    {
        return User::where('status', 1)
            ->whereHas('userType', function ($q) {
                $q->whereIn('user_type', UserType::SALES_ROLES);
            })
            ->orderBy('name');
    }

    private function salesPeople(): array
    {
        $people = $this->activeSalesPeopleQuery()->get();

        $assignments = SalesExecutiveAssignment::where('status', 1)
            ->whereIn('sales_executive_id', $people->pluck('id'))
            ->get()
            ->keyBy('sales_executive_id');

        $list = [];
        foreach ($people as $person) {
            $managerId = $assignments->get($person->id)?->manager_id;
            $isManager = in_array($person->userType?->user_type, [UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER], true);
            $list[] = [
                'id' => $person->id,
                'name' => $person->name,
                'group' => $isManager ? 'Sales managers' : ($managerId ? (User::find($managerId)?->name ?? 'Sales Executives') : 'Sales Executives'),
            ];
        }
        return $list;
    }

    private function teamRepIds(User $manager): array
    {
        return SalesExecutiveAssignment::getSalesExecutivesForManager($manager->id)
            ->pluck('id')
            ->push($manager->id)
            ->unique()
            ->values()
            ->all();
    }

    /* ------------------------------------------------------------------ */
    /* Lead sources (donut)                                                */
    /* ------------------------------------------------------------------ */

   
private function leadSources(array $period): array
{
    $start = $period['start']->copy();
    $end = $period['end']->copy();

    $leads = Lead::query()
        ->where('created_at', '>=', $start)
        ->where('created_at', '<', $end);

    $total = (clone $leads)->count();

    // A source is attributed to the lead, not merely
    // to a later event occurring in the same month.

   $websiteIds = DB::table('email_lead_logs')
    ->whereNotNull('lead_id')
    ->where('source_type', 'website_form')
    ->select('lead_id');

$emailIds = DB::table('email_lead_logs')
    ->whereNotNull('lead_id')
    ->where(function ($query) {
        $query->where('source_type', 'email')
            ->orWhereNull('source_type');
    })
    ->select('lead_id');

        $instagramIds = DB::table('whatsapp_lead_integrations')
            ->whereNotNull('lead_id')
            ->select('lead_id');

        $whatsappIds = DB::table('whatsapp_lead_integrations')
            ->whereNotNull('lead_id')
            ->select('lead_id');

        if (DB::getDriverName() === 'sqlite') {
            // SQLite tests may contain legacy non-JSON payloads.
            // CASE prevents json_extract from reading malformed JSON.
            $sourceExpression = "
                CASE
                    WHEN json_valid(payload)
                    THEN json_extract(payload, '$._source')
                    ELSE NULL
                END
            ";

            $instagramIds->whereRaw(
                "($sourceExpression) = ?",
                ['instagram']
            );

            $whatsappIds->whereRaw(
                "($sourceExpression) IS NULL
                OR ($sourceExpression) = ?",
                ['whatsapp']
            );
        } else {
            // PostgreSQL JSON/JSONB source metadata.
            $instagramIds->where(
                'payload->_source',
                'instagram'
            );

            $whatsappIds->where(function ($query) {
                $query
                    ->whereNull('payload->_source')
                    ->orWhere('payload->_source', 'whatsapp');
            });
        }

    $ivrIds = DB::table('ivr_call_logs')
        ->whereNotNull('lead_id')
        ->select('lead_id');

    // Preserve the existing Email-first priority.
// Existing Email-first priority.
$email = (clone $leads)
    ->whereIn('id', $emailIds)
    ->count();

$website = (clone $leads)
    ->whereIn('id', $websiteIds)
    ->whereNotIn('id', $emailIds)
    ->count();

$instagram = (clone $leads)
    ->whereIn('id', $instagramIds)
    ->whereNotIn('id', $emailIds)
    ->whereNotIn('id', $websiteIds)
    ->count();

$whatsapp = (clone $leads)
    ->whereIn('id', $whatsappIds)
    ->whereNotIn('id', $emailIds)
    ->whereNotIn('id', $websiteIds)
    ->whereNotIn('id', $instagramIds)
    ->count();

$ivr = (clone $leads)
    ->whereIn('id', $ivrIds)
    ->whereNotIn('id', $emailIds)
    ->whereNotIn('id', $websiteIds)
    ->whereNotIn('id', $instagramIds)
    ->whereNotIn('id', $whatsappIds)
    ->count();

// Manual / Other needs positive evidence that staff entered the lead. The
// CRM does not record a lead's creation channel yet, so no lead qualifies
// and leads without any integration record are reported as Unattributed /
// Unknown rather than assumed to be manual entries.
$manual = 0;

$other = max(
    0,
    $total - $email - $website
        - $instagram - $whatsapp - $ivr - $manual
);
    return [
        'total' => $total,
        'buckets' => [
            [
                'label' => 'Email',
                'count' => $email,
                'color' => '#d97706',
            ],
            [
            'label' => 'Website Form',
            'count' => $website,
            'color' => '#0ea5e9',
        ],
            [
                'label' => 'Instagram',
                'count' => $instagram,
                'color' => '#e1306c',
            ],
            [
                'label' => 'WhatsApp',
                'count' => $whatsapp,
                'color' => '#12395b',
            ],
            [
                'label' => 'IVR calls',
                'count' => $ivr,
                'color' => '#178a4c',
            ],
            [
                'label' => 'Manual / Other',
                'count' => $manual,
                'color' => '#7c3aed',
            ],
            [
                'label' => 'Unattributed / Unknown',
                'count' => $other,
                'color' => '#2f6fed',
            ],
        ],
    ];
}

    /* ------------------------------------------------------------------ */
    /* Sales pipeline funnel                                               */
    /* ------------------------------------------------------------------ */

  
private function funnel(array $period): array
{
    $start = $period['start']->copy();
    $nextMonth = $period['end']->copy();

    $monthlyLeads = Lead::query()
        ->select('id')
        ->where('created_at', '>=', $start)
        ->where('created_at', '<', $nextMonth);

    $new = (clone $monthlyLeads)->count();

    // Statuses 10 and 11 are workflow-only.
    // They must not overwrite the underlying business status.
    $latestStatuses = DB::table('lead_followups')
        ->whereIn('lead_id', $monthlyLeads)
        ->whereNotIn('status', LeadFollowup::FOLLOWUP_ONLY_STATUSES)
        ->whereRaw(
            'id = (
                select latest.id
                from lead_followups as latest
                where latest.lead_id = lead_followups.lead_id
                  and latest.status not in (10, 11)
                order by latest.created_at desc, latest.id desc
                limit 1
            )'
        )
        ->selectRaw('status, COUNT(*) as total')
        ->groupBy('status')
        ->pluck('total', 'status');

    $active = collect([
        LeadFollowup::STATUS_ACTIVE,
        LeadFollowup::STATUS_PENDING,
    ])->sum(fn ($status) => (int) $latestStatuses->get($status, 0));

    $partial = (int) $latestStatuses->get(
        LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 0
    );

    $full = (int) $latestStatuses->get(
        LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 0
    );

    $completed = (int) $latestStatuses->get(
        LeadFollowup::STATUS_RIDE_COMPLETED, 0
    );

    $cancelled = (int) $latestStatuses->get(
        LeadFollowup::STATUS_CANCELLED, 0
    );

    return [
        'new' => $new,
        'active' => $active,
        'booked' => $partial + $full + $completed,
        'partial' => $partial,
        'full' => $full,
        'cancelled' => $cancelled,
    ];
}

    /* ------------------------------------------------------------------ */
    /* Manager target attainment                                           */
    /* ------------------------------------------------------------------ */

    private function managerAttainment(array $period): array
    {
        $progress = app(DashboardController::class);

        // Targets are monthly. A Custom period adds each included month's
        // target and achieved amount, using the existing monthly rules.
        $months = [];
        for ($month = $period['start']->copy(); $month->lt($period['end']); $month->addMonthNoOverflow()) {
            $months[] = [(int) $month->format('Y'), (int) $month->format('m')];
        }

        $rows = [];
        foreach ($this->salesManagers() as $manager) {
            $repIds = $this->teamRepIds($manager);
            $target = 0.0;
            $achieved = 0.0;
            foreach ($months as [$year, $monthNum]) {
                $target += (float) $this->targets->amountForUsers($repIds, $year, $monthNum);
                $achieved += (float) $progress->calculateAchievedAmountForRepIds($repIds, $year, $monthNum);
            }
            $pct = $target > 0 ? round($achieved / $target * 100) : null;

            $rows[] = [
                'name' => $manager->name,
                'role' => $manager->userType->user_type ?? '',
                'initials' => $this->initials($manager->name),
                'target' => $target,
                'achieved' => $achieved,
                'pct' => $pct,
            ];
        }

        usort($rows, fn ($a, $b) => ($b['pct'] ?? -1) <=> ($a['pct'] ?? -1));
        return $rows;
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = strtoupper(substr($parts[0] ?? 'U', 0, 1));
        $last = strtoupper(substr(end($parts) ?: '', 0, 1));
        return $first . ($last !== $first ? $last : '');
    }

    /* ------------------------------------------------------------------ */
    /* Operations & people                                                 */
    /* ------------------------------------------------------------------ */

    private function operations(): array
    {
       
        $today = today();

        $ridesToday = LeadRide::query()
            ->whereLeadNotCancelled()
            ->whereHas('enquiry.vouchers')
            ->whereDate('from_date', $today->toDateString())
            ->distinct()
            ->count('lead_id');

        $rides48h = LeadRide::query()
            ->whereLeadNotCancelled()
            ->whereHas('enquiry.vouchers')
            ->whereBetween('from_date', [
                now(),
                now()->copy()->addHours(48),
            ])
            ->distinct()
            ->count('lead_id');

        $openCases = OperationCase::whereIn('status', [
            OperationCase::STATUS_PENDING,
            OperationCase::STATUS_IN_PROGRESS,
        ]);

        $casesByType = (clone $openCases)
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->orderByDesc('total')
            ->pluck('total', 'type')
            ->all();

        $attendance = $this->attendanceToday($today);
        $kpiAvg = $this->averageSalesKpi();

        $updatesSubmitted = SalesDailyUpdate::whereDate('update_date', $today)->distinct()->count('user_id');
        $salesTeamSize = User::where('status', 1)->whereHas('userType', function ($q) {
            $q->whereIn('user_type', UserType::SALES_ROLES);
        })->count();

        return [
            'rides_today' => $ridesToday,
            'rides_48h' => $rides48h,
            'cases_total' => array_sum($casesByType),
            'cases_by_type' => $casesByType,
            'attendance' => $attendance,
            'kpi_avg' => $kpiAvg,
            'updates_submitted' => $updatesSubmitted,
            'updates_expected' => $salesTeamSize,
        ];
    }

    private function attendanceToday(Carbon $today): array
    {
        $counts = [
            'present' => 0,
            'absent' => 0,
            'leave' => 0,
            'state' => 'no_data',
        ];

        try {
            // AttendanceRecord's global scope excludes voided corrections.
            // Use raw_status: paycode contains payroll/employee codes, not P/A/L.
            $records = \App\Models\AttendanceRecord::query()
                ->whereDate('attendance_date', $today->toDateString())
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->get(['id', 'user_id', 'raw_status', 'in_time', 'updated_at']);

            if ($records->isEmpty()) {
                return $counts;
            }

            // One effective attendance row per employee, newest correction wins.
            $records = $records->whereNotNull('user_id')->unique('user_id');
            $counts['state'] = 'available';

            $leave = ['L', 'LEAVE', 'CL', 'SL', 'PL', 'EL', 'ML', 'LOP'];
            $off = array_merge(
                ['WO', 'W/O', 'OFF', 'HOLIDAY', 'H', 'HLD', 'POW', 'HD', 'HALF DAY', 'HALF-DAY'],
                (array) config('kpi.attendance.non_scheduled_statuses', [])
            );

            foreach ($records as $record) {
                $status = strtoupper(trim((string) $record->raw_status));

                if (in_array($status, ['A', 'ABSENT'], true)) {
                    $counts['absent']++;
                } elseif (in_array($status, $leave, true)) {
                    $counts['leave']++;
                } elseif (in_array($status, $off, true)) {
                    continue;
                } elseif (in_array($status, ['P', 'PRESENT', 'MIS'], true)
                    || ($status === '' && !empty($record->in_time))) {
                    $counts['present']++;
                }
            }

            return $counts;
        } catch (\Throwable $e) {
            report($e);
            $counts['state'] = 'error';
            return $counts;
        }
    }

    private function averageSalesKpi(): ?float
{
    $users = User::query()
        ->where('status', 1)
        ->whereHas('userType', function ($query) {
            $query->whereIn('user_type', UserType::SALES_ROLES);
        })
        ->get();

    if ($users->isEmpty()) {
        return null;
    }

    $dashboard = app(KpiDashboardService::class);

    $from = now()->copy()->startOfMonth()->startOfDay();
    $asOf = now()->copy()->endOfDay();

    $scores = [];

    foreach ($users as $user) {
        $result = $dashboard->forUser($user, $asOf, $from);

        if (
            ($result['configured'] ?? false) &&
            isset($result['overall_score']) &&
            is_numeric($result['overall_score'])
        ) {
            $scores[] = (float) $result['overall_score'];
        }
    }

    if ($scores === []) {
        return null;
    }

    return round(array_sum($scores) / count($scores), 2);
}

    /* ------------------------------------------------------------------ */
    /* Automation health                                                   */
    /* ------------------------------------------------------------------ */

    private function automation(): array
    {
        return [
            'whatsapp_ai' => $this->probe(
                fn () => WhatsAppAiReplyBatch::whereDate('processed_at', today())->count()
            ),
            'call_summaries' => $this->probe(function () {
                return CallSummaryIntegration::query()
                    ->whereIn('status', [
                        'received',
                        'pending_lead',
                        'failed',
                    ])
                    ->where(
                        'attempt_count',
                        '<',
                        (int) config('call_summary.max_attempts', 360)
                    )
                    ->count();
            }),
            'email_leads_fetched' => $this->probe(fn () => EmailLeadLog::whereDate('received_at', today())->count()),
            'lead_ai_scoring' => $this->probe(fn () => LeadAiScore::whereIn('status', ['pending', 'processing'])->count()),
            'failed_jobs' => $this->probe(fn () => DB::table('failed_jobs')->count()),

'failed_job_details' => $this->probe(function () {
    return DB::table('failed_jobs')
        ->orderByDesc('failed_at')
        ->limit(20)
        ->get([
            'id',
            'connection',
            'queue',
            'failed_at',
            'exception',
        ])
        ->map(function ($job) {
            return [
                'id' => $job->id,
                'connection' => $job->connection,
                'queue' => $job->queue,
                'failed_at' => $job->failed_at,
                'error_type' => $this->failedJobExceptionType($job->exception),
            ];
        })
        ->all();
        }),
            'heartbeat_stale' => $this->heartbeatStale(),
        ];
    }

    private function failedJobExceptionType(?string $exception): string
    {
        // Failed-job text can contain arbitrary data. Only publish known class names.
        $knownTypes = [
            \Exception::class,
            \Error::class,
            \RuntimeException::class,
            \LogicException::class,
            \InvalidArgumentException::class,
            \UnexpectedValueException::class,
            \DomainException::class,
            \OutOfBoundsException::class,
            \TypeError::class,
            \ArgumentCountError::class,
            \ValueError::class,
            \DivisionByZeroError::class,
            \ErrorException::class,
            \PDOException::class,
            \Illuminate\Database\QueryException::class,
            \Illuminate\Database\Eloquent\ModelNotFoundException::class,
            \Illuminate\Queue\MaxAttemptsExceededException::class,
            \Symfony\Component\ErrorHandler\Error\FatalError::class,
            \App\Exceptions\AiProviderException::class,
        ];

        preg_match('/\A([A-Za-z_][A-Za-z0-9_\\\\]*)(?=:[ \t]| in |\r?\n|\z)/', $exception ?? '', $match);
        $type = $match[1] ?? '';

        return in_array($type, $knownTypes, true) ? $type : 'Unknown exception';
    }

    private function probe(callable $callback)
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function heartbeatStale(): bool
    {
        try {
            $path = storage_path('framework/scheduler-heartbeat.txt');
            $maxAge = (int) config('crm.scheduler_heartbeat_max_age_minutes', 10);
            return !File::exists($path)
                || Carbon::parse(File::get($path))->lte(now()->subMinutes($maxAge));
        } catch (\Throwable $e) {
            return true;
        }
    }
}
