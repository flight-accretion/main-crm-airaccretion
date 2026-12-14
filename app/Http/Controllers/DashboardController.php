<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\Lead;
use App\Models\User;
use App\Models\Target;
use App\Models\Service;
use App\Models\Product;
use App\Models\LeadRide;
use App\Models\UserType;
use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Services\LeadAllocationService;
use App\Services\SalesAmountCalculator;
use App\Services\Payments\EffectivePaymentStatusResolver;
use App\Models\SalesDailyUpdate;
use App\Models\KpiOutreachAssignment;
use Illuminate\Http\Request;
use App\Services\SalespersonPresenceService;
use function App\Helpers\getRepresentativeIds;
use App\Services\TargetResolverService;

class DashboardController extends Controller
{
    private const TARGET_WORKING_DAYS_TOTAL = 26;

    private function resolveRepresentativeIds(
    User $currentUser,
    ?string $userId = null
    ) {
        $userType = $currentUser->authorizationRole();

        $isManager = in_array($userType, [
            UserType::SALES_MANAGER,
            UserType::SENIOR_SALES_MANAGER,
        ], true);

        $isOversight = in_array($userType, [
            UserType::SUPER_ADMIN,
            UserType::ADMIN,
        ], true);

        if ($userId) {
            $targetUser = User::with('userType')->find($userId);

            if (!$targetUser) {
                return null;
            }

            if ($isOversight) {
                return [$targetUser->id];
            }

            if ((string) $userId === (string) $currentUser->id) {
                return [$currentUser->id];
            }

            if (!$isManager) {
                return false;
            }

            $assigned = \App\Models\SalesExecutiveAssignment::
                getActiveSalesExecutivesForManager($currentUser->id);

            $allowed = $assigned->contains(
                fn ($member) =>
                    (string) $member->id === (string) $userId
            );

            return $allowed ? [$targetUser->id] : false;
        }

        if ($isManager) {
            return [$currentUser->id];
        }

        if ($isOversight) {
            $typeIds = UserType::whereIn('user_type', [
                UserType::SALES_MANAGER,
                UserType::SENIOR_SALES_MANAGER,
                UserType::SALES_EXECUTIVE,
            ])->pluck('id');

            return User::whereIn('user_type_id', $typeIds)
                ->where('status', 1)
                ->pluck('id')
                ->toArray();
        }

        return [$currentUser->id];
    }

    private function resolveTargetPeriod(?Request $request = null): array
    {
        $now = Carbon::now('Asia/Kolkata');
        $year = (int) ($request && $request->filled('target_year') ? $request->input('target_year') : $now->year);
        $month = (int) ($request && $request->filled('target_month') ? $request->input('target_month') : $now->month);

        if ($request && $request->filled('from_date') && !$request->filled('target_year') && !$request->filled('target_month')) {
            try {
                $fromDate = Carbon::parse($request->input('from_date'));
                $year = (int) $fromDate->year;
                $month = (int) $fromDate->month;
            } catch (\Throwable $e) {
                $year = (int) $now->year;
                $month = (int) $now->month;
            }
        }

        return [
            'year' => $year > 0 ? $year : (int) $now->year,
            'month' => $month >= 1 && $month <= 12 ? $month : (int) $now->month,
        ];
    }

    private function resolveDashboardMonthRange(
        Request $request
    ): array {
        $period = $this->resolveTargetPeriod($request);

        $start = Carbon::create(
            $period['year'],
            $period['month'],
            1,
            0,
            0,
            0,
            'Asia/Kolkata'
        )->startOfMonth();

        return [
            'today' => Carbon::now('Asia/Kolkata')->toDateString(),
            'start' => $start->toDateString(),
            'end' => $start->copy()->endOfMonth(),
            'next' => $start->copy()
                ->addMonthNoOverflow()->toDateString(),
            'previous' => $start->copy()
                ->subMonthNoOverflow()->toDateString(),
            'label' => $start->format('F Y'),
        ];
    }

    private function resolveTodayClosed(?Request $request = null): bool
    {
        return $request && $request->has('today_closed') ? $request->boolean('today_closed') : false;
    }

    private function calculateWorkingDayStats(int $year, int $month, bool $todayClosed): array
    {
        $now = Carbon::now('Asia/Kolkata');
        $workingDaysTotal = self::TARGET_WORKING_DAYS_TOTAL;
        $isCurrentMonth =
        (int) $now->year === $year
        && (int) $now->month === $month;
       $periodStart = Carbon::create(
    $year,
    $month,
    1,
    0,
    0,
    0,
    'Asia/Kolkata'
)->startOfDay();

        if ($periodStart->gt($now)) {
            $workingDaysCompleted = 0;
            $remainingDays = $workingDaysTotal;
        } elseif ($isCurrentMonth) {
            $workingDaysCompleted = min($workingDaysTotal, max(0, (int) $now->day));
            $remainingDays = $todayClosed
                ? $workingDaysTotal - $workingDaysCompleted
                : $workingDaysTotal - $workingDaysCompleted + 1;
        } else {
            $workingDaysCompleted = $workingDaysTotal;
            $remainingDays = 0;
        }

        return [
            'working_days_total' => $workingDaysTotal,
            'working_days_completed' => max(0, $workingDaysCompleted),
            'remaining_days' => max(0, $remainingDays),
            'today_closed' => $todayClosed,
        ];
    }

    /**
     * Public: also used by OwnerDashboardService for manager attainment.
     */
    public function calculateAchievedAmountForRepIds(
        array $repIds,
        int $year,
        int $month,
        ?Carbon $paidDate = null
    ): float {
        $achievement = app(
            \App\Services\Sales\SalesAchievementService::class
        );

        if (empty($repIds)) {
            return 0.0;
        }

        $now = Carbon::now('Asia/Kolkata');

        if ($paidDate) {
            $day = $paidDate->copy()->startOfDay();

            return $achievement->amountForPeriod(
                $day,
                $day->copy()->endOfDay(),
                $repIds
            );
        }

        $from = Carbon::create(
            $year,
            $month,
            1,
            0,
            0,
            0,
            'Asia/Kolkata'
        )->startOfMonth();

        if ($from->gt($now)) {
            return 0.0;
        }

        $to = $from->copy()->endOfMonth();

        if ($from->isSameMonth($now)) {
            $to = $now->copy()->endOfDay();
        }

        return $achievement->amountForPeriod(
            $from,
            $to,
            $repIds
        );
    }

  /**
   * Public: also used by OwnerDashboardService for manager attainment.
   */
  public function calculateTargetProgressForRepIds(
    array $repIds,
    int $year,
    int $month,
    bool $todayClosed = false
): array {

    $repIds = array_values(
        array_filter(
            array_unique($repIds)
        )
    );

    /*
     * Resolve configured target.
     *
     * Exact month target takes priority.
     * If no target exists for this month,
     * TargetResolverService carries forward
     * the latest previous active target.
     */
    $targetResolver = app(
        TargetResolverService::class
    );

    $targetAmount = empty($repIds)
        ? 0.0
        : $targetResolver->amountForUsers(
            $repIds,
            $year,
            $month
        );

    /*
     * SALES ARE ALWAYS FOR THE REQUESTED MONTH.
     *
     * Only target configuration is carried forward.
     * Sales are never carried from the previous month.
     */
    $salesDoneTillNow =
        $this->calculateAchievedAmountForRepIds(
            $repIds,
            $year,
            $month
        );

   $now = Carbon::now('Asia/Kolkata');

$isCurrentMonth =
    (int) $now->year === $year
    && (int) $now->month === $month;

$todaySalesAmount = $isCurrentMonth
    ? $this->calculateAchievedAmountForRepIds(
        $repIds,
        $year,
        $month,
        $now->copy()->startOfDay()
    )
    : 0.0;

    $workingStats =
        $this->calculateWorkingDayStats(
            $year,
            $month,
            $todayClosed
        );

    /*
     * Important:
     *
     * target = 0 does NOT mean target achieved.
     */
    $hasTarget = $targetAmount > 0;

    $remainingTarget = $hasTarget
        ? max(
            0,
            $targetAmount - $salesDoneTillNow
        )
        : 0.0;

    /*
     * Required Daily Target
     */
    if (!$hasTarget) {

        $requiredDailyTarget = 0.0;
        $status = 'No target assigned';

    } elseif ($salesDoneTillNow >= $targetAmount) {

        $requiredDailyTarget = 0.0;
        $status = 'Target achieved';

    } elseif ($workingStats['remaining_days'] <= 0) {

        $requiredDailyTarget = $remainingTarget;
        $status = 'Period over / target missed';

    } else {

        $requiredDailyTarget =
            $remainingTarget /
            $workingStats['remaining_days'];

        $status = 'Active';
    }

    /*
     * Monthly progress
     */
    $attainmentPercent = $hasTarget
        ? round(
            ($salesDoneTillNow / $targetAmount) * 100,
            2
        )
        : 0.0;

    /*
     * Run rate
     */
    $currentRunRate =
        $workingStats['working_days_completed'] > 0
            ? $salesDoneTillNow /
                $workingStats['working_days_completed']
            : 0.0;

    $projectedMonthEndSales =
        $currentRunRate *
        $workingStats['working_days_total'];

    /*
     * Daily progress
     *
     * No configured/effective target = 0%.
     */
    if (!$hasTarget) {

        $dailyProgressPercent = 0.0;

    } elseif ($requiredDailyTarget > 0) {

        $dailyProgressPercent = round(
            (
                $todaySalesAmount /
                $requiredDailyTarget
            ) * 100,
            2
        );

    } else {

        /*
         * Target is legitimately already achieved.
         */
        $dailyProgressPercent =
            $salesDoneTillNow >= $targetAmount
                ? 100.0
                : 0.0;
    }

    /*
     * Keep progress bars capped at 100.
     * Raw attainment remains available separately.
     */
    $monthlyDisplayPercent = min(
        100,
        max(0, $attainmentPercent)
    );

    $dailyDisplayPercent = min(
        100,
        max(0, $dailyProgressPercent)
    );

    $monthlyProgress = [
        'achievement_percentage' =>
            $monthlyDisplayPercent,

        'remaining_amount' =>
            $remainingTarget,

        'target_amount' =>
            $targetAmount,

        'achieved_amount' =>
            max(0, $salesDoneTillNow),

        'sales_amount' =>
            max(0, $salesDoneTillNow),
    ];

    $dailyProgress = [
        'achievement_percentage' =>
            $dailyDisplayPercent,

        'remaining_amount' =>
            max(
                0,
                $requiredDailyTarget -
                $todaySalesAmount
            ),

        'target_amount' =>
            max(0, $requiredDailyTarget),

        'achieved_amount' =>
            max(0, $todaySalesAmount),

        'sales_amount' =>
            max(0, $todaySalesAmount),
    ];

    return array_merge(
        $monthlyProgress,
        $workingStats,
        [
            'has_target' =>
                $hasTarget,

            'month_name' =>
                Carbon::create(
                    $year,
                    $month,
                    1
                )->format('F'),

            'year' =>
                $year,

            'required_daily_target' =>
                max(0, $requiredDailyTarget),

            'target_status' =>
                $status,

            'status' =>
                $status,

            /*
             * Raw actual attainment.
             * Can exceed 100.
             */
            'attainment_percent' =>
                $attainmentPercent,

            'current_run_rate' =>
                max(0, $currentRunRate),

            'projected_month_end_sales' =>
                max(
                    0,
                    $projectedMonthEndSales
                ),

            'gap_vs_target' =>
                $hasTarget
                    ? max(
                        0,
                        $targetAmount -
                        $salesDoneTillNow
                    )
                    : 0.0,

            'today_sales_amount' =>
                max(0, $todaySalesAmount),

            'monthly_progress' =>
                $monthlyProgress,

            'daily_progress' =>
                $dailyProgress,

            'target_calculation' => [

                'has_target' =>
                    $hasTarget,

                'monthly_target' =>
                    $targetAmount,

                'sales_done_till_now' =>
                    max(0, $salesDoneTillNow),

                'working_days_total' =>
                    $workingStats[
                        'working_days_total'
                    ],

                'working_days_completed' =>
                    $workingStats[
                        'working_days_completed'
                    ],

                'today_closed' =>
                    $workingStats[
                        'today_closed'
                    ],

                'remaining_days' =>
                    $workingStats[
                        'remaining_days'
                    ],

                'remaining_target' =>
                    $remainingTarget,

                'required_daily_target' =>
                    max(
                        0,
                        $requiredDailyTarget
                    ),

                'status' =>
                    $status,

                'attainment_percent' =>
                    $attainmentPercent,

                'current_run_rate' =>
                    max(
                        0,
                        $currentRunRate
                    ),

                'projected_month_end_sales' =>
                    max(
                        0,
                        $projectedMonthEndSales
                    ),

                'gap_vs_target' =>
                    $hasTarget
                        ? max(
                            0,
                            $targetAmount -
                            $salesDoneTillNow
                        )
                        : 0.0,
            ],
        ]
    );
}

    public function moreLeads()
{
    $user = auth()->user();

    if (!$user) {
        abort(401);
    }

    $isSalesRole = $user->userType
        && in_array(
            $user->userType->user_type,
            \App\Models\UserType::SALES_ROLES
        );

    return view(
        'admin.pages.lead-allocation.more-leads',
        compact(
            'user',
            'isSalesRole'
        )
    );
}

    private function buildTeamMemberProgress(array $repIds, int $year, int $month, bool $todayClosed = false)
    {
        $repIds = array_values(array_filter(array_unique($repIds)));
        if (empty($repIds)) {
            return collect();
        }

        return User::whereIn('id', $repIds)
            ->where('status', 1)
            ->orderBy('name')
            ->get()
            ->map(function ($member) use ($year, $month, $todayClosed) {
                $progress = $this->calculateTargetProgressForUser($member, $year, $month, $todayClosed);
                $progress['user_id'] = $member->id;
                $progress['user_name'] = $member->name;

                return $progress;
            })
            ->values();
    }

    private function calculateTargetProgressForUser(User $user, ?int $year = null, ?int $month = null, bool $todayClosed = false): array
    {
        $year = $year ?? date('Y');
        $month = $month ?? date('n');
        $progress = $this->calculateTargetProgressForRepIds([$user->id], $year, $month, $todayClosed);
        $progress['user_name'] = $user->name;

        return $progress;
    }

    private function managerDashboardScope(Request $request, User $viewer): ?array
    {
        if (!in_array($viewer->authorizationRole(), [
            UserType::SALES_MANAGER, UserType::SENIOR_SALES_MANAGER,
        ], true)) {
            return null;
        }

        $data = $request->validate([
            'dashboard_view' => 'nullable|in:self,team',
            'dashboard_member' => 'nullable|uuid',
            'user_id' => 'nullable|uuid',
        ]);
        $view = ($data['dashboard_view'] ?? '') ?: 'self';
        $memberId = $data['dashboard_member'] ?? '';
        $legacyId = $data['user_id'] ?? '';
        if (empty($data['dashboard_view']) && $memberId === '' && $legacyId !== '' && $legacyId !== (string) $viewer->id) {
            $view = 'team';
            $memberId = $legacyId;
        }
        $members = \App\Models\SalesExecutiveAssignment::
            getActiveSalesExecutivesForManager($viewer->id)
            ->reject(fn ($member) => (string) $member->id === (string) $viewer->id)
            ->sortBy('name')->values();

        if ($view === 'self') {
            abort_if($memberId !== '', 422, 'Choose My Team before selecting a team member.');
            $ids = [$viewer->id];
        } else {
            $ids = $members->pluck('id')->all();
            if ($memberId !== '' && !in_array($memberId, $ids, true)) {
                abort_unless(User::whereKey($memberId)->exists(), 404, 'Employee not found.');
                abort(403, 'Employee is outside your team.');
            }
            if ($memberId !== '') {
                $ids = [$memberId];
            }
        }

        return ['view' => $view, 'member_id' => $memberId, 'ids' => $ids, 'members' => $members];
    }

    private function resolveDashboardRequestRepIds(Request $request, User $viewer, ?array $scope = null)
    {
        $userId = $request->validate(['user_id' => 'nullable|uuid'])['user_id'] ?? null;
        $scope = $scope ?? $this->managerDashboardScope($request, $viewer);
        if ($scope === null) {
            return $this->resolveRepresentativeIds($viewer, $userId);
        }
        if ($userId === null) {
            return $scope['ids'];
        }

        $resolved = $this->resolveRepresentativeIds($viewer, $userId);
        if (!is_array($resolved)) {
            return $resolved;
        }

        return in_array($userId, $scope['ids'], true) ? $resolved : false;
    }

    private function dashboardLeadRepIds(Request $request, User $viewer, array $targetRepIds): ?array
    {
        if (!$request->filled('user_id') && in_array($viewer->authorizationRole(), [
            UserType::ADMIN, UserType::SUPER_ADMIN, UserType::OWNER,
        ], true)) {
            return getRepresentativeIds($viewer);
        }

        return $targetRepIds;
    }

    private function dashboardDnpLeads($serviceId, ?array $repIds, array $range)
    {
        if (!$serviceId) {
            return collect();
        }

        return Lead::with(['client', 'representative'])
            ->whereRaw("replace(trim(both '\"' from service_ids::text), '\\', '') LIKE ?", ['%' . $serviceId . '%'])
            ->where('updated_at', '>=', $range['start'])
            ->where('updated_at', '<', $range['next'])
            ->when($repIds !== null, fn ($query) => $query->whereIn('representative_user_id', $repIds))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();
    }

    public function getSalesDashboard(Request $request)
    {
        $currentUser = auth()->user();
        $userType = $currentUser->authorizationRole();
        $managerDashboardScope = $this->managerDashboardScope($request, $currentUser);
        $targetRepIds = $this->resolveDashboardRequestRepIds($request, $currentUser, $managerDashboardScope);
        abort_if($targetRepIds === null, 404, 'Employee not found.');
        abort_if($targetRepIds === false, 403, 'Employee is outside your scope.');
        $representatives = $this->dashboardLeadRepIds($request, $currentUser, $targetRepIds);
        $targetPeriod = $this->resolveTargetPeriod($request);
        $todayClosed = $this->resolveTodayClosed($request);
        $currentYear = $targetPeriod['year'];
        $currentMonthNumber = $targetPeriod['month'];

        // Get current month target for Sales Executives
        $currentMonthTarget = null;
        $targetProgress = null;
        if ($userType === UserType::SALES_EXECUTIVE) {
           $currentMonthTarget = app(
                TargetResolverService::class
            )->targetForUser(
                $currentUser->id,
                $currentYear,
                $currentMonthNumber
            );

            $targetProgress = $this->calculateTargetProgressForUser(
                $currentUser, $currentYear, $currentMonthNumber, $todayClosed
            );
        }

        // If current user is a Sales Manager (or Senior), prepare assigned executives and team progress
        $assignedExecutives = collect();
        $teamTargetProgress = null;
        $teamMemberProgress = collect();
        if (in_array($userType, [UserType::SALES_MANAGER, UserType::SENIOR_SALES_MANAGER])) {
            $assignedExecutives = \App\Models\SalesExecutiveAssignment::getSalesExecutivesForManager($currentUser->id);

            $ids = $targetRepIds;
            if (!empty($ids)) {
                $teamTargetProgress = $this->calculateTargetProgressForRepIds($ids, $currentYear, $currentMonthNumber, $todayClosed);
                $teamMemberProgress = $this->buildTeamMemberProgress($ids, $currentYear, $currentMonthNumber, $todayClosed);
            } else {
                $teamTargetProgress = $this->calculateTargetProgressForRepIds([], $currentYear, $currentMonthNumber, $todayClosed);
            }
        }

        // If current user is Admin/Super Admin, prepare a full list of managers + sales executives
        if (in_array($userType, [UserType::SUPER_ADMIN, UserType::ADMIN])) {
            // fetch user_type ids for managers and executives
            $managerTypes = UserType::whereIn('user_type', [UserType::SALES_MANAGER, UserType::SENIOR_SALES_MANAGER])->pluck('id')->toArray();
            $execType = UserType::where('user_type', UserType::SALES_EXECUTIVE)->first();
            $execTypeId = $execType ? $execType->id : null;

            $allTypes = array_merge($managerTypes, $execTypeId ? [$execTypeId] : []);

            $assignedExecutives = User::whereIn('user_type_id', $allTypes)->where('status', 1)->get();

            $ids = $targetRepIds;
            // include managers and executives targets in overall totals
            if (!empty($ids)) {
                $teamTargetProgress = $this->calculateTargetProgressForRepIds($ids, $currentYear, $currentMonthNumber, $todayClosed);
                $teamMemberProgress = $this->buildTeamMemberProgress($ids, $currentYear, $currentMonthNumber, $todayClosed);
            } else {
                $teamTargetProgress = $this->calculateTargetProgressForRepIds([], $currentYear, $currentMonthNumber, $todayClosed);
            }
        }
        // Keep an unfiltered copy for dropdowns that should show full list (product summary etc.)
        $assignedExecutivesAll = $assignedExecutives instanceof \Illuminate\Support\Collection ? $assignedExecutives->values() : collect($assignedExecutives);

      $range = $this->resolveDashboardMonthRange($request);

        $currentDate = $range['today'];
        $currentMonth = $range['label'];
        $currentMonthStart = $range['start'];
        $nextMonthStart = $range['next'];
        $previousMonthStart = $range['previous'];

        // Get "Call Not Connected" service id
        $dnpService = Service::where('service', 'Call Not Connected')->first();
        $dnpServiceId = $dnpService ? $dnpService->id : null;

        // Start with leads instead of clients to get all leads
        $leadQuery = Lead::with(['client', 'representative', 'rideSegments', 'leadFollowups.followedBy']);
        //->whereNotNull('service_ids')
        // ->whereRaw("service_ids::text != '[]'")
        // ->whereHas('rideSegments');

        if ($representatives !== null) {
            $leadQuery->whereIn('representative_user_id', $representatives);
        }

        // Filter non connected calls
        if ($dnpServiceId) {
            $leadQuery->whereRaw("
                replace(trim(both '\"' from service_ids::text), '\\', '') NOT LIKE ?
            ", ['%' . $dnpServiceId . '%']);
        }

        // if ($request->filled('representative_user_id')) {
        //     $leadQuery->where('representative_user_id', $request->representative_user_id);
        // }

        // Previous month leads
        $previousMonthCount = (clone $leadQuery)
    ->where('created_at', '>=', $previousMonthStart)
    ->where('created_at', '<', $currentMonthStart)
    ->count();


        // Current month leads
        $currentMonthCount = (clone $leadQuery)
            ->where('created_at', '>=', $currentMonthStart)
            ->where('created_at', '<', $nextMonthStart)
            ->count();

        // Calculate percentage change
        if ($previousMonthCount == 0) {
            $percentageChange = $currentMonthCount > 0 ? 100 : 0;
        } else {
            $percentageChange = (($currentMonthCount - $previousMonthCount) / $previousMonthCount) * 100;
        }

        // Format as positive or negative
        $percentageChange = round($percentageChange, 1);

        // All leads
        $leads = [
            'leadsCount' => $currentMonthCount,
            'percentageChange' => $percentageChange,
        ];

        $todayFreshLeadCount = (clone $leadQuery)
            ->whereDate('created_at', $currentDate)
            ->count();

        $outreachCompletedToday = 0;
        $outreachPendingCount = 0;
        $outreachTarget = 0;

        try {
            $outreachUserIds = $managerDashboardScope !== null
                ? $managerDashboardScope['ids']
                : [$currentUser->id];
            $outreachQuery = KpiOutreachAssignment::query()
                ->whereIn('user_id', $outreachUserIds);

            $outreachCompletedToday = (clone $outreachQuery)
                ->where('status', 'completed')
                ->whereDate('completed_at', $currentDate)
                ->count();

            $outreachPendingCount = (clone $outreachQuery)
                ->where('status', 'pending')
                ->count();

            $outreachService = app(\App\Services\Kpi\KpiOutreachService::class);
            $outreachTarget = User::whereIn('id', $outreachUserIds)->get()
                ->sum(fn (User $member) => $outreachService->dailyTarget($member));
        } catch (\Throwable $exception) {
            // The dashboard remains usable while an older environment is pending KPI migrations.
        }

        // Get upcoming followups
        $services = Service::where('status', 1)->get();

        // Base query — filter by representative
        $followUpQuery = LeadFollowup::with(['enquiry', 'enquiry.representative', 'enquiry.client']);
        if ($representatives !== null) {
            $followUpQuery->whereHas('enquiry', function ($q) use ($representatives) {
                $q->whereIn('representative_user_id', $representatives);
            });
        }

        // ── STEP 1: Get candidate lead IDs (today + missed) in 2 queries ──────
        $todayLeadIds = (clone $followUpQuery)
    ->where(function ($query) use ($currentDate) {
        $query->whereDate('next_followup_date', '=', $currentDate)
            ->orWhere(function ($query) {
                $query->whereNull('next_followup_date')
                    ->where('status', LeadFollowup::STATUS_ACTIVE);
            });
    })
    ->whereNotIn('status', LeadFollowup::TODAY_FOLLOWUP_HIDDEN_STATUSES)
    ->pluck('lead_id')
    ->unique();

        $missedLeadIds = (clone $followUpQuery)
            ->whereDate('next_followup_date', '<', $currentDate)
            ->whereIn('status', LeadFollowup::TODAY_FOLLOWUP_MISSED_OPEN_STATUSES)
            ->pluck('lead_id')
            ->unique();

        $allLeadIds = $todayLeadIds->merge($missedLeadIds)->unique()->values();

        // ── STEP 2: Bulk fetch absolute latest followup per lead (ONE query) ───
        // Use a subquery to get max created_at per lead, then join back
        $latestFollowups = collect();
        if ($allLeadIds->isNotEmpty()) {
            // Get all followups for these leads, ordered so we can pick latest per lead
            $allFollowupsForLeads = LeadFollowup::with(['enquiry', 'enquiry.representative', 'enquiry.client'])
                ->whereIn('lead_id', $allLeadIds)
                ->orderByDesc('created_at')
                ->orderByDesc('next_followup_date')
                ->get()
                ->groupBy('lead_id')
                ->map(fn($group) => $group->first()); // first = latest due to ordering

            // Apply same rules as UpcomingFollowUpController
            foreach ($allFollowupsForLeads as $leadId => $latest) {
                if (LeadFollowup::hiddenFromTodayFollowups($latest->status)) continue;
                if (!$latest->next_followup_date) {
                    if ((int) $latest->status === LeadFollowup::STATUS_ACTIVE) {
                        $latest->is_missed = false;
                        $latestFollowups->push($latest);
                    }

                    continue;
                }

                $latestDate = $latest->next_followup_date->toDateString();
                if ($latestDate === $currentDate) {
                    $latest->is_missed = false;
                    $latestFollowups->push($latest);
                } elseif ($latestDate < $currentDate && in_array($latest->status, LeadFollowup::TODAY_FOLLOWUP_MISSED_OPEN_STATUSES)) {
                    $latest->is_missed = true;
                    $latestFollowups->push($latest);
                }
                // Future date → skip
            }
        }

        // ── STEP 3: Sort — today first (asc), missed after (desc) ────────────
        $notMissed = $latestFollowups->filter(fn($f) => !$f->is_missed)
            ->sortBy(fn($f) => $f->next_followup_date?->timestamp ?? PHP_INT_MAX);
        $missed = $latestFollowups->filter(fn($f) => $f->is_missed)
            ->sortByDesc(fn($f) => $f->next_followup_date?->timestamp ?? PHP_INT_MIN);

        $allSorted = $notMissed->values()->merge($missed->values());

        // Count = full total (what we send in WhatsApp and show in count box)
        $todayFollowUpsCount = $allSorted->count();

        // Table = top 5 only
        $todayFollowUps = $allSorted->take(5)->values();

        // Build the dropdown list for today's follow-ups.
        // Requirement: show the related sales executives in the dropdown, and if a sales executive
        // has no follow-ups today still show them in the dropdown (so the dropdown is never empty).
        try {
            $todayRepIds = $todayFollowUps->map(function ($f) {
                // representative may be eager-loaded or stored on enquiry
                return $f->enquiry->representative->id ?? $f->enquiry->representative_user_id ?? null;
            })->filter()->unique()->values()->toArray();

            // Make a union: include those who have follow-ups today PLUS all assigned executives.
            // This ensures the dropdown contains all assigned executives even if they have no data today.
            if ($assignedExecutives instanceof \Illuminate\Support\Collection && $assignedExecutives->count() > 0) {
                // Representatives who have follow-ups today (may be subset)
                $withFollowups = $assignedExecutives->filter(function ($u) use ($todayRepIds) {
                    return in_array($u->id, $todayRepIds);
                })->values();

                // Merge with full assigned list to ensure everyone appears; then unique by id and reindex
                $assignedExecutivesToday = $assignedExecutives->merge($withFollowups)->unique('id')->values();
            } else {
                // Fallback to the unfiltered master list (could be empty collection)
                $assignedExecutivesToday = $assignedExecutives instanceof \Illuminate\Support\Collection ? $assignedExecutives->values() : collect();
            }
        } catch (\Throwable $e) {
            // if anything goes wrong, fall back to the unfiltered master list
            $assignedExecutivesToday = $assignedExecutives instanceof \Illuminate\Support\Collection ? $assignedExecutives->values() : collect();
        }

        $dnpLeads = $this->dashboardDnpLeads($dnpServiceId, $representatives, $range);
        $nextWeekDnpLeads = $dnpLeads->take(7);
        $productSummary = $this->dashboardProductSummary($representatives, $range);

        if ($currentUser->userType && in_array($currentUser->userType->user_type, [UserType::SALES_EXECUTIVE, UserType::SALES_MANAGER, UserType::SENIOR_SALES_MANAGER])) {
            $currentUser->forceFill(['last_login' => now()])->save();
        }

        $popupData = app(LeadAllocationService::class)->getPopupData($currentUser, now());
        $salesPresenceRows = app(SalespersonPresenceService::class)->rowsForDashboard($currentUser);
        if ($managerDashboardScope !== null) {
            $salesPresenceRows = $salesPresenceRows
                ->whereIn('user_id', $managerDashboardScope['ids'])->values();
        }
        $canViewAllSalesPresence = ($currentUser->authorizationRole() ?? null) === UserType::SUPER_ADMIN;

        $dailyUpdate = null;
        $managerUpdates = collect();
        $manager = null;

        if ($currentUser->userType && in_array($currentUser->userType->user_type, [UserType::SALES_EXECUTIVE])) {
            $dailyUpdate = SalesDailyUpdate::where('user_id', $currentUser->id)
                ->whereDate('update_date', Carbon::today())
                ->first();

            $manager = $currentUser->assignedManagers()->first();
        }

        if ($currentUser->userType && in_array($currentUser->userType->user_type, [UserType::SALES_MANAGER, UserType::SENIOR_SALES_MANAGER])) {
            $managerUpdates = SalesDailyUpdate::with('user')
                ->whereIn('user_id', $managerDashboardScope['ids'])
                ->whereDate('update_date', Carbon::today())
                ->where('manager_id', $currentUser->id)
                ->orderByDesc('created_at')
                ->get();
        }

        return view('admin.pages.dashboards.sales-dashboard', compact('managerDashboardScope', 'currentMonth', 'leads', 'todayFollowUps', 'todayFollowUpsCount', 'services', 'dnpLeads', 'nextWeekDnpLeads', 'productSummary', 'currentMonthTarget', 'targetProgress', 'assignedExecutives', 'teamTargetProgress', 'teamMemberProgress', 'assignedExecutivesAll', 'assignedExecutivesToday', 'popupData', 'salesPresenceRows', 'canViewAllSalesPresence', 'dailyUpdate', 'managerUpdates', 'manager', 'todayFreshLeadCount', 'outreachCompletedToday', 'outreachPendingCount', 'outreachTarget'));
    }

    public function acceptPopup(Request $request)
    {
        $user = auth()->user();
        if (!$user) {
            abort(403);
        }

        app(LeadAllocationService::class)->acceptPopup($user);

        return redirect()->route('admin.sales-dashboard')->with('success', 'Availability updated.');
    }

    public function declinePopup(Request $request)
    {
        $user = auth()->user();
        if (!$user) {
            abort(403);
        }

        app(LeadAllocationService::class)->declinePopup($user);

        return redirect()->route('admin.sales-dashboard')->with('success', 'Availability updated.');
    }

    public function storeDailyUpdate(Request $request)
    {
        $user = auth()->user();
        if (!$user) {
            abort(403);
        }

        $request->validate([
            'task_summary' => 'required|string|max:2000',
            'work_hours' => 'required|numeric|min:0|max:24',
        ]);

        $manager = $user->assignedManagers()->first();

        SalesDailyUpdate::updateOrCreate(
            [
                'user_id' => $user->id,
                'update_date' => Carbon::today()->toDateString(),
            ],
            [
                'manager_id' => $manager?->id,
                'task_summary' => $request->input('task_summary'),
                'work_hours' => round((float) $request->input('work_hours'), 2),
                'status' => 'submitted',
            ]
        );

        return redirect()->route('admin.sales-dashboard')->with('success', 'Your daily update has been sent to your manager.');
    }

    /**
     * AJAX: Return product x status summary filtered by representative / team
     * - if `user_id` provided: return data for that user (manager or executive) according to authorization rules
     * - if no `user_id`: for managers return team (assigned executives + manager), for admins return overall (all execs), for execs return themselves
     */
    public function getProductSummaryData(Request $request)
    {
        $currentUser = auth()->user();

            if (!$currentUser) {
                return response()->json([
                    'error' => 'Unauthorized'
                ], 403);
            }

            $repIds = $this->resolveDashboardRequestRepIds(
                $request,
                $currentUser
            );

            if ($repIds === null) {
                return response()->json([
                    'error' => 'Not found'
                ], 404);
            }

            if ($repIds === false) {
                return response()->json([
                    'error' => 'Unauthorized'
                ], 403);
            }

        $leadRepIds = $this->dashboardLeadRepIds($request, $currentUser, $repIds);

        return response()->json(['data' => $this->dashboardProductSummary(
            $leadRepIds,
            $this->resolveDashboardMonthRange($request)
        )]);
    }

    /**
     * AJAX: Return today's follow-ups (including missed) filtered by representative/team.
     * Accepts optional `user_id` query param. Authorization mirrors target-progress rules.
     */
    public function getSalesDashboardOverviewData(Request $request)
    {
        $currentUser = auth()->user();
        if (!$currentUser) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $repIds = $this->resolveDashboardRequestRepIds(
        $request,
        $currentUser
        );
        if ($repIds === null) {
            return response()->json(['error' => 'Not found'], 404);
        }
        if ($repIds === false) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $range = $this->resolveDashboardMonthRange($request);

        $currentDate = $range['today'];
        $currentMonthStart = $range['start'];
        $nextMonthStart = $range['next'];
        $previousMonthStart = $range['previous'];
        $targetPeriod = $this->resolveTargetPeriod($request);
        $todayClosed = $this->resolveTodayClosed($request);

        $leadRepIds = $this->dashboardLeadRepIds($request, $currentUser, $repIds);
        $leadQuery = Lead::query()->when($leadRepIds !== null, fn ($query) =>
            $query->whereIn('representative_user_id', $leadRepIds)
        );

       $dnpService = Service::where('service', 'Call Not Connected')->first();
        $dnpServiceId = $dnpService ? $dnpService->id : null;

        if ($dnpServiceId) {
            $leadQuery->whereRaw("
                replace(trim(both '\"' from service_ids::text), '\\', '')
                NOT LIKE ?
            ", ['%' . $dnpServiceId . '%']);
        }

        $previousMonthCount = (clone $leadQuery)
            ->where('created_at', '>=', $previousMonthStart)
            ->where('created_at', '<', $currentMonthStart)
            ->count();

        $currentMonthCount = (clone $leadQuery)
            ->where('created_at', '>=', $currentMonthStart)
            ->where('created_at', '<', $nextMonthStart)
            ->count();

        $percentageChange = $previousMonthCount == 0
            ? ($currentMonthCount > 0 ? 100 : 0)
            : (($currentMonthCount - $previousMonthCount) / $previousMonthCount) * 100;

        $followUpQuery = LeadFollowup::with(['enquiry', 'enquiry.representative', 'enquiry.client']);
        if ($leadRepIds !== null) {
            $followUpQuery->whereHas('enquiry', function ($q) use ($leadRepIds) {
                $q->whereIn('representative_user_id', $leadRepIds);
            });
        }

       $todayLeadIds = (clone $followUpQuery)
    ->where(function ($query) use ($currentDate) {
        $query->whereDate('next_followup_date', '=', $currentDate)
            ->orWhere(function ($query) {
                $query->whereNull('next_followup_date')
                    ->where('status', LeadFollowup::STATUS_ACTIVE);
            });
    })
    ->whereNotIn('status', LeadFollowup::TODAY_FOLLOWUP_HIDDEN_STATUSES)
    ->pluck('lead_id')
    ->unique();

        $missedLeadIds = (clone $followUpQuery)
            ->whereDate('next_followup_date', '<', $currentDate)
            ->whereIn('status', LeadFollowup::TODAY_FOLLOWUP_MISSED_OPEN_STATUSES)
            ->pluck('lead_id')
            ->unique();

        $allLeadIds = $todayLeadIds->merge($missedLeadIds)->unique()->values();
        $latestFollowups = collect();
        if ($allLeadIds->isNotEmpty()) {
            $allFollowupsForLeads = LeadFollowup::with(['enquiry', 'enquiry.representative', 'enquiry.client'])
                ->whereIn('lead_id', $allLeadIds)
                ->orderByDesc('created_at')
                ->orderByDesc('next_followup_date')
                ->get()
                ->groupBy('lead_id')
                ->map(fn($group) => $group->first());

            foreach ($allFollowupsForLeads as $latest) {
                if (LeadFollowup::hiddenFromTodayFollowups($latest->status)) continue;
                if (!$latest->next_followup_date) {
                    if ((int) $latest->status === LeadFollowup::STATUS_ACTIVE) {
                        $latest->is_missed = false;
                        $latestFollowups->push($latest);
                    }

                    continue;
                }

                $latestDate = $latest->next_followup_date->toDateString();
                if ($latestDate === $currentDate) {
                    $latest->is_missed = false;
                    $latestFollowups->push($latest);
                } elseif ($latestDate < $currentDate && in_array($latest->status, LeadFollowup::TODAY_FOLLOWUP_MISSED_OPEN_STATUSES)) {
                    $latest->is_missed = true;
                    $latestFollowups->push($latest);
                }
            }
        }

        $notMissed = $latestFollowups->filter(fn($f) => !$f->is_missed)->sortBy(fn($f) => $f->next_followup_date?->timestamp ?? PHP_INT_MAX);
        $missed = $latestFollowups->filter(fn($f) => $f->is_missed)->sortByDesc(fn($f) => $f->next_followup_date?->timestamp ?? PHP_INT_MIN);
        $allSorted = $notMissed->values()->merge($missed->values());

        $todayFollowUpsCount = $allSorted->count();
        $todayFollowUps = $allSorted->take(5)->values();

        $dnpLeads = $this->dashboardDnpLeads($dnpServiceId, $leadRepIds, $range);
        $nextWeekDnpLeads = $dnpLeads->take(7);

        $targetProgress = $this->calculateTargetProgressForRepIds(
            $repIds,
            $targetPeriod['year'],
            $targetPeriod['month'],
            $todayClosed
        );
        $targetMonthName = $targetProgress['month_name'];
        $targetMonthYear = $targetProgress['year'];
        $teamMemberProgress = $this->buildTeamMemberProgress(
            $repIds,
            $targetPeriod['year'],
            $targetPeriod['month'],
            $todayClosed
        );

        $productSummary = $this->dashboardProductSummary($leadRepIds, $range);

        $tableProductNames = app(\App\Services\LeadTableProducts::class)->forLeads(
            $todayFollowUps->pluck('enquiry')->merge($nextWeekDnpLeads)
        );
        $todayRows = [];
        foreach ($todayFollowUps as $row) {
            $enq = $row->enquiry;
            $serviceNames = $enq->service_names ?? [];
            $serviceText = is_array($serviceNames) ? implode(', ', $serviceNames) : ($serviceNames ?: 'N/A');
            $todayRows[] = [
                'sno' => count($todayRows) + 1,
                'client_name' => $enq->client->name ?? 'N/A',
                'contact_number' => $enq->client->contact_number ?? 'N/A',
                'representative_name' => $enq->representative->name ?? '--',
                'service_text' => $serviceText,
                'product_text' => ($tableProductNames[$enq->id] ?? '') ?: 'N/A',
                'next_followup' => $row->next_followup_date ? $row->next_followup_date->format('d M, H:i') : '--',
                'compact_time' => $row->next_followup_date?->format('h:i A') ?? 'Unscheduled',
                'is_missed' => (bool) $row->is_missed,
                'followup_route' => route('admin.leads.follow-up.create', $enq->id ?? 0),
            ];
        }

        $dnpRows = [];
        foreach ($nextWeekDnpLeads as $index => $lead) {
            $serviceNames = $lead->service_names ?? [];
            $serviceText = is_array($serviceNames) ? implode(', ', $serviceNames) : ($serviceNames ?: 'N/A');
            $dnpRows[] = [
                'sno' => $index + 1,
                'name' => $lead->client->name ?? 'N/A',
                'number' => $lead->client->contact_number ?? 'N/A',
                'service_text' => $serviceText,
                'product_text' => ($tableProductNames[$lead->id] ?? '') ?: 'N/A',
                'last_followup' => $lead->updated_at ? $lead->updated_at->format('d M, H:i') : '--',
                'representative_name' => $lead->representative->name ?? 'N/A',
                'view_route' => $lead->client ? route('admin.clients.view', $lead->client->id) : null,
                'edit_route' => $lead->client ? route('admin.clients.edit', $lead->client->id) : null,
            ];
        }

        return response()->json([
            'data' => [
                'leads_count' => $currentMonthCount,
                'fresh_leads_count' => (clone $leadQuery)->whereDate('created_at', $currentDate)->count(),
                'percentage_change' => round($percentageChange, 1),
                'today_followups_count' => $todayFollowUpsCount,
                'dnp_count' => count($dnpLeads),
                'target_progress' => $targetProgress,
                'target_month_name' => $targetMonthName,
                'target_month_year' => $targetMonthYear,
                'team_member_progress' => $teamMemberProgress,
                'product_summary' => $productSummary,
                'today_followups' => $todayRows,
                'dnp_leads' => $dnpRows,
            ]
        ]);
    }

    public function getTodayFollowUpsData(Request $request)
    {
       $currentUser = auth()->user();

            if (!$currentUser) {
                return response()->json([
                    'error' => 'Unauthorized'
                ], 403);
            }

            $repIds = $this->resolveDashboardRequestRepIds(
                $request,
                $currentUser
            );

            if ($repIds === null) {
                return response()->json([
                    'error' => 'Not found'
                ], 404);
            }

            if ($repIds === false) {
                return response()->json([
                    'error' => 'Unauthorized'
                ], 403);
            }

        $currentDate = Carbon::now()->toDateString();

        // Base follow-up query
        $leadRepIds = $this->dashboardLeadRepIds($request, $currentUser, $repIds);
        $followUpQuery = LeadFollowup::with(['enquiry', 'enquiry.client', 'enquiry.representative']);
        if ($leadRepIds !== null) {
            $followUpQuery->whereHas('enquiry', function ($q) use ($leadRepIds) {
                $q->whereIn('representative_user_id', $leadRepIds);
            });
        }

        // ── Bulk fetch: get candidate lead IDs ───────────────────────────────
       $todayLeadIds = (clone $followUpQuery)
    ->where(function ($query) use ($currentDate) {
        $query->whereDate('next_followup_date', '=', $currentDate)
            ->orWhere(function ($query) {
                $query->whereNull('next_followup_date')
                    ->where('status', LeadFollowup::STATUS_ACTIVE);
            });
    })
    ->whereNotIn('status', LeadFollowup::TODAY_FOLLOWUP_HIDDEN_STATUSES)
    ->pluck('lead_id')
    ->unique();

        $missedLeadIds = (clone $followUpQuery)
            ->whereDate('next_followup_date', '<', $currentDate)
            ->whereIn('status', LeadFollowup::TODAY_FOLLOWUP_MISSED_OPEN_STATUSES)
            ->pluck('lead_id')->unique();

        $allLeadIds = $todayLeadIds->merge($missedLeadIds)->unique()->values();

        $result = collect();
        if ($allLeadIds->isNotEmpty()) {
            // ONE bulk query — get latest followup per lead
            $allFollowupsForLeads = LeadFollowup::with(['enquiry', 'enquiry.client', 'enquiry.representative'])
                ->whereIn('lead_id', $allLeadIds)
                ->orderByDesc('created_at')
                ->orderByDesc('next_followup_date')
                ->get()
                ->groupBy('lead_id')
                ->map(fn($group) => $group->first());

            $latestPerLead = collect();
            foreach ($allFollowupsForLeads as $leadId => $latest) {
                if (LeadFollowup::hiddenFromTodayFollowups($latest->status)) continue;
                if (!$latest->next_followup_date) {
                    if ((int) $latest->status === LeadFollowup::STATUS_ACTIVE) {
                        $latest->is_missed = false;
                        $latestPerLead->push($latest);
                    }

                    continue;
                }
                $latestDate = $latest->next_followup_date->toDateString();
                if ($latestDate === $currentDate) {
                    $latest->is_missed = false;
                    $latestPerLead->push($latest);
                } elseif ($latestDate < $currentDate && in_array($latest->status, LeadFollowup::TODAY_FOLLOWUP_MISSED_OPEN_STATUSES)) {
                    $latest->is_missed = true;
                    $latestPerLead->push($latest);
                }
            }

            $notMissed = $latestPerLead->filter(fn($f) => !$f->is_missed)
                ->sortBy(fn($f) => $f->next_followup_date?->timestamp ?? PHP_INT_MAX);
            $missed = $latestPerLead->filter(fn($f) => $f->is_missed)
                ->sortByDesc(fn($f) => $f->next_followup_date?->timestamp ?? PHP_INT_MIN);

            $result = $notMissed->values()->merge($missed->values())->take(5)->values();
        }

        // Build response array
        $tableProductNames = app(\App\Services\LeadTableProducts::class)->forRelatedLeads($result, 'enquiry');
        $data = [];
        foreach ($result as $intKey => $obj) {
            $enq = $obj->enquiry;
            $serviceNames = $enq->service_names ?? [];
            $serviceText = is_array($serviceNames) ? implode(', ', $serviceNames) : ($serviceNames ?: 'N/A');
            $data[] = [
                'sno' => $intKey + 1,
                'enquiry_id' => $enq->id ?? null,
                'lead_id' => $obj->lead_id ?? null,
                'client_name' => $enq->client->name ?? 'N/A',
                'contact_number' => $enq->client->contact_number ?? 'N/A',
                'representative_name' => $enq->representative->name ?? '--',
                'service_text' => $serviceText,
                'product_text' => ($tableProductNames[$enq->id] ?? '') ?: 'N/A',
                'next_followup' => $obj->next_followup_date ? $obj->next_followup_date->format('d M, H:i') : '--',
                'followup_route' => route('admin.leads.follow-up.create', $enq->id ?? 0),
            ];
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Get status text based on status code
     */
    private function getStatusText($status): string
    {
        switch ((int) $status) {
            case 0:
            case 1:
            case 6:
                return 'Active';
            case 2:
            case 9:
                return 'Cancelled';
            case 3:
            case 4:
            case 5:
            case 7:
            case 8:
                return 'Confirmed/Complete';
            default:
                return 'Active'; // Default to Active for unknown statuses
        }
    }

    /**
     * Check whether any follow-up for the given lead has an approved payment
     * (payment_status == 1) in its payment audit trail.
     */
    private function leadHasApprovedPayment($lead): bool
    {
        if (empty($lead->leadFollowups)) return false;

        foreach ($lead->leadFollowups as $followup) {
            if (empty($followup->paymentAuditTrail)) continue;
            foreach ($followup->paymentAuditTrail as $audit) {
                if ((int) ($audit->payment_status ?? 0) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Determine effective status text for a lead.
     * If any follow-up has an approved payment, classify as Confirmed/Complete.
     * Otherwise, fall back to latest follow-up status mapping.
     */
    private function getEffectiveStatusFromLead($lead, $latestFollowup = null): string
    {
        if ($this->leadHasApprovedPayment($lead)) {
            return 'Confirmed/Complete';
        }

        return $this->getStatusText($latestFollowup ? $latestFollowup->status : 6);
    }

    private function getServicesFromFollowup($followup)
    {
        if (!$followup || !$followup->service_ids) {
            return [];
        }

        $serviceIds = is_array($followup->service_ids)
            ? $followup->service_ids
            : json_decode($followup->service_ids, true);

        return $serviceIds ? Service::whereIn('id', $serviceIds)->pluck('service')->toArray() : [];
    }

    private function getProductsFromFollowup($followup)
    {
        if (!$followup) {
            return [];
        }

        // First, try to get product ids directly from the enquiry (lead) if available
        $enquiry = $followup->enquiry ?? null;
        if ($enquiry) {
            // Lead model provides product_ids_array accessor
            $productIds = $enquiry->product_ids_array ?? [];
            if (is_string($productIds)) {
                $productIds = json_decode($productIds, true) ?: [];
            }
            $productIds = is_array($productIds) ? array_values(array_unique($productIds)) : [];
            if (!empty($productIds)) {
                return Product::whereIn('id', $productIds)->pluck('product')->toArray();
            }
        }

        // Fallback: if lead has no product_ids, map services -> product_ids
        $serviceIds = [];
        if (!empty($followup->service_ids)) {
            $serviceIds = is_array($followup->service_ids) ? $followup->service_ids : (json_decode($followup->service_ids, true) ?: []);
        }

        if (empty($serviceIds)) {
            return [];
        }

        $services = Service::whereIn('id', $serviceIds)->get();
        $productIds = [];
        foreach ($services as $s) {
            $pids = $s->product_ids ?? [];
            $pids = is_array($pids) ? $pids : (json_decode($pids, true) ?: []);
            foreach ($pids as $pid) {
                if ($pid) $productIds[] = $pid;
            }
        }

        $productIds = array_values(array_unique($productIds));
        if (empty($productIds)) {
            return [];
        }

        return Product::whereIn('id', $productIds)->pluck('product')->toArray();
    }

    private function getEmptyStatusArray()
    {
        return [
            'Active' => 0,
            'Cancelled' => 0,
            'Confirmed/Complete' => 0,
        ];
    }

    private function dashboardProductSummary(?array $repIds, array $range): array
    {
        $followups = LeadFollowup::with('enquiry:id,product_ids')
            ->whereBetween('status', [LeadFollowup::STATUS_INITIATED, LeadFollowup::STATUS_REJECTED])
            ->when($repIds !== null, fn ($query) => $query->whereHas('enquiry', function ($lead) use ($repIds) {
                $lead->whereIn('representative_user_id', $repIds);
            }))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        // Keep the legacy service-date qualification and response key.
        $byServiceDate = (clone $followups)->whereHas('enquiry.rideSegments', function ($ride) use ($range) {
            $ride->where('from_date', '>=', $range['start'])
                ->where('to_date', '<=', $range['end']);
        })->get()->unique('lead_id');

        $byCreatedDate = $followups->whereHas('enquiry', function ($lead) use ($range) {
            $lead->where('created_at', '>=', $range['start'])
                ->where('created_at', '<', $range['next']);
        })->get()->unique('lead_id');

        $resolver = app(EffectivePaymentStatusResolver::class);
        $paymentLeadIds = $byCreatedDate->filter(fn ($row) =>
            in_array((int) $row->status, EffectivePaymentStatusResolver::PAYMENT_STATUSES, true)
        )->pluck('lead_id');

        $effective = [];
        foreach (array_keys($resolver->affectedAmong($paymentLeadIds)) as $leadId) {
            $effective[$leadId] = $resolver->effectivePaymentCode($leadId);
        }

        $productNames = [];
        return [
            'dataByProductDate' => $this->buildProductSummaryFromFollowups($byServiceDate, $productNames),
            'dataByCreatedDate' => $this->buildProductSummaryFromFollowups($byCreatedDate, $productNames, $effective),
        ];
    }

    private function buildProductSummaryFromFollowups($followups, array &$productNames, ?array $effective = null): array
    {
        $data = [];
        foreach ($followups as $followup) {
            if (!$followup->enquiry) {
                continue;
            }

            $leadId = (string) $followup->lead_id;
            if (!array_key_exists($leadId, $productNames)) {
                $productIds = $followup->enquiry->product_ids;
                $products = [];
                if (!empty($productIds)) {
                    $ids = is_string($productIds) ? json_decode($productIds, true) : $productIds;
                    $products = Product::whereIn('id', is_array($ids) ? $ids : [$productIds])
                        ->pluck('product')->toArray();
                }
                $productNames[$leadId] = $products ? implode(', ', $products) : 'NO REQUIREMENT';
            }

            $name = $productNames[$leadId];
            if ($effective !== null && in_array(strtolower(trim($name)), ['', 'empty', 'no requirement'], true)) {
                continue;
            }

            $status = $effective[$leadId] ?? (int) $followup->status;
            $bucket = match ($status) {
                LeadFollowup::STATUS_INITIATED, LeadFollowup::STATUS_ACTIVE, LeadFollowup::STATUS_PENDING => 'Active',
                LeadFollowup::STATUS_CANCELLED, LeadFollowup::STATUS_REJECTED => 'Cancelled',
                LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                LeadFollowup::STATUS_RIDE_COMPLETED, LeadFollowup::STATUS_RESCHEDULED, LeadFollowup::STATUS_APPROVED => 'Confirmed/Complete',
                default => 'Other',
            };
            $data[$name] ??= ['Active' => 0, 'Cancelled' => 0, 'Confirmed/Complete' => 0, 'Other' => 0, 'Total' => 0];
            $data[$name][$bucket]++;
            $data[$name]['Total']++;
        }

        return $data;
    }

    /**
     * AJAX: Return target progress for a team or a single sales executive.
     * - if `user_id` is provided: return that executive's progress (admins can query anyone; managers only for assigned execs)
     * - without a user_id: use the selected manager scope or the existing oversight targets
     */
  public function getTargetProgressData(Request $request)
{
    $currentUser = auth()->user();

    if (!$currentUser) {
        return response()->json([
            'error' => 'Unauthorized'
        ], 403);
    }

    $repIds = $this->resolveDashboardRequestRepIds(
        $request,
        $currentUser
    );

    if ($repIds === null) {
        return response()->json([
            'error' => 'Not found'
        ], 404);
    }

    if ($repIds === false) {
        return response()->json([
            'error' => 'Unauthorized'
        ], 403);
    }

    $targetPeriod = $this->resolveTargetPeriod($request);
    $todayClosed = $this->resolveTodayClosed($request);

    $result = $this->calculateTargetProgressForRepIds(
        $repIds,
        $targetPeriod['year'],
        $targetPeriod['month'],
        $todayClosed
    );

    return response()->json([
        'data' => $result,
        'team_member_progress' =>
            $this->buildTeamMemberProgress(
                $repIds,
                $targetPeriod['year'],
                $targetPeriod['month'],
                $todayClosed
            ),
    ]);
}

}

