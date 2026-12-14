<?php

namespace Tests\Feature;

use App\Models\KpiMetric;
use App\Models\User;
use App\Models\UserType;
use App\Services\Hr\HrDashboardDataService;
use App\Services\Kpi\KpiMetricResolverRegistry;
use App\Services\Kpi\SalesAttendanceKpiResolver;
use App\Services\Owner\OwnerAttendanceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * T-057 (final): Owner Dashboard attendance uses the same rule and the same
 * employee calendars as KPI attendance, shows active employees only, and
 * never treats a missing record as absence.
 *
 * Runs on the isolated PostgreSQL QA database inside a transaction that is
 * rolled back. Pre-existing QA attendance/calendar rows are hidden inside
 * that transaction only.
 */
class OwnerAttendanceConsistencyPostgresTest extends IsolatedWave2PostgresTestCase
{
    private string $importId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00', 'Asia/Kolkata'));
        foreach (['attendance_records', 'attendance_imports', 'attendance_user_mappings', 'attendance_week_off_schedules',
            'attendance_calendar_months', 'attendance_week_off_swaps', 'kpi_user_non_working_days', 'kpi_working_days'] as $table) {
            DB::table($table)->delete();
        }

        $this->importId = (string) Str::uuid();
        DB::table('attendance_imports')->insert([
            'id' => $this->importId, 'from_date' => '2026-11-01', 'to_date' => '2026-11-17',
            'original_filename' => 'n8n', 'stored_path' => 'n8n', 'status' => 'completed',
            'uploaded_by' => (string) Str::uuid(), 'confirmed_at' => '2026-11-18 03:15:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function employee(string $name, string $role, int $status = 1, ?string $joining = null): User
    {
        $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);

        return User::forceCreate(['id' => (string) Str::uuid(), 'name' => $name, 'email' => 'att-' . Str::random(10) . '@wave1.invalid',
            'password' => bcrypt('synthetic-only'), 'status' => $status, 'user_type_id' => $type->id, 'joining_date' => $joining]);
    }

    private function record(User $user, string $date, ?string $status, ?string $in = null, ?string $voidedAt = null): string
    {
        $id = (string) Str::uuid();
        DB::table('attendance_records')->insert([
            'id' => $id, 'user_id' => $user->id, 'attendance_date' => $date, 'raw_status' => $status,
            'in_time' => $in, 'source_import_id' => $this->importId, 'correction_voided_at' => $voidedAt,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function map(User $user): void
    {
        DB::table('attendance_user_mappings')->insert([
            'id' => (string) Str::uuid(), 'paycode' => 'QA-' . Str::random(8), 'user_id' => $user->id,
            'employee_name' => $user->name, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function report(array $input, array $filters = []): array
    {
        $service = app(OwnerAttendanceService::class);

        return $service->report($service->resolvePeriod($input), $filters);
    }

    private function rowFor(array $report, User $user): ?array
    {
        return collect($report['employees']['rows'] ?? [])->firstWhere('user_id', (string) $user->id);
    }

    private function kpi(User $user, string $from, string $to): array
    {
        return app(SalesAttendanceKpiResolver::class)
            ->resolve($user, new KpiMetric(), Carbon::parse($to, 'Asia/Kolkata'), 0, Carbon::parse($from, 'Asia/Kolkata'))['evidence'];
    }

    /** Mixed fixture: default calendar, holidays, a Saturday week-off, a personal day and an approved swap. */
    private function seedCalendarsAndAttendance(): array
    {
        // Company holiday (calendar month policy) and a legacy KPI non-working day.
        DB::table('attendance_calendar_months')->insert(['id' => (string) Str::uuid(), 'year' => 2026, 'month' => 11,
            'mode' => 'additional', 'dates' => json_encode(['2026-11-10']), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('kpi_working_days')->insert(['id' => (string) Str::uuid(), 'work_date' => '2026-11-11',
            'is_working_day' => false, 'created_at' => now(), 'updated_at' => now()]);

        $sales = $this->employee('QA Consistency Sales', UserType::SALES_EXECUTIVE);
        foreach ([['2026-11-02', 'P'], ['2026-11-03', 'A'], ['2026-11-04', 'MIS'], ['2026-11-05', 'CL'], ['2026-11-06', 'HD'],
            ['2026-11-08', 'P'], // Sunday (default weekly off): worked on off day
            ['2026-11-09', 'POW'], ['2026-11-10', 'P'], // company holiday: worked on off day
            ['2026-11-11', 'A'], // legacy non-working day: A ignored by KPI
            ['2026-11-12', 'WO'], ['2026-11-13', 'HLD'], ['2026-11-16', ' p '], ['2026-11-17', 'P']] as [$date, $status]) {
            $this->record($sales, $date, $status, in_array($status, ['P', ' p ', 'MIS'], true) ? '10:30' : null);
        }

        // Operations: Saturday week-off, personal non-working day, approved swap.
        $ops = $this->employee('QA Consistency Ops', UserType::OPERATIONS_EXECUTIVE);
        DB::table('attendance_week_off_schedules')->insert(['id' => (string) Str::uuid(), 'user_id' => $ops->id,
            'effective_from' => '2026-01-01', 'weekdays' => json_encode([6]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('kpi_user_non_working_days')->insert(['id' => (string) Str::uuid(), 'user_id' => $ops->id,
            'work_date' => '2026-11-12', 'reason_type' => 'personal', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('attendance_week_off_swaps')->insert(['id' => (string) Str::uuid(), 'user_id' => $ops->id,
            'worked_date' => '2026-11-14', 'off_date' => '2026-11-13', 'approved_by' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now()]);
        foreach ([['2026-11-01', 'P'], // Sunday is a working day for this employee
            ['2026-11-07', 'P'], // Saturday week-off: worked on off day
            ['2026-11-09', 'A'], ['2026-11-12', 'P'], // personal day: worked on off day
            ['2026-11-13', 'A'], // swapped off: A ignored
            ['2026-11-14', 'P'], // swapped working Saturday: present
            ['2026-11-16', 'SL'], ['2026-11-17', 'MIS']] as [$date, $status]) {
            $this->record($ops, $date, $status, in_array($status, ['P', 'MIS'], true) ? '10:30' : null);
        }

        return [$sales, $ops];
    }

    // ------------------------------------------------------------------
    // QA 1, 3, 4, 5: Owner = KPI, calendars, off-day punches, classification
    // ------------------------------------------------------------------

    public function test_owner_present_absent_and_percentage_equal_kpi_resolver_for_every_period_and_employee(): void
    {
        [$sales, $ops] = $this->seedCalendarsAndAttendance();
        $registry = app(KpiMetricResolverRegistry::class);
        $this->assertInstanceOf(SalesAttendanceKpiResolver::class, $registry->resolver('sales_attendance'));
        $this->assertInstanceOf(SalesAttendanceKpiResolver::class, $registry->resolver('operations_attendance'));

        $periods = [['period' => 'yesterday'], ['period' => 'weekly', 'week' => '2026-11-04'], ['period' => 'weekly', 'week' => '2026-11-12'],
            ['period' => 'monthly', 'month' => '2026-11'], ['period' => 'yearly', 'year' => '2026'],
            ['period' => 'custom', 'from' => '2026-11-03', 'to' => '2026-11-14']];
        $compared = 0;
        foreach ($periods as $input) {
            $report = $this->report($input);
            foreach ([$sales, $ops] as $user) {
                $row = $this->rowFor($report, $user);
                $kpi = $this->kpi($user, $report['period']['from'], $report['period']['to']);
                if ($row === null) {
                    $this->assertSame(0, $kpi['present_days'] + $kpi['absent_days'] + $kpi['off_day_worked'], json_encode($input));
                    continue;
                }
                $label = json_encode($input) . ' ' . $user->name;
                $this->assertSame($kpi['present_days'], $row['present'], $label);
                $this->assertSame($kpi['absent_days'], $row['absent'], $label);
                $this->assertSame($kpi['off_day_worked'], $row['off_day_worked'], $label);
                $this->assertSame($kpi['present_days'] + $kpi['absent_days'] > 0 ? round($kpi['attendance_percent'], 1) : null, $row['percentage'], $label);
                $compared++;
            }
        }
        $this->assertGreaterThanOrEqual(10, $compared);

        $month = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        // Sales: present 02, 04, 16, 17 = 4; absent 03 = 1; off-day worked 08 (Sun), 10 (holiday) = 2.
        $this->assertSame([4, 1, 2, 80.0], array_values(array_intersect_key($this->rowFor($month, $sales), array_flip(['present', 'absent', 'off_day_worked', 'percentage']))));
        // Ops: present 01 (Sun working), 14 (swap), 17 = 3; absent 09 = 1; off-day worked 07 (Sat), 12 (personal) = 2.
        $this->assertSame([3, 1, 2, 75.0], array_values(array_intersect_key($this->rowFor($month, $ops), array_flip(['present', 'absent', 'off_day_worked', 'percentage']))));
    }

    public function test_display_groups_partition_recorded_days_and_off_day_rows_never_enter_percentage(): void
    {
        [$sales, $ops] = $this->seedCalendarsAndAttendance();
        $other = $this->employee('QA Unclassified', UserType::SALES_EXECUTIVE);
        foreach ([['2026-11-02', 'PRESENT', '10:00'], ['2026-11-03', '', '10:00'], ['2026-11-04', null, null], ['2026-11-05', 'XYZ', null], ['2026-11-06', 'P', '10:00']] as [$d, $s, $in]) {
            $this->record($other, $d, $s, $in);
        }

        $report = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $keys = ['present', 'absent', 'leave', 'half_day', 'weekly_off', 'holiday', 'off_day_worked', 'other'];
        foreach ($report['employees']['rows'] as $row) {
            $this->assertSame($row['recorded'], array_sum(array_intersect_key($row, array_flip($keys))), $row['name']);
        }

        $s = $this->rowFor($report, $sales);
        $this->assertSame(['leave' => 1, 'half_day' => 1, 'weekly_off' => 2, 'holiday' => 1, 'other' => 1],
            array_intersect_key($s, array_flip(['leave', 'half_day', 'weekly_off', 'holiday', 'other']))); // other = A on a non-working day
        $o = $this->rowFor($report, $ops);
        $this->assertSame(['leave' => 1, 'other' => 1], array_intersect_key($o, array_flip(['leave', 'other']))); // other = A on swapped off day
        // KPI ignores PRESENT words, blank and unknown codes: they stay "other", not present.
        $u = $this->rowFor($report, $other);
        $this->assertSame([1, 0, 4, 100.0], [$u['present'], $u['absent'], $u['other'], $u['percentage']]);
    }

    // ------------------------------------------------------------------
    // QA 2: HR Dashboard = Owner = KPI (same employees, periods, calendars)
    // ------------------------------------------------------------------

    private function hr(string $from, string $to, ?array $userIds = null): array
    {
        $ids = $userIds ?? User::query()->where('status', 1)->pluck('id')->all();

        return app(HrDashboardDataService::class)->attendance($ids, Carbon::parse($from, 'Asia/Kolkata'), Carbon::parse($to, 'Asia/Kolkata'));
    }

    public function test_hr_dashboard_equals_owner_and_kpi_for_every_period(): void
    {
        [$sales, $ops] = $this->seedCalendarsAndAttendance();
        $keys = ['recorded', 'employees', 'present', 'absent', 'leave', 'half_day', 'weekly_off', 'holiday', 'off_day_worked', 'other', 'not_received', 'percentage'];
        foreach ([['period' => 'yesterday'], ['period' => 'weekly', 'week' => '2026-11-04'], ['period' => 'weekly', 'week' => '2026-11-12'],
            ['period' => 'monthly', 'month' => '2026-11'], ['period' => 'yearly', 'year' => '2026'],
            ['period' => 'custom', 'from' => '2026-11-03', 'to' => '2026-11-14']] as $input) {
            $owner = $this->report($input);
            $hr = $this->hr($owner['period']['from'], $owner['period']['calendar_to'])['summary']; // HR may ask past today: never counted
            $expected = $owner['summary'] ?? array_merge(array_fill_keys($keys, 0), ['percentage' => null]);
            foreach ($keys as $key) {
                $this->assertSame($expected[$key], $hr[$key], json_encode($input) . ' ' . $key);
            }
            $this->assertSame($owner['completeness'], $hr['completeness'], json_encode($input));
            $this->assertSame($owner['latest_available_date'], $hr['latest_available_date']);

            $kpi = ['present' => 0, 'absent' => 0, 'off_day_worked' => 0];
            foreach ([$sales, $ops] as $user) {
                $e = $this->kpi($user, $owner['period']['from'], $owner['period']['to']);
                $kpi['present'] += $e['present_days'];
                $kpi['absent'] += $e['absent_days'];
                $kpi['off_day_worked'] += $e['off_day_worked'];
            }
            $this->assertSame($kpi, array_intersect_key($hr, $kpi), json_encode($input) . ' HR = KPI');
        }
    }

    public function test_hr_uses_the_kpi_rule_for_present_words_pow_mis_off_days_leave_and_half_days(): void
    {
        DB::table('attendance_calendar_months')->insert(['id' => (string) Str::uuid(), 'year' => 2026, 'month' => 11,
            'mode' => 'additional', 'dates' => json_encode(['2026-11-10']), 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->employee('QA HR Rules', UserType::SALES_EXECUTIVE);
        DB::table('kpi_user_non_working_days')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id,
            'work_date' => '2026-11-12', 'reason_type' => 'personal', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['2026-11-02', 'P', '10:00'], ['2026-11-03', 'PRESENT', '10:00'], ['2026-11-04', 'MIS', null], ['2026-11-05', 'CL', null],
            ['2026-11-06', 'HD', null], ['2026-11-08', 'POW', '11:00'], ['2026-11-09', 'ABSENT', null], ['2026-11-10', 'P', '10:00'],
            ['2026-11-11', '', '10:00'], ['2026-11-12', 'P', '10:00'], ['2026-11-13', 'A', null], ['2026-11-15', 'P', '10:00']] as [$d, $st, $in]) {
            $this->record($user, $d, $st, $in);
        }

        $hr = $this->hr('2026-11-01', '2026-11-18', [$user->id])['summary'];
        // present: 02 P, 04 MIS; absent: 13 A; off day: 10 (holiday), 12 (personal), 15 (Sunday).
        $this->assertSame([2, 1, 3, 1, 1, 1, 3, 66.7],
            [$hr['present'], $hr['absent'], $hr['off_day_worked'], $hr['leave'], $hr['half_day'], $hr['weekly_off'], $hr['other'], $hr['percentage']]);
        // PRESENT, ABSENT and a blank status are not recognised by the KPI rule: shown, never counted.
        $this->assertSame($this->report(['period' => 'monthly', 'month' => '2026-11'])['summary'], array_intersect_key($hr, $this->report(['period' => 'monthly', 'month' => '2026-11'])['summary']));

        $label = fn (string $day) => $this->hr($day, $day, [$user->id])['users'][$user->id]['label'];
        $this->assertSame('Present', $label('2026-11-02'));
        $this->assertSame('PRESENT (not counted)', $label('2026-11-03'));
        $this->assertSame('Present', $label('2026-11-04')); // MIS
        $this->assertSame('On leave', $label('2026-11-05'));
        $this->assertSame('Half day', $label('2026-11-06'));
        $this->assertSame('Weekly off', $label('2026-11-08')); // POW with a punch
        $this->assertSame('ABSENT (not counted)', $label('2026-11-09'));
        $this->assertSame('Worked on off day', $label('2026-11-10')); // company holiday
        $this->assertSame('Blank status (not counted)', $label('2026-11-11'));
        $this->assertSame('Worked on off day', $label('2026-11-12')); // personal off day
        $this->assertSame('Absent', $label('2026-11-13'));
        $this->assertSame('Not Available', $label('2026-11-16'));
        $this->assertSame('2 / 3 days · 3 off-day', $this->hr('2026-11-01', '2026-11-18', [$user->id])['users'][$user->id]['label']);
    }

    public function test_hr_counts_active_employees_only_and_missing_is_never_absent(): void
    {
        $active = $this->employee('QA HR Active', UserType::SALES_EXECUTIVE, 1, '2026-11-01 00:00:00');
        $this->map($active);
        $inactive = $this->employee('QA HR Inactive', UserType::SALES_EXECUTIVE, 0);
        $this->record($active, '2026-11-02', 'P', '10:00');
        $this->record($active, '2026-11-17', 'A');
        $this->record($inactive, '2026-11-02', 'A');
        $this->record($inactive, '2026-11-18', 'P', '10:00');

        // Even when an inactive id is passed in, it never contributes.
        $hr = $this->hr('2026-11-01', '2026-11-18', [$active->id, $inactive->id]);
        $this->assertSame([1, 1, 2, 1, 1], [$hr['summary']['present'], $hr['summary']['absent'], $hr['summary']['recorded'], $hr['summary']['employees'], $hr['summary']['staff']]);
        $this->assertSame('2026-11-17', $hr['summary']['latest_available_date']);
        $this->assertSame('Not Available', $hr['users'][$inactive->id]['label']);
        // Scheduled 02..17 (Sundays 08, 15 off) = 14 days; 2 recorded => 12 without a record, none of them absent.
        $this->assertSame(12, $hr['summary']['not_received']);
        $this->assertSame(1, $hr['summary']['absent']);
        $this->assertSame('1 / 2 days · 12 no record', $hr['users'][$active->id]['label']);
        $this->assertSame('No record', $this->hr('2026-11-03', '2026-11-03', [$active->id])['users'][$active->id]['label']);
    }

    public function test_hr_dashboard_page_renders_kpi_aligned_attendance(): void
    {
        [$sales] = $this->seedCalendarsAndAttendance();
        $hrUser = User::where('email', 'hr@wave1.invalid')->firstOrFail();
        $html = $this->actingAs($hrUser)
            ->get(route('admin.hr.dashboard', ['preset' => 'custom', 'from_date' => '2026-11-01', 'to_date' => '2026-11-18']))
            ->assertOk()->getContent();
        $owner = $this->report(['period' => 'monthly', 'month' => '2026-11'])['summary'];
        $this->assertStringContainsString($owner['present'] . ' / ' . ($owner['present'] + $owner['absent']), $html);
        $this->assertStringContainsString(rtrim(rtrim(number_format($owner['percentage'], 1), '0'), '.') . '% · present / scheduled', $html);
        $this->assertStringContainsString($owner['off_day_worked'] . ' employee-day(s) worked on an off day', $html);
        $this->assertStringContainsString('same rule as KPI attendance', $html);
    }
    public function test_attendance_calendar_working_days_are_the_scheduled_days_used_by_kpi_owner_and_hr(): void
    {
        [$sales, $ops] = $this->seedCalendarsAndAttendance();
        $calendar = app(\App\Services\Attendance\AttendanceCalendarService::class);
        $summary = app(\App\Services\Attendance\AttendanceSummaryService::class);
        foreach ([$sales, $ops] as $user) {
            $month = $calendar->summary($user, 2026, 11); // what the Attendance Calendar page shows
            $kpi = $this->kpi($user, '2026-11-01', '2026-11-30');
            $this->assertSame($month['working_days'], $kpi['monthly_working_days'], $user->name);
            $this->assertSame($month['dates']->map->toDateString()->values()->all(),
                array_keys($summary->scheduledDates($user, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))), $user->name);
        }
        // Sales: 30 days − 5 Sundays − holiday 10th − legacy non-working 11th = 23.
        // Ops: 30 − 4 Saturdays − 10th − 11th − personal 12th − swapped-off 13th + swapped-in Saturday 14th = 23.
        $this->assertSame(23, $calendar->summary($sales, 2026, 11)['working_days']);
        $this->assertSame(23, $calendar->summary($ops, 2026, 11)['working_days']);
    }
    // ------------------------------------------------------------------
    // QA 6, 7, 8: active / inactive / historical, status change on next request
    // ------------------------------------------------------------------

    public function test_only_active_employees_appear_everywhere_and_history_is_untouched(): void
    {
        $active = $this->employee('QA Active', UserType::SALES_EXECUTIVE);
        $inactive = $this->employee('QA Inactive', UserType::SALES_EXECUTIVE, 0);
        $this->record($active, '2026-11-02', 'P', '10:00');
        $this->record($active, '2026-11-10', 'A');
        $this->record($inactive, '2026-11-02', 'A');
        $this->record($inactive, '2026-11-17', 'P', '10:00'); // later than any active record
        $this->map($inactive);
        $before = DB::table('attendance_records')->orderBy('id')->get()->toArray();

        foreach ([['period' => 'yesterday'], ['period' => 'weekly', 'week' => '2026-11-02'], ['period' => 'monthly', 'month' => '2026-11'],
            ['period' => 'yearly', 'year' => '2026'], ['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-17']] as $input) {
            $report = $this->report($input);
            $this->assertNull($this->rowFor($report, $inactive), json_encode($input));
            $this->assertNotContains((string) $inactive->id, array_column($report['filters']['employees'], 'id'));
            $this->assertSame('2026-11-10', $report['latest_available_date'], json_encode($input));
        }
        $month = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertSame([1, 1, 2, 1], [$month['summary']['present'], $month['summary']['absent'], $month['summary']['recorded'], $month['summary']['employees']]);

        $filtered = $this->report(['period' => 'monthly', 'month' => '2026-11'], ['employee' => $inactive->id]);
        $this->assertSame([], $filtered['employees']['rows']);
        $this->assertNull($filtered['summary']);
        $this->assertSame('no_data', $filtered['state']);
        $this->assertSame([], $this->report(['period' => 'monthly', 'month' => '2026-11'], ['department' => 'operations'])['employees']['rows']);

        // Next request reflects a status change immediately (no cache).
        User::whereKey($inactive->id)->update(['status' => 1]);
        $now = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertNotNull($this->rowFor($now, $inactive));
        $this->assertSame('2026-11-17', $now['latest_available_date']);
        User::whereKey($active->id)->update(['status' => 0]);
        $after = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertNull($this->rowFor($after, $active));
        $this->assertSame(1, $after['summary']['employees']);

        $this->assertEquals($before, DB::table('attendance_records')->orderBy('id')->get()->toArray(), 'historical attendance must be unchanged');
    }

    // ------------------------------------------------------------------
    // QA 9, 10: department totals, employee rows sum to the summary
    // ------------------------------------------------------------------

    public function test_department_totals_and_employee_rows_sum_to_summary(): void
    {
        $this->seedCalendarsAndAttendance();
        $accounts = $this->employee('QA Accounts', UserType::ACCOUNTS_EXECUTIVE);
        $this->record($accounts, '2026-11-02', 'P', '10:00');
        $this->record($accounts, '2026-11-03', 'A');

        $all = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $keys = ['present', 'absent', 'leave', 'half_day', 'weekly_off', 'holiday', 'off_day_worked', 'other', 'not_received', 'recorded'];
        foreach ($keys as $key) {
            $this->assertSame(array_sum(array_column($all['employees']['rows'], $key)), $all['summary'][$key], $key);
            $this->assertSame($all['summary'][$key], $all['employees']['totals'][$key], $key);
        }
        $this->assertSame(OwnerAttendanceService::percentage($all['summary']['present'], $all['summary']['absent']), $all['summary']['percentage']);

        $byDepartment = array_fill_keys($keys, 0);
        foreach (['sales', 'operations', 'accounts'] as $department) {
            $part = $this->report(['period' => 'monthly', 'month' => '2026-11'], ['department' => $department]);
            $this->assertSame([ucfirst($department)], array_values(array_unique(array_column($part['employees']['rows'], 'department'))));
            foreach ($keys as $key) {
                $byDepartment[$key] += $part['summary'][$key];
            }
        }
        $expected = array_intersect_key($all['summary'], $byDepartment);
        ksort($expected);
        ksort($byDepartment);
        $this->assertSame($expected, $byDepartment);
    }

    // ------------------------------------------------------------------
    // QA 11, 12: missing is never absent; completeness
    // ------------------------------------------------------------------

    public function test_missing_records_are_never_absent_and_completeness_is_reported(): void
    {
        $confirmed = $this->employee('QA Mapped Joined', UserType::SALES_EXECUTIVE, 1, '2026-11-04 00:00:00');
        $this->map($confirmed);
        $this->record($confirmed, '2026-11-04', 'P', '10:00');
        $this->record($confirmed, '2026-11-06', 'A');
        $this->record($confirmed, '2026-11-17', 'P', '10:00');
        $noJoining = $this->employee('QA Mapped No Joining', UserType::SALES_EXECUTIVE);
        $this->map($noJoining);
        $unmapped = $this->employee('QA Unmapped', UserType::SALES_EXECUTIVE);
        $this->record($unmapped, '2026-11-17', 'P', '10:00');

        $report = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $row = $this->rowFor($report, $confirmed);
        // Scheduled 04..17 (Sundays 08, 15 off) = 12 dates; 3 recorded => 9 without a record.
        $this->assertSame([1 + 1, 1, 9], [$row['present'], $row['absent'], $row['not_received']]);
        $this->assertSame(66.7, $row['percentage']); // missing days are not absences
        $kpi = $this->kpi($confirmed, '2026-11-01', '2026-11-18');
        $this->assertSame($kpi['absent_days'], $row['absent']);

        $this->assertSame(0, $this->rowFor($report, $unmapped)['not_received']);
        $this->assertNull($this->rowFor($report, $noJoining)); // no zero row in the table
        $this->assertSame(9, $report['completeness']['not_received']);
        $this->assertSame(1, $report['completeness']['unconfirmed_employees']);
        $this->assertStringContainsString('not counted as absent', $report['completeness']['message']);
        $this->assertStringContainsString('cannot be confirmed for 1 employee', $report['completeness']['message']);
        $this->assertSame('partial', $report['state']);
        $this->assertSame(0, DB::table('attendance_records')->where('user_id', $noJoining->id)->count(), 'no records are invented');
    }

    // ------------------------------------------------------------------
    // QA 13, 14, 15, 16: duplicates, latest correction, voided exclusion, latest date
    // ------------------------------------------------------------------

    public function test_latest_correction_wins_voided_rows_are_excluded_and_latest_date_ignores_voided(): void
    {
        $user = $this->employee('QA Corrections', UserType::SALES_EXECUTIVE);
        $id = $this->record($user, '2026-11-02', 'A');
        $this->record($user, '2026-11-03', 'P', '10:00');
        $this->record($user, '2026-11-17', 'P', '10:00', '2026-11-18 01:00:00'); // voided correction-created row

        // Correction workflow updates the row in place.
        DB::table('attendance_records')->where('id', $id)->update(['raw_status' => 'P', 'in_time' => '10:05', 'updated_at' => now()]);

        $report = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertSame([2, 0, 2], [$report['summary']['present'], $report['summary']['absent'], $report['summary']['recorded']]);
        $this->assertSame('2026-11-03', $report['latest_available_date']);
        $this->assertSame($this->kpi($user, '2026-11-01', '2026-11-18')['present_days'], $report['summary']['present']);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::transaction(fn () => $this->record($user, '2026-11-03', 'A'));
    }

    // ------------------------------------------------------------------
    // QA 17, 18, 19: no-data, partial, error states
    // ------------------------------------------------------------------

    public function test_no_data_partial_and_error_states(): void
    {
        $empty = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertSame(['no_data', null, null], [$empty['state'], $empty['summary'], $empty['latest_available_date']]);
        $this->assertStringContainsString('cannot be confirmed', $empty['completeness']['message']);

        $user = $this->employee('QA States', UserType::SALES_EXECUTIVE);
        $this->record($user, '2026-11-02', 'P', '10:00');
        $partial = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertSame('partial', $partial['state']);
        $this->assertSame(1, $partial['summary']['present']);

        $this->app->instance(SalesAttendanceKpiResolver::class, new class extends SalesAttendanceKpiResolver {
            public function __construct() {}
            public function resolve(User $user, KpiMetric $metric, Carbon $asOf, int $workingDaysPerMonth, ?Carbon $from = null): array
            {
                throw new RuntimeException('simulated failure');
            }
        });
        $error = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertSame(['error', null, null], [$error['state'], $error['summary'], $error['employees']]);

        $owner = User::where('email', 'owner@wave1.invalid')->firstOrFail();
        $this->actingAs($owner)->getJson(route('admin.owner.attendance.data', ['period' => 'monthly', 'month' => '2026-11']))
            ->assertStatus(503)->assertJsonPath('state', 'error');
    }

    public function test_owner_endpoint_and_card_show_kpi_aligned_counts(): void
    {
        [$sales] = $this->seedCalendarsAndAttendance();
        $owner = User::where('email', 'owner@wave1.invalid')->firstOrFail();

        $this->actingAs($owner)
            ->getJson(route('admin.owner.attendance.data', ['period' => 'monthly', 'month' => '2026-11', 'employee' => $sales->id]))
            ->assertOk()
            ->assertJsonPath('summary.present', 4)
            ->assertJsonPath('summary.absent', 1)
            ->assertJsonPath('summary.off_day_worked', 2)
            ->assertJsonPath('summary.percentage', 80)
            ->assertJsonPath('employees.rows.0.off_day_worked', 2);

        $card = app(OwnerAttendanceService::class)->currentMonthCard();
        $this->assertSame(7, $card['summary']['present']); // 4 sales + 3 ops
        $this->assertSame(4, $card['summary']['off_day_worked']);
        $this->assertNull($card['employees']);
    }
}
