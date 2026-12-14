<?php

namespace App\Services\Owner;

use App\Models\AttendanceRecord;
use App\Models\User;
use App\Models\UserType;
use App\Services\Attendance\AttendanceSummaryService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Owner Dashboard attendance (T-057): monthly donut and detail popup.
 *
 * Read-only. Adds no attendance rule of its own; the calculation is the
 * shared AttendanceSummaryService (also used by the HR Dashboard):
 * - Present, Absent and Attendance % per employee come from the KPI
 *   attendance resolver (SalesAttendanceKpiResolver) for the same period:
 *   only the employee's scheduled working dates (AttendanceCalendarService:
 *   weekly-off schedule, holidays, personal non-working days, approved swaps)
 *   count; P and MIS are present, A is absent; % = present ÷ (present +
 *   absent). Punches on non-working dates are shown as "worked on off day"
 *   and never enter the percentage.
 * - Effective records only (AttendanceRecord's global scope drops voided
 *   corrections). The table holds one row per employee and date.
 * - Leave, half-day, weekly off (including POW), holiday and other rows are
 *   shown separately and never enter the percentage.
 * - Active employees only (users.status = 1), for every period and filter.
 * - A missing record is never absence. Scheduled dates without a record are
 *   reported as "no record" only where completeness can be confirmed:
 *   active employees enrolled in the punching machine (paycode mapping) with
 *   a joining date, up to the latest available attendance date.
 * - All periods are calendar periods in Asia/Kolkata; future dates are
 *   never included.
 */
class OwnerAttendanceService
{
    public const TIMEZONE = 'Asia/Kolkata';

    public const PERIODS = ['yesterday', 'weekly', 'monthly', 'yearly', 'custom'];

    public const PER_PAGE = 25;

    public const CUSTOM_MAX_DAYS = 731;

    public const DEPARTMENTS = [
        'sales' => 'Sales',
        'operations' => 'Operations',
        'accounts' => 'Accounts',
        'hr' => 'HR',
        'management' => 'Management',
        'other' => 'Other',
    ];

    private AttendanceSummaryService $summary;

    public function __construct(AttendanceSummaryService $summary)
    {
        $this->summary = $summary;
    }
    /** Compact summary for the dashboard card: the current IST calendar month. */
    public function currentMonthCard(?Carbon $now = null): array
    {
        $now = ($now ?: Carbon::now(self::TIMEZONE))->copy()->setTimezone(self::TIMEZONE);
        $period = $this->resolvePeriod(['period' => 'monthly'], $now);

        return $this->report($period, [], false, 1, $now);
    }

    /**
     * Resolve and validate a period request. Throws ValidationException for
     * malformed, future or oversized periods.
     */
    public function resolvePeriod(array $input, ?Carbon $now = null): array
    {
        $now = ($now ?: Carbon::now(self::TIMEZONE))->copy()->setTimezone(self::TIMEZONE);
        $today = $now->copy()->startOfDay();
        $key = (string) ($input['period'] ?? 'monthly');

        if (!in_array($key, self::PERIODS, true)) {
            throw ValidationException::withMessages(['period' => 'Choose Yesterday, Weekly, Monthly, Yearly or Custom.']);
        }

        switch ($key) {
            case 'yesterday':
                $from = $today->copy()->subDay();
                $to = $from->copy();
                $label = 'Yesterday · ' . $from->format('D, d M Y');
                $prev = $next = null;
                break;

            case 'weekly':
                $anchor = $this->parseDate($input['week'] ?? null, 'week') ?? $today->copy();
                $from = $anchor->copy()->startOfWeek(Carbon::MONDAY);
                $to = $from->copy()->addDays(6);
                $this->assertNotFuture($from, $today, 'week');
                $label = $from->format('d M') . ' – ' . $to->format('d M Y');
                $prev = $from->copy()->subWeek()->toDateString();
                $next = $from->copy()->addWeek()->lte($today) ? $from->copy()->addWeek()->toDateString() : null;
                break;

            case 'yearly':
                $year = $input['year'] ?? $today->year;
                if (!preg_match('/^\d{4}$/', (string) $year) || (int) $year < 2000) {
                    throw ValidationException::withMessages(['year' => 'Enter a valid year.']);
                }
                $from = Carbon::create((int) $year, 1, 1, 0, 0, 0, self::TIMEZONE);
                $to = $from->copy()->endOfYear()->startOfDay();
                $this->assertNotFuture($from, $today, 'year');
                $label = (string) $from->year;
                $prev = (string) ($from->year - 1);
                $next = $from->year < $today->year ? (string) ($from->year + 1) : null;
                break;

            case 'custom':
                $from = $this->parseDate($input['from'] ?? null, 'from');
                $to = $this->parseDate($input['to'] ?? null, 'to');
                if (!$from || !$to) {
                    throw ValidationException::withMessages(['from' => 'Choose both From and To dates.']);
                }
                if ($from->gt($to)) {
                    throw ValidationException::withMessages(['to' => 'To date must be on or after From date.']);
                }
                if ($to->gt($today)) {
                    throw ValidationException::withMessages(['to' => 'Future dates are not allowed.']);
                }
                if ($from->diffInDays($to) + 1 > self::CUSTOM_MAX_DAYS) {
                    throw ValidationException::withMessages(['to' => 'Custom range cannot exceed ' . self::CUSTOM_MAX_DAYS . ' days.']);
                }
                $label = $from->format('d M Y') . ' – ' . $to->format('d M Y');
                $prev = $next = null;
                break;

            default: // monthly
                $month = (string) ($input['month'] ?? $today->format('Y-m'));
                if (!preg_match('/^(\d{4})-(\d{2})$/', $month, $m) || (int) $m[2] < 1 || (int) $m[2] > 12 || (int) $m[1] < 2000) {
                    throw ValidationException::withMessages(['month' => 'Enter a valid month (YYYY-MM).']);
                }
                $from = Carbon::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, self::TIMEZONE);
                $to = $from->copy()->endOfMonth()->startOfDay();
                $this->assertNotFuture($from, $today, 'month');
                $label = $from->format('F Y');
                $prev = $from->copy()->subMonthNoOverflow()->format('Y-m');
                $next = $from->copy()->addMonthNoOverflow()->lte($today) ? $from->copy()->addMonthNoOverflow()->format('Y-m') : null;
        }

        // Never include future dates.
        $calendarTo = $to->copy();
        $effectiveTo = $to->copy()->min($today);

        return [
            'key' => $key,
            'label' => $label,
            'from' => $from->toDateString(),
            'to' => $effectiveTo->toDateString(),
            'calendar_to' => $calendarTo->toDateString(),
            'prev' => $prev,
            'next' => $next,
        ];
    }

    /**
     * Attendance report for a resolved period.
     *
     * @param array $filters ['employee' => user id, 'department' => key]
     */
    public function report(array $period, array $filters = [], bool $withEmployees = true, int $page = 1, ?Carbon $now = null): array
    {
        $now = ($now ?: Carbon::now(self::TIMEZONE))->copy()->setTimezone(self::TIMEZONE);
        $result = [
            'period' => $period,
            'state' => 'error',
            'message' => null,
            'summary' => null,
            'latest_available_date' => null,
            'last_import' => null,
            'employees' => null,
            'completeness' => null,
            'filters' => ['employees' => [], 'departments' => []],
            'note' => "Today's attendance is normally received tomorrow.",
        ];

        try {
            $employees = $this->employeeDirectory();
            $result['filters'] = $this->filterOptions($employees);
            $userIds = $this->filteredUserIds($employees, $filters) ?? $employees->keys()->all();

            $latest = $this->latestAvailableDate($userIds);
            $result['latest_available_date'] = $latest;
            $result['last_import'] = $this->lastCompletedImport();

            $rows = $userIds === []
                ? collect()
                : $this->employeeRows($period, $employees->only($userIds), $latest);
            $result['completeness'] = $this->completeness($rows, $latest, $period);

            [$state, $message] = $this->state($period, (int) $rows->sum('recorded'), (int) $rows->sum('not_received'), $latest, $now);
            $result['state'] = $state;
            $result['message'] = $message;

            if ($rows->sum('recorded') > 0) {
                $result['summary'] = $this->totals($rows);
            }

            if ($withEmployees) {
                $result['employees'] = $this->paginateEmployees($rows, $employees, $page);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $result['state'] = 'error';
            $result['message'] = 'Attendance data could not be loaded. Please try again or check the attendance import.';
            $result['summary'] = null;
            $result['employees'] = null;
        }

        return $result;
    }

    public static function percentage(int $present, int $absent): ?float
    {
        return AttendanceSummaryService::percentage($present, $absent);
    }

    /** Rows from the shared, KPI-aligned attendance summary (AttendanceSummaryService). */
    private function employeeRows(array $period, Collection $employees, ?string $latest): Collection
    {
        return $this->summary->employeeRows(
            $employees->keys()->all(),
            Carbon::parse($period['from'], self::TIMEZONE),
            Carbon::parse($period['to'], self::TIMEZONE),
            $latest
        );
    }

    private function completeness(Collection $rows, ?string $latest, array $period): array
    {
        return $this->summary->completeness($rows, $latest, $period['to']);
    }

    private function totals(Collection $rows): array
    {
        return $this->summary->totals($rows);
    }
    private function paginateEmployees(Collection $rows, Collection $employees, int $page): array
    {
        // Employees whose completeness is unconfirmed and who have nothing in
        // the period are reported in the completeness note, not as zero rows.
        $rows = $rows->filter(fn (array $row) => $row['recorded'] > 0 || $row['not_received'] > 0)->values();
        $list = $rows->map(function (array $row) use ($employees) {
            $employee = $employees->get($row['user_id']);

            unset($row['days']);

            return array_merge($row, [
                'name' => $employee['name'] ?? 'Unknown employee',
                'department' => self::DEPARTMENTS[$employee['department'] ?? 'other'],
                'percentage' => self::percentage($row['present'], $row['absent']),
            ]);
        })->sortBy(fn ($row) => mb_strtolower($row['name']) . '|' . $row['user_id'])->values();

        $total = $list->count();
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $lastPage);

        return [
            'rows' => $list->forPage($page, self::PER_PAGE)->values()->all(),
            'totals' => $rows->isEmpty() ? null : $this->totals($rows),
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => $total,
            'last_page' => $lastPage,
        ];
    }

    /**
     * Active employees only (users.status = 1, the CRM active-user rule)
     * who have an effective attendance record or a punching-machine
     * mapping. Read on every request, so status changes apply immediately.
     * Inactive employees never appear, even with historical records.
     */
    private function employeeDirectory(): Collection
    {
        $ids = AttendanceRecord::query()->whereNotNull('user_id')->distinct()->pluck('user_id');
        if (Schema::hasTable('attendance_user_mappings')) {
            $ids = $ids->merge(DB::table('attendance_user_mappings')->distinct()->pluck('user_id'));
        }

        return User::query()->with('userType')
            ->whereIn('id', $ids->map(fn ($id) => (string) $id)->unique()->values())
            ->where('status', 1)
            ->get(['id', 'name', 'user_type_id', 'status'])
            ->mapWithKeys(fn (User $user) => [(string) $user->id => [
                'id' => (string) $user->id,
                'name' => (string) $user->name,
                'department' => $this->department(optional($user->userType)->user_type),
            ]]);
    }

    private function department(?string $role): string
    {
        if ($role === null) return 'other';
        if (in_array($role, UserType::SALES_ROLES, true)) return 'sales';
        if (in_array($role, UserType::OPERATIONS_ROLES, true)) return 'operations';
        if (in_array($role, UserType::ACCOUNTS_ROLES, true)) return 'accounts';
        if ($role === UserType::HR) return 'hr';
        if (in_array($role, array_merge(UserType::ADMIN_ROLES, UserType::OWNER_ROLES), true)) return 'management';

        return 'other';
    }

    private function filterOptions(Collection $employees): array
    {
        return [
            'employees' => $employees->sortBy(fn ($e) => mb_strtolower($e['name']))->values()
                ->map(fn ($e) => ['id' => $e['id'], 'name' => $e['name'], 'department' => $e['department']])
                ->all(),
            'departments' => collect(self::DEPARTMENTS)
                ->filter(fn ($label, $key) => $employees->contains('department', $key))
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
        ];
    }

    /** null = no filter (all active employees); [] = filter matched nobody (e.g. an inactive employee). */
    private function filteredUserIds(Collection $employees, array $filters): ?array
    {
        $employee = $filters['employee'] ?? null;
        $department = $filters['department'] ?? null;

        if ($department !== null && $department !== '' && !array_key_exists($department, self::DEPARTMENTS)) {
            throw ValidationException::withMessages(['department' => 'Unknown department.']);
        }
        if (($employee === null || $employee === '') && ($department === null || $department === '')) {
            return null;
        }

        return $employees
            ->filter(fn ($e) => ($employee === null || $employee === '' || $e['id'] === (string) $employee)
                && ($department === null || $department === '' || $e['department'] === $department))
            ->keys()->values()->all();
    }

    /** Latest effective attendance date for the selected (active) population. */
    private function latestAvailableDate(array $userIds): ?string
    {
        return $this->summary->latestAvailableDate($userIds);
    }
    /** Separate, explicit import metadata: never inferred from records. */
    private function lastCompletedImport(): ?array
    {
        if (!Schema::hasTable('attendance_imports')) {
            return null;
        }

        $import = DB::table('attendance_imports')
            ->where('status', 'completed')
            ->whereNotNull('confirmed_at')
            ->orderByDesc('confirmed_at')
            ->first(['confirmed_at', 'from_date', 'to_date']);

        if (!$import) {
            return null;
        }

        return [
            'confirmed_at' => Carbon::parse($import->confirmed_at)->setTimezone(self::TIMEZONE)->format('d M Y, h:i A'),
            'from' => $import->from_date ? Carbon::parse($import->from_date)->toDateString() : null,
            'to' => $import->to_date ? Carbon::parse($import->to_date)->toDateString() : null,
        ];
    }

    /**
     * available       records cover the period up to its last day (or up to
     *                 yesterday, because today's punches arrive tomorrow)
     *                 and no confirmed scheduled day lacks a record
     * partial         records stop before that point, or confirmed
     *                 scheduled days have no record
     * awaiting_import no records in the period and the latest import ends
     *                 before the period
     * no_data         no records in the period although later data exists,
     *                 or no attendance at all
     */
    private function state(array $period, int $recorded, int $notReceived, ?string $latest, Carbon $now): array
    {
        $yesterday = $now->copy()->startOfDay()->subDay()->toDateString();
        $expectedThrough = min($period['to'], $yesterday);
        $through = $latest ? Carbon::parse($latest)->format('d M Y') : null;

        if ($recorded === 0) {
            if ($latest !== null && $latest < $period['from'] && $period['from'] <= $yesterday) {
                return ['awaiting_import', 'Attendance for this period has not been imported yet. Latest available attendance: ' . $through . '.'];
            }
            if ($latest !== null && $period['from'] > $yesterday) {
                return ['awaiting_import', "Today's attendance is normally received tomorrow. Latest available attendance: " . $through . '.'];
            }

            return ['no_data', 'No attendance data for this period.'];
        }

        if ($latest !== null && $latest < $expectedThrough) {
            return ['partial', 'Attendance imported only through ' . $through . '; later days are awaiting import.'];
        }

        if ($notReceived > 0) {
            return ['partial', number_format($notReceived) . ' scheduled employee-day(s) have no attendance record. They are not counted as absent.'];
        }

        return ['available', null];
    }


    private function parseDate($value, string $field): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw ValidationException::withMessages([$field => 'Enter a valid date (YYYY-MM-DD).']);
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value, self::TIMEZONE);
        } catch (Throwable $e) {
            $date = null;
        }

        if (!$date || $date->format('Y-m-d') !== $value || $date->year < 2000) {
            throw ValidationException::withMessages([$field => 'Enter a valid date (YYYY-MM-DD).']);
        }

        return $date->startOfDay();
    }

    private function assertNotFuture(Carbon $start, Carbon $today, string $field): void
    {
        if ($start->gt($today)) {
            throw ValidationException::withMessages([$field => 'Future periods are not allowed.']);
        }
    }
}
