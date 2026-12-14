<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserType;
use App\Services\Owner\OwnerAttendanceService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * T-057 Owner attendance on the isolated PostgreSQL QA database
 * (accretion_wave1_qa). Every test runs inside a transaction that is rolled
 * back; existing QA attendance rows (if any) are only read.
 */
class OwnerAttendancePostgresTest extends IsolatedWave2PostgresTestCase
{
    private string $importId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00', 'Asia/Kolkata'));
        // Isolate from any pre-existing QA attendance rows inside this transaction.
        DB::table('attendance_records')->delete();
        DB::table('attendance_imports')->delete();

        $this->importId = (string) Str::uuid();
        DB::table('attendance_imports')->insert([
            'id' => $this->importId, 'from_date' => '2026-11-01', 'to_date' => '2026-11-17',
            'original_filename' => 'n8n', 'stored_path' => 'n8n', 'status' => 'completed',
            'uploaded_by' => (string) Str::uuid(), 'confirmed_at' => '2026-11-18 03:15:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function employee(string $name, string $role): User
    {
        $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);

        return User::forceCreate(['id' => (string) Str::uuid(), 'name' => $name, 'email' => 'att-' . Str::random(8) . '@wave1.invalid',
            'password' => bcrypt('synthetic-only'), 'status' => 1, 'user_type_id' => $type->id]);
    }

    private function record(User $user, string $date, ?string $status, ?string $in = null, ?string $voidedAt = null): void
    {
        DB::table('attendance_records')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'attendance_date' => $date, 'raw_status' => $status,
            'in_time' => $in, 'source_import_id' => $this->importId, 'correction_voided_at' => $voidedAt,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function report(array $input, array $filters = []): array
    {
        $service = app(OwnerAttendanceService::class);

        return $service->report($service->resolvePeriod($input), $filters);
    }

    private function seedAttendance(): array
    {
        $sales = $this->employee('PG Sales', UserType::SALES_EXECUTIVE);
        $ops = $this->employee('PG Ops', UserType::OPERATIONS_EXECUTIVE);
        foreach ([['2026-11-02', 'P', '10:31'], ['2026-11-03', 'A', null], ['2026-11-04', 'CL', null], ['2026-11-05', 'WO', null],
            ['2026-11-06', 'HLD', null], ['2026-11-07', 'HD', null], ['2026-11-08', 'POW', '11:00'], ['2026-11-09', 'mis', null],
            ['2026-11-17', ' p ', '10:45']] as [$date, $status, $in]) {
            $this->record($sales, $date, $status, $in);
        }
        $this->record($ops, '2026-10-31', 'P', '10:30');
        $this->record($ops, '2026-11-02', 'A');
        $this->record($ops, '2026-11-03', 'P', '10:30', '2026-11-04 09:00:00'); // voided correction
        $this->record($ops, '2026-11-16', 'SL');
        $this->record($ops, '2026-11-17', 'P', '10:29');

        return [$sales, $ops];
    }

    public function test_postgres_month_aggregation_matches_independent_distinct_on_reconciliation(): void
    {
        $this->seedAttendance();
        $report = $this->report(['period' => 'monthly', 'month' => '2026-11']);

        // Independent reconciliation in SQL. No calendar rows are seeded, so
        // the KPI calendar is the default weekly off (Sunday, DOW 0).
        $rows = DB::select("SELECT user_id, attendance_date, raw_status FROM attendance_records
            WHERE correction_voided_at IS NULL AND attendance_date BETWEEN '2026-11-01' AND '2026-11-18'");
        $agg = DB::selectOne("SELECT
              COUNT(*) FILTER (WHERE EXTRACT(DOW FROM attendance_date) <> 0 AND UPPER(TRIM(raw_status)) IN ('P','MIS')) AS present,
              COUNT(*) FILTER (WHERE EXTRACT(DOW FROM attendance_date) <> 0 AND UPPER(TRIM(raw_status)) = 'A') AS absent,
              COUNT(*) FILTER (WHERE EXTRACT(DOW FROM attendance_date) = 0 AND UPPER(TRIM(raw_status)) IN ('P','MIS')) AS off_day_worked,
              COUNT(*) FILTER (WHERE UPPER(TRIM(raw_status)) IN ('L','LEAVE','CL','SL','PL','EL','ML','LOP')) AS leave,
              COUNT(*) FILTER (WHERE UPPER(TRIM(raw_status)) IN ('HD','HALF DAY','HALF-DAY')) AS half_day,
              COUNT(*) FILTER (WHERE UPPER(TRIM(raw_status)) IN ('H','HLD','HOLIDAY')) AS holiday,
              COUNT(*) FILTER (WHERE UPPER(TRIM(raw_status)) IN ('WO','W/O','OFF','POW')) AS weekly_off
            FROM attendance_records WHERE correction_voided_at IS NULL AND attendance_date BETWEEN '2026-11-01' AND '2026-11-18'");
        $expected = array_map('intval', (array) $agg);

        $this->assertSame('available', $report['state']);
        $this->assertSame(count($rows), $report['summary']['recorded']);
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $report['summary'][$key], $key);
        }
        $this->assertSame(['present' => 4, 'absent' => 2, 'leave' => 2], array_intersect_key($report['summary'], ['present' => 0, 'absent' => 0, 'leave' => 0]));
        $this->assertSame(66.7, $report['summary']['percentage']); // 4 / (4 + 2)
        $this->assertSame('2026-11-17', $report['latest_available_date']);
        $this->assertSame('18 Nov 2026, 03:15 AM', $report['last_import']['confirmed_at']);
        $this->assertSame(2, $report['employees']['total']);
    }

    public function test_postgres_unique_employee_date_constraint_prevents_duplicates(): void
    {
        [$sales] = $this->seedAttendance();
        $this->expectException(QueryException::class);
        DB::transaction(fn () => $this->record($sales, '2026-11-02', 'A'));
    }

    public function test_postgres_periods_filters_and_states(): void
    {
        [$sales, $ops] = $this->seedAttendance();

        $yesterday = $this->report(['period' => 'yesterday']);
        $this->assertSame(['2026-11-17', 'available', 2], [$yesterday['period']['from'], $yesterday['state'], $yesterday['summary']['present']]);

        $week = $this->report(['period' => 'weekly', 'week' => '2026-11-04']);
        $this->assertSame(['2026-11-02', '2026-11-08'], [$week['period']['from'], $week['period']['to']]);
        $this->assertSame(8, $week['summary']['recorded']);

        $october = $this->report(['period' => 'monthly', 'month' => '2026-10']);
        $this->assertSame(1, $october['summary']['recorded']);

        $ops2026 = $this->report(['period' => 'yearly', 'year' => '2026'], ['department' => 'operations']);
        $this->assertSame(4, $ops2026['summary']['recorded']);
        $this->assertSame('PG Ops', $ops2026['employees']['rows'][0]['name']);
        $this->assertSame('Operations', $ops2026['employees']['rows'][0]['department']);

        $one = $this->report(['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-18'], ['employee' => $sales->id]);
        $this->assertSame(1, $one['employees']['total']);
        $this->assertSame(75.0, $one['summary']['percentage']); // P, MIS, p => 3 present; 1 absent

        DB::table('attendance_records')->where('attendance_date', '>=', '2026-11-17')->delete();
        $awaiting = $this->report(['period' => 'yesterday']);
        $this->assertSame('awaiting_import', $awaiting['state']);
        $this->assertNull($awaiting['summary']);
        $partial = $this->report(['period' => 'monthly', 'month' => '2026-11']);
        $this->assertSame('partial', $partial['state']);
    }

    public function test_postgres_owner_endpoint_and_dashboard_card_render(): void
    {
        $this->seedAttendance();
        $owner = User::where('email', 'owner@wave1.invalid')->firstOrFail();

        $this->actingAs($owner)
            ->getJson(route('admin.owner.attendance.data', ['period' => 'monthly', 'month' => '2026-11', 'department' => 'sales']))
            ->assertOk()
            ->assertJsonPath('summary.recorded', 9)
            ->assertJsonPath('employees.rows.0.name', 'PG Sales');

        $this->actingAs(User::where('email', 'hr@wave1.invalid')->firstOrFail())
            ->getJson(route('admin.owner.attendance.data'))
            ->assertForbidden();
    }
}
