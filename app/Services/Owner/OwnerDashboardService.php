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
        $month = $month->copy()->startOfMonth();

        $accounts = $this->accounts->forMonth($month);
        $profitLoss = $this->profitLoss->forPeriod($month, $month->copy()->endOfMonth());
        $previousProfitLoss = $this->profitLoss->forPeriod(
            $month->copy()->subMonth()->startOfMonth(),
            $month->copy()->subMonth()->endOfMonth()
        );

        return [
            'month' => $month,
            'health' => $this->health($accounts['money'], $accounts['previous'], $month, $profitLoss, $previousProfitLoss),
            'attention' => $this->attention($accounts['pending']),
            'salesChart' => $this->salesChart($month),
            'sources' => $this->leadSources($month),
            'funnel' => $this->funnel($month),
            'attainment' => $this->managerAttainment($month),
            'operations' => $this->operations(),
            'automation' => $this->automation(),
            'productSales' => $this->productSales($month),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* KPI row                                                             */
    /* ------------------------------------------------------------------ */

    private function health(array $money, array $previous, Carbon $month, array $profitLoss, array $previousProfitLoss): array
    {
        $paidOut = $money['vendor_paid'] + $money['customer_refunded'];
        $paidOutPrev = $previous['vendor_paid'] + $previous['customer_refunded'];
        $activeBookings = app(SalesBookingCohortService::class)
            ->leadIdsForPeriod(
                $month->copy()->startOfMonth(),
                $month->copy()->endOfMonth()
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

   
        private function salesChart(Carbon $month): array
        {
            $start = $month->copy()->startOfMonth();
            $end = $month->copy()->endOfMonth();

            // Do not include dates beyond today.
            if ($end->gt(today())) {
                $end = today();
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


private function productSales(Carbon $month): array
{
    $leadIds = app(SalesBookingCohortService::class)
        ->leadIdsForPeriod(
            $month->copy()->startOfMonth(),
            $month->copy()->endOfMonth()
        );

    $empty = [
        'total' => 0.0,
        'bookings' => 0,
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
        ->with(['enquiry.leadVendorPayments.vendor'])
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

    $pricingSnapshots = LeadFollowup::latestPricingSnapshotsForLeads($leadIds->all());
    if ($pricingSnapshots instanceof \Illuminate\Database\Eloquent\Collection) {
        $pricingSnapshots->load('enquiry.leadVendorPayments.vendor');
    }

    $leads = Lead::query()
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

    // Accumulate exactly one revenue amount per booking.
    $addBooking = function (
        array &$summary,
        string $key,
        string $label,
        float $amount
    ): void {
        $summary['total'] += $amount;
        $summary['bookings']++;

        if (!isset($summary['rows'][$key])) {
            $summary['rows'][$key] = [
                'product' => $label,
                'count' => 0,
                'amount' => 0.0,
            ];
        }

        $summary['rows'][$key]['count']++;
        $summary['rows'][$key]['amount'] += $amount;
    };

    foreach ($leads as $lead) {
        $followup = $latest->get($lead->id);

        if (!$followup) {
            continue;
        }

        // Same booking-price source as ProfitLossSummaryService::forPeriod:
        // the latest valid pricing snapshot (e.g. a revision saved under
        // Active), falling back to the latest financial follow-up.
        $pricing = $pricingSnapshots->get($lead->id);

        $financial = $this->profitLoss->forFollowup($pricing ?? $followup);

        if (empty($financial['has_approved_payment'])) {
            continue;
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

        $addBooking($company, $key, $label, $amount);

        $repId = (string) ($lead->representative_user_id ?? '');

        $personKey = $repId !== '' ? $repId : 'unassigned';

        if (!isset($people[$personKey])) {
            $people[$personKey] = $empty;
        }

        $addBooking(
            $people[$personKey],
            $key,
            $label,
            $amount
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

    private function salesPeople(): array
    {
        $people = User::where('status', 1)
            ->whereHas('userType', function ($q) {
                $q->whereIn('user_type', UserType::SALES_ROLES);
            })
            ->orderBy('name')
            ->get();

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

   
private function leadSources(Carbon $month): array
{
    $start = $month->copy()->startOfMonth();
    $end = $start->copy()->addMonth();

    $leads = Lead::query()
        ->where('created_at', '>=', $start)
        ->where('created_at', '<', $end);

    $total = (clone $leads)->count();

    // A source is attributed to the lead, not merely
    // to a later event occurring in the same month.

    $emailIds = DB::table('email_lead_logs')
        ->whereNotNull('lead_id')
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
    $email = (clone $leads)
        ->whereIn('id', $emailIds)
        ->count();

    // Separate Instagram before the generic WhatsApp bucket.
    $instagram = (clone $leads)
        ->whereIn('id', $instagramIds)
        ->whereNotIn('id', $emailIds)
        ->count();

    $whatsapp = (clone $leads)
        ->whereIn('id', $whatsappIds)
        ->whereNotIn('id', $emailIds)
        ->whereNotIn('id', $instagramIds)
        ->count();

    $ivr = (clone $leads)
        ->whereIn('id', $ivrIds)
        ->whereNotIn('id', $emailIds)
        ->whereNotIn('id', $instagramIds)
        ->whereNotIn('id', $whatsappIds)
        ->count();

    $other = max(
        0,
        $total - $email - $instagram - $whatsapp - $ivr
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
                'count' => $other,
                'color' => '#2f6fed',
            ],
        ],
    ];
}

    /* ------------------------------------------------------------------ */
    /* Sales pipeline funnel                                               */
    /* ------------------------------------------------------------------ */

  
private function funnel(Carbon $month): array
{
    $start = $month->copy()->startOfMonth();
    $nextMonth = $month->copy()->addMonth();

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

    private function managerAttainment(Carbon $month): array
    {
        $year = (int) $month->format('Y');
        $monthNum = (int) $month->format('m');
        $progress = app(DashboardController::class);

        $rows = [];
        foreach ($this->salesManagers() as $manager) {
            $repIds = $this->teamRepIds($manager);
            $target = $this->targets->amountForUsers($repIds, $year, $monthNum);
            $achieved = $progress->calculateAchievedAmountForRepIds($repIds, $year, $monthNum);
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
            'whatsapp_ai' => $this->probe(fn () => WhatsAppAiReplyBatch::whereDate('created_at', today())->count()),
            'call_summaries' => $this->probe(fn () => CallSummaryIntegration::where('status', 'pending')->count()),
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
            $firstLine = strtok(
                (string) $job->exception,
                "\r\n"
            ) ?: '';

            // Show exception type only.
            // Do not expose payloads, tokens or raw stack traces.
            preg_match(
                '/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]*/',
                $firstLine,
                $match
            );

            return [
                'id' => $job->id,
                'connection' => $job->connection,
                'queue' => $job->queue,
                'failed_at' => $job->failed_at,
                'error_type' => $match[0] ?? 'Unknown',
            ];
        })
        ->all();
        }),
            'heartbeat_stale' => $this->heartbeatStale(),
        ];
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
