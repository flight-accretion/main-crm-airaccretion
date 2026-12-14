<?php

namespace App\Services\Attendance;

use App\Models\AttendanceRecord;
use App\Models\KpiMetric;
use App\Models\User;
use App\Services\Kpi\SalesAttendanceKpiResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared attendance summary for dashboards (Owner Dashboard, HR Dashboard).
 *
 * Adds no attendance rule of its own:
 * - Present, Absent and Attendance % per employee are the KPI attendance
 *   resolver's own evidence (SalesAttendanceKpiResolver, used by
 *   sales_attendance and operations_attendance) for the same period: only the
 *   employee's scheduled working dates (AttendanceCalendarService) count; P
 *   and MIS are present, A is absent; % = present ÷ (present + absent).
 *   P / MIS on a non-working date is "worked on off day" and never enters %.
 * - Effective records only (AttendanceRecord's global scope drops voided
 *   corrections). One row per employee and date (unique index).
 * - Every other record is placed in exactly one display group (leave,
 *   half-day, weekly off incl. POW, holiday, other), so the groups add up to
 *   "recorded". Codes the KPI rule does not recognise (e.g. PRESENT, ABSENT,
 *   blank) are "other" and are never guessed.
 * - A missing record is never absence. Scheduled dates without a record are
 *   counted as "not_received" only where completeness can be confirmed: the
 *   employee is enrolled in the punching machine (paycode mapping) and has a
 *   joining date; up to the latest available attendance date.
 * - Callers pass active employees only (users.status = 1); this service
 *   additionally ignores any id that is not an active user.
 */
class AttendanceSummaryService
{
    public const TIMEZONE = 'Asia/Kolkata';

    /** Codes the KPI attendance resolver counts (SalesAttendanceKpiResolver). */
    public const KPI_PRESENT = ['P', 'MIS'];
    public const KPI_ABSENT = ['A'];

    /** Display-only groups for rows the KPI rule does not count. */
    private const LEAVE = ['L', 'LEAVE', 'CL', 'SL', 'PL', 'EL', 'ML', 'LOP'];
    private const HALF_DAY = ['HD', 'HALF DAY', 'HALF-DAY'];
    private const HOLIDAY = ['H', 'HLD', 'HOLIDAY'];
    private const WEEKLY_OFF = ['WO', 'W/O', 'OFF', 'POW'];

    public const COUNT_KEYS = ['present', 'absent', 'leave', 'half_day', 'weekly_off', 'holiday', 'off_day_worked', 'other', 'not_received'];

    private SalesAttendanceKpiResolver $kpiAttendance;

    private AttendanceCalendarService $calendar;

    public function __construct(SalesAttendanceKpiResolver $kpiAttendance, AttendanceCalendarService $calendar)
    {
        $this->kpiAttendance = $kpiAttendance;
        $this->calendar = $calendar;
    }

    /**
     * Display group for a record the KPI rule does not count (leave,
     * half-day, holiday, weekly off or other).
     */
    public static function displayCategory(?string $rawStatus): string
    {
        $status = strtoupper(trim((string) $rawStatus));

        if (in_array($status, self::LEAVE, true)) return 'leave';
        if (in_array($status, self::HALF_DAY, true)) return 'half_day';
        if (in_array($status, self::HOLIDAY, true)) return 'holiday';
        if (in_array($status, self::weeklyOffCodes(), true)) return 'weekly_off';

        return 'other';
    }

    /**
     * Category of one effective record on a date that is (or is not) one of
     * the employee's scheduled working dates: present / absent /
     * off_day_worked exactly as the KPI resolver counts them, otherwise the
     * display group.
     */
    public static function recordCategory(?string $rawStatus, bool $scheduled): string
    {
        $status = strtoupper(trim((string) $rawStatus));

        if ($scheduled && in_array($status, self::KPI_PRESENT, true)) return 'present';
        if ($scheduled && in_array($status, self::KPI_ABSENT, true)) return 'absent';
        if (!$scheduled && in_array($status, self::KPI_PRESENT, true)) return 'off_day_worked';

        return self::displayCategory($status);
    }

    public static function percentage(int $present, int $absent): ?float
    {
        $denominator = $present + $absent;

        return $denominator > 0 ? round($present / $denominator * 100, 1) : null;
    }

    private static function weeklyOffCodes(): array
    {
        $configured = array_map(
            fn ($code) => strtoupper(trim((string) $code)),
            (array) config('kpi.attendance.non_scheduled_statuses', [])
        );

        return array_values(array_unique(array_merge(
            self::WEEKLY_OFF,
            array_diff($configured, self::KPI_ABSENT, self::KPI_PRESENT, self::LEAVE, self::HALF_DAY, self::HOLIDAY)
        )));
    }

    /** Ids (as strings) of the given users that are active (users.status = 1). */
    public function activeUserIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return User::query()->whereIn('id', array_values(array_unique(array_map('strval', $userIds))))
            ->where('status', 1)->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /** Latest effective attendance date for the given (active) population. */
    public function latestAvailableDate(array $userIds): ?string
    {
        if ($userIds === []) {
            return null;
        }

        $latest = AttendanceRecord::query()->whereIn('user_id', $userIds)->max('attendance_date');

        return $latest ? Carbon::parse($latest)->toDateString() : null;
    }

    /**
     * One row per active employee who has an effective record in the period,
     * or scheduled dates without a record where that can be confirmed, or
     * whose completeness cannot be confirmed (enrolled without joining date).
     *
     * Each row: user_id, recorded, completeness (confirmed | unconfirmed |
     * not_expected), the COUNT_KEYS and, per date, the category of each
     * record ('days' => [Y-m-d => category]).
     */
    public function employeeRows(array $userIds, Carbon $from, Carbon $to, ?string $latest): Collection
    {
        $from = Carbon::parse($from->toDateString(), self::TIMEZONE)->startOfDay();
        $to = Carbon::parse($to->toDateString(), self::TIMEZONE)->startOfDay();
        $ids = $this->activeUserIds($userIds);
        if ($ids === [] || $from->gt($to)) {
            return collect();
        }

        $records = AttendanceRecord::query()
            ->whereIn('user_id', $ids)
            ->whereDate('attendance_date', '>=', $from->toDateString())
            ->whereDate('attendance_date', '<=', $to->toDateString())
            ->get(['user_id', 'attendance_date', 'raw_status'])
            ->groupBy(fn ($record) => (string) $record->user_id);
        $users = User::query()->whereIn('id', $ids)->get()->keyBy(fn ($user) => (string) $user->id);
        $mapped = $this->mappedUserIds($ids);

        return collect($ids)->map(function (string $id) use ($records, $users, $mapped, $from, $to, $latest) {
            $user = $users->get($id);
            $userRecords = $records->get($id, collect());
            $row = ['user_id' => $id, 'recorded' => $userRecords->count(), 'completeness' => 'not_expected', 'days' => []];
            foreach (self::COUNT_KEYS as $key) {
                $row[$key] = 0;
            }

            $scheduled = null;
            if ($userRecords->isNotEmpty()) {
                // Present / absent / off-day work: the KPI resolver's own evidence.
                $evidence = $this->kpiAttendance->resolve($user, new KpiMetric(), $to->copy(), 0, $from->copy())['evidence'];
                $row['present'] = (int) $evidence['present_days'];
                $row['absent'] = (int) $evidence['absent_days'];
                $row['off_day_worked'] = (int) $evidence['off_day_worked'];

                $scheduled = $this->scheduledDates($user, $from, $to);
                foreach ($userRecords as $record) {
                    $date = $record->attendance_date->toDateString();
                    $category = self::recordCategory($record->raw_status, isset($scheduled[$date]));
                    $row['days'][$date] = $category;
                    if (!in_array($category, ['present', 'absent', 'off_day_worked'], true)) {
                        $row[$category]++; // counted by the KPI resolver otherwise
                    }
                }
            }

            // Scheduled dates without any record, only where they can be confirmed.
            if ($user && isset($mapped[$id]) && $latest !== null) {
                if (!$user->joining_date) {
                    $row['completeness'] = 'unconfirmed';
                } else {
                    $start = $from->copy()->max(Carbon::parse($user->joining_date, self::TIMEZONE)->startOfDay());
                    $end = $to->copy()->min(Carbon::parse($latest, self::TIMEZONE)->startOfDay());
                    $row['completeness'] = 'confirmed';

                    if ($start->lte($end)) {
                        foreach (array_keys($scheduled ?? $this->scheduledDates($user, $from, $to)) as $date) {
                            if ($date >= $start->toDateString() && $date <= $end->toDateString() && !isset($row['days'][$date])) {
                                $row['not_received']++;
                                $row['days'][$date] = 'not_received';
                            }
                        }
                    }
                }
            }
            ksort($row['days']);

            return $row;
        })->filter(fn (array $row) => $row['recorded'] > 0 || $row['not_received'] > 0 || $row['completeness'] === 'unconfirmed')->values();
    }

    /** Totals over rows that have a record or a confirmed missing day. */
    public function totals(Collection $rows): array
    {
        $counted = $rows->filter(fn (array $row) => $row['recorded'] > 0 || $row['not_received'] > 0);
        $totals = ['recorded' => (int) $counted->sum('recorded'), 'employees' => $counted->count()];
        foreach (self::COUNT_KEYS as $key) {
            $totals[$key] = (int) $counted->sum($key);
        }
        $totals['percentage'] = self::percentage($totals['present'], $totals['absent']);

        return $totals;
    }

    public function completeness(Collection $rows, ?string $latest, string $periodTo): array
    {
        $unconfirmed = $rows->where('completeness', 'unconfirmed')->count();
        $notReceived = (int) $rows->sum('not_received');
        $through = $latest === null ? null : min($latest, $periodTo);

        if ($latest === null) {
            $message = 'Data completeness cannot be confirmed: no attendance has been received.';
        } elseif ($notReceived > 0) {
            $message = number_format($notReceived) . ' scheduled employee-day(s) up to ' . Carbon::parse($through)->format('d M Y')
                . ' have no attendance record. They are not counted as absent.';
        } else {
            $message = null;
        }

        if ($unconfirmed > 0) {
            $message = trim(($message ? $message . ' ' : '') . 'Completeness cannot be confirmed for ' . $unconfirmed
                . ' employee(s) without a joining date.');
        }

        return [
            'not_received' => $notReceived,
            'unconfirmed_employees' => $unconfirmed,
            'through' => $through,
            'message' => $message,
        ];
    }

    /** The employee's scheduled working dates in the period, from the same calendar the KPI uses. */
    public function scheduledDates(User $user, Carbon $from, Carbon $to): array
    {
        $dates = [];
        for ($month = $from->copy()->startOfMonth(); $month->lte($to); $month->addMonthNoOverflow()) {
            foreach ($this->calendar->summary($user, $month->year, $month->month)['dates'] as $date) {
                $key = $date->toDateString();
                if ($key >= $from->toDateString() && $key <= $to->toDateString()) {
                    $dates[$key] = true;
                }
            }
        }

        return $dates;
    }

    /** Active employees enrolled in the punching machine (paycode mapping). */
    private function mappedUserIds(array $ids): array
    {
        if ($ids === [] || !Schema::hasTable('attendance_user_mappings')) {
            return [];
        }

        return DB::table('attendance_user_mappings')->whereIn('user_id', $ids)->distinct()
            ->pluck('user_id')->map(fn ($id) => (string) $id)->flip()->all();
    }
}
