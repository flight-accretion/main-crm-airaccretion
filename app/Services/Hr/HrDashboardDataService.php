<?php

namespace App\Services\Hr;

use App\Models\AttendanceRecord;
use App\Models\OperationCase;
use App\Models\OperationCaseActivity;
use App\Models\User;
use App\Models\UserType;
use App\Services\Attendance\AttendanceSummaryService;
use App\Services\Kpi\KpiDashboardService;
use App\Services\Kpi\KpiDataScopeService;
use App\Services\Kpi\KpiWorkDoneService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

class HrDashboardDataService
{
    public function __construct(
        private KpiDataScopeService $scope,
        private KpiDashboardService $kpi,
        private KpiWorkDoneService $salesWork,
        private AttendanceSummaryService $attendanceSummary
    ) {}

    public function forDashboard(User $actor, Request $request, array $filter): array
    {
        $actor->loadMissing('userType');
        // Owner has the same company-wide, read-only visibility as Super Admin
        // for this dashboard. Mutating HR routes remain guarded separately.
        abort_unless(in_array($actor->userType->user_type ?? '', array_merge(UserType::ADMIN_ROLES, [UserType::HR, UserType::OWNER]), true), 403);
        $from = $filter['from'];
        $to = $filter['to'];
        $staffIds = User::query()->where('status', 1)->pluck('id');
        $attendance = $this->attendance($staffIds->all(), $from, $to);
        $departments = [];

        foreach (['sales', 'operations'] as $department) {
            $users = $this->scope->allowedUsers($actor, $department);
            $pageName = $department . '_page';
            $page = max(1, (int) $request->input($pageName, 1));
            $page = min($page, max(1, (int) ceil($users->count() / 10)));
            $visible = $users->forPage($page, 10)->values();
            $operations = $department === 'operations'
                ? $this->operationsWork($visible->pluck('id')->all(), $from, $to)
                : [];
            $rows = $visible->map(function (User $user) use ($actor, $department, $filter, $attendance, $operations) {
                // Use the same current records as the detail pages on every request.
                $calculated = (function () use ($actor, $user, $department, $filter) {
                    $kpi = $this->kpi->forUser($user, $filter['to'], $filter['from']);
                    $weakest = collect($kpi['metrics'])->sort(function ($a, $b) {
                        return ($a['score'] <=> $b['score']) ?: ($b['weightage'] <=> $a['weightage']);
                    })->first();
                    $score = $kpi['overall_score'];
                    $result = [
                        'score' => $score,
                        'weakest' => $weakest['name'] ?? 'Not configured',
                        'status' => !$kpi['configured'] ? 'Not configured' : ($score >= 4 ? 'On track' : ($score >= 3 ? 'Watch' : 'Below')),
                        'tone' => !$kpi['configured'] ? 'neutral' : ($score >= 4 ? 'green' : ($score >= 3 ? 'amber' : 'red')),
                    ];
                    if ($department === 'sales') {
                        $work = $this->salesWork->dashboard($actor, array_merge($filter, ['user_id' => $user->id]));
                        $result['work'] = [
                            'completed' => $work['lead_history_available'] ? $work['summary']['completed'] : null,
                            'active' => $work['lead_history_available'] ? $work['summary']['active'] : null,
                            'cancelled' => $work['lead_history_available'] ? $work['summary']['cancelled'] : null,
                            'total' => $work['lead_history_available'] ? $work['summary']['total'] : null,
                            'outreach' => $work['summary']['outreach_completed'],
                            'notice' => $work['lead_history_notice'],
                        ];
                    }
                    return $result;
                })();
                return array_merge($calculated, [
                    'user' => $user,
                    'attendance' => $attendance['users'][$user->id] ?? ['label' => 'Not Available', 'tone' => 'neutral'],
                    'work' => $department === 'sales' ? $calculated['work'] : $operations[$user->id],
                ]);
            });
            $departments[$department] = new LengthAwarePaginator($rows, $users->count(), 10, $page, [
                'path' => $request->url(), 'pageName' => $pageName,
                'query' => $request->except($pageName),
            ]);
        }

        return ['attendanceSummary' => $attendance['summary'], 'departmentRows' => $departments];
    }

    /**
     * HR attendance summary (T-057): the shared, KPI-aligned calculation
     * (AttendanceSummaryService), identical to Owner attendance and to the
     * sales_attendance / operations_attendance KPI for the same employees and
     * period. Active employees only. Present / absent count only each
     * employee's scheduled working days; work on an off day is shown
     * separately; a missing record is never absence and is counted only where
     * completeness can be confirmed. Raw records are not changed.
     */
    public function attendance(array $userIds, Carbon $from, Carbon $to): array
    {
        $timezone = AttendanceSummaryService::TIMEZONE;
        $start = Carbon::parse($from->toDateString(), $timezone)->startOfDay();
        $requestedEnd = Carbon::parse($to->toDateString(), $timezone)->startOfDay();
        $end = $requestedEnd->copy()->min(Carbon::now($timezone)->startOfDay()); // never future dates
        $active = $this->attendanceSummary->activeUserIds($userIds);
        $latest = $this->attendanceSummary->latestAvailableDate($active);
        $rows = $start->lte($end)
            ? $this->attendanceSummary->employeeRows($active, $start, $end, $latest)->keyBy('user_id')
            : collect();

        $summary = $this->attendanceSummary->totals($rows) + [
            'staff' => count($active),
            'scheduled' => 0,
            'latest_available_date' => $latest,
            'completeness' => $this->attendanceSummary->completeness($rows, $latest, $end->toDateString()),
        ];
        $summary['scheduled'] = $summary['present'] + $summary['absent'];

        $single = $start->isSameDay($requestedEnd);
        $rawStatus = $single && $rows->isNotEmpty()
            ? AttendanceRecord::query()->whereIn('user_id', $rows->keys()->all())->whereDate('attendance_date', $start->toDateString())
                ->pluck('raw_status', 'user_id')->mapWithKeys(fn ($status, $id) => [(string) $id => $status])
            : collect();

        $users = [];
        foreach ($userIds as $userId) {
            $row = $rows->get((string) $userId);
            if ($single) {
                $category = $row['days'][$start->toDateString()] ?? null;
                $users[$userId] = $this->attendanceLabel($category, $rawStatus->get((string) $userId));
                continue;
            }
            if (!$row || ($row['recorded'] === 0 && $row['not_received'] === 0)) {
                $users[$userId] = ['label' => 'Not Available', 'tone' => 'neutral'];
                continue;
            }
            $label = $row['present'] . ' / ' . ($row['present'] + $row['absent']) . ' days';
            if ($row['off_day_worked'] > 0) $label .= ' · ' . $row['off_day_worked'] . ' off-day';
            if ($row['not_received'] > 0) $label .= ' · ' . $row['not_received'] . ' no record';
            $users[$userId] = ['label' => $label, 'tone' => 'neutral'];
        }

        return ['summary' => $summary, 'users' => $users];
    }
    public function incentiveSummary(Carbon $period): array
    {
        $targets = \App\Models\Target::where('year', $period->year)->where('month', $period->month)
            ->where('status', 'active')->whereHas('salesExecutive', fn ($query) => $query->where('status', 1))->get();
        if ($targets->groupBy('sales_executive_id')->contains(fn ($items) => $items->count() > 1)) {
            return ['amount'=>null, 'configured'=>0, 'earning'=>0, 'error'=>'Resolve duplicate active targets'];
        }
        $targets = $targets->filter(fn ($target) => $target->incentive_enabled);
        $service = app(\App\Services\TargetIncentiveService::class);
        $service->primeTeams($targets->where('incentive_basis', 'team')->pluck('sales_executive_id'));
        $service->primeEligibility($targets);
        $end = $period->isSameMonth(now()) ? now() : $period->copy()->endOfMonth();
        $ledger = $targets->isEmpty() ? collect() : $service->ledgerForPeriod($period->copy()->startOfMonth(), $end);
        $amounts = $targets->map(fn ($target) => $service->calculate($target, $ledger)['incentive']);
        return ['amount'=>round($amounts->sum(), 2), 'configured'=>$targets->count(),
            'earning'=>$amounts->filter(fn ($amount) => $amount > 0)->count(), 'error'=>null];
    }

    /** One day's label, from the same category the KPI-aligned summary counted. */
    private function attendanceLabel(?string $category, ?string $rawStatus): array
    {
        switch ($category) {
            case 'present': return ['label' => 'Present', 'tone' => 'green'];
            case 'absent': return ['label' => 'Absent', 'tone' => 'red'];
            case 'off_day_worked': return ['label' => 'Worked on off day', 'tone' => 'blue'];
            case 'leave': return ['label' => 'On leave', 'tone' => 'amber'];
            case 'half_day': return ['label' => 'Half day', 'tone' => 'amber'];
            case 'holiday': return ['label' => 'Holiday', 'tone' => 'neutral'];
            case 'weekly_off': return ['label' => 'Weekly off', 'tone' => 'neutral'];
            case 'not_received': return ['label' => 'No record', 'tone' => 'neutral'];
            case 'other':
                // Not recognised by the KPI rule: show the actual code, never guess.
                $status = strtoupper(trim((string) $rawStatus));
                return ['label' => ($status !== '' ? $status : 'Blank status') . ' (not counted)', 'tone' => 'neutral'];
            default: return ['label' => 'Not Available', 'tone' => 'neutral'];
        }
    }
    public function operationsWork(array $userIds, Carbon $from, Carbon $to): array
    {
        $completed = OperationCase::query()->whereIn('completed_by', $userIds)
            ->whereBetween('completed_at', [$from, $to])->selectRaw('completed_by, COUNT(DISTINCT lead_id) AS total')
            ->groupBy('completed_by')->pluck('total', 'completed_by');
        $active = OperationCase::query()->whereIn('assigned_to', $userIds)->whereNull('completed_at')
            ->where('status', OperationCase::STATUS_IN_PROGRESS)
            ->whereHas('activities', fn ($query) => $query->whereBetween('created_at', [$from, $to])->whereColumn('user_id', 'operation_cases.assigned_to'))
            ->selectRaw('assigned_to, COUNT(*) AS total')->groupBy('assigned_to')->pluck('total', 'assigned_to');
        $due = OperationCase::query()->whereIn('assigned_to', $userIds)->whereNull('completed_at')
            ->whereIn('status', [OperationCase::STATUS_PENDING, OperationCase::STATUS_IN_PROGRESS]);
        // Cases without a scheduled follow-up are due when opened, not silently omitted.
        $dueDate = 'COALESCE(next_followup_at, opened_at, created_at)';
        $counts = (clone $due)->whereBetween(\Illuminate\Support\Facades\DB::raw($dueDate), [$from, $to])
            ->selectRaw('assigned_to, type, COUNT(*) AS total')->groupBy('assigned_to', 'type')->get()->groupBy('assigned_to');
       
            $completedActions = OperationCaseActivity::query()
                ->whereIn('user_id', $userIds)
                ->whereBetween('created_at', [$from, $to])
                ->where(function ($query) {
                    $query->where(function ($q) {
                        $q->where('action', 'review_completed')
                            ->whereHas('case', function ($case) {
                                $case->where('type', OperationCase::TYPE_REVIEW);
                            });
                    })->orWhere(function ($q) {
                        $q->where('action', 'vendor_followup_completed')
                            ->whereHas('case', function ($case) {
                                $case->where('type', OperationCase::TYPE_VENDOR_FOLLOWUP);
                            });
                    });
                })
                ->selectRaw(
                    'user_id, action, COUNT(DISTINCT operation_case_id) AS total'
                )
                ->groupBy('user_id', 'action')
                ->get()
                ->groupBy('user_id');

        $overdue = (clone $due)->whereRaw($dueDate . ' < ?', [$from])
            ->selectRaw('assigned_to, COUNT(*) AS total')->groupBy('assigned_to')->pluck('total', 'assigned_to');
        $rows = [];
        foreach ($userIds as $id) {
            $types = $counts->get($id, collect());
            $rows[$id] = [
                'completed' => (int) ($completed[$id] ?? 0), 'active' => (int) ($active[$id] ?? 0),
                'outreach' => null, 'pending' => (int) $types->sum('total'),
                'review' => (int) $completedActions->get($id, collect())->where('action', 'review_completed')->sum('total'),
                'vendor' => (int) $completedActions->get($id, collect())->where('action', 'vendor_followup_completed')->sum('total'),
                'overdue' => (int) ($overdue[$id] ?? 0), 'notice' => null,
            ];
        }
        return $rows;
    }
}
