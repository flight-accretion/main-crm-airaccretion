<?php

namespace Tests\Feature;

use App\Models\{Lead, LeadFollowup, LeadRide, PaymentAuditTrail, User, UserType};
use App\Services\AirpointsIntegrationService;
use Carbon\Carbon;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * P&L default period (approved D-01): an unfiltered report shows the current financial year
 * (1 April - 31 March, Asia/Kolkata) by first approved payment date. Explicit payment, service and
 * Owner-period filters override it; payment_range=all restores every payment date. The screen,
 * XLSX and CSV must list the same bookings with the same amounts.
 *
 * Synthetic bookings, one per financial-year edge; every test rolls back.
 */
class ProfitLossFinancialYearPostgresTest extends IsolatedWave2PostgresTestCase
{
    private User $admin;
    private User $rep;
    /** @var array<string, string> key => client name */
    private array $names = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('email', 'super-admin@wave1.invalid')->firstOrFail();
        $type = UserType::firstOrCreate(['user_type' => UserType::SALES_EXECUTIVE], ['id' => (string) Str::uuid(), 'status' => 1]);
        $this->rep = User::forceCreate(['id' => (string) Str::uuid(), 'name' => 'PL FY Rep', 'email' => 'plfy-'.Str::random(8).'@wave1.invalid',
            'password' => bcrypt('synthetic-only'), 'status' => 1, 'user_type_id' => $type->id]);
        $this->mock(AirpointsIntegrationService::class, fn ($mock) => $mock->shouldReceive('checkRideSynced')
            ->andReturn(['success' => true, 'synced' => true, 'point_claim_id' => 91]));

        // First approved payment just before / after each financial-year boundary (Asia/Kolkata).
        $this->booking('prev_fy_end', '2026-03-31 23:59:59', '2026-03-20');
        $this->booking('fy_start', '2026-04-01 00:00:01', '2026-04-10');
        $this->booking('fy_end', '2027-03-31 23:59:59', '2027-03-25');
        $this->booking('next_fy_start', '2027-04-01 00:00:01', '2027-04-05');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function booking(string $key, string $paidAt, string $serviceDate): void
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $name = 'PLFY-'.strtoupper(str_replace('_', '-', $key)).'-'.Str::upper(Str::random(4));
        $client = $base->client->replicate();
        $client->forceFill(['id' => (string) Str::uuid(), 'name' => $name, 'email' => strtolower($name).'@plfy-qa.invalid'])->saveQuietly();
        $lead = $base->replicate();
        $lead->forceFill(['id' => (string) Str::uuid(), 'client_id' => $client->id, 'representative_user_id' => $this->rep->id,
            'extra_service_quote' => null])->saveQuietly();
        $paid = Carbon::parse($paidAt, config('app.timezone'));
        $followup = LeadFollowup::forceCreate(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 'followed_by' => $this->rep->id, 'followup_note' => 'P&L FY QA booking',
            'total_amount' => 30000, 'service_amount' => 30000, 'discount_amount' => 0, 'pricing_revision' => true,
            'created_at' => $paid, 'updated_at' => $paid]);
        (new PaymentAuditTrail())->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id,
            'paid_amount' => 30000, 'payment_status' => PaymentAuditTrail::STATUS_APPROVED, 'paid_date' => $paid->toDateTimeString(),
            'payment_method' => 'Bank Transfer', 'created_by' => $this->admin->id])->saveQuietly();
        LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'from_place' => 'PL FY Origin', 'to_place' => 'PL FY Destination',
            'from_date' => Carbon::parse($serviceDate.' 09:00'), 'to_date' => Carbon::parse($serviceDate.' 10:00')]);
        $this->names[$key] = $name;
    }

    private function freezeAt(string $moment): void
    {
        Carbon::setTestNow(Carbon::parse($moment, config('app.timezone')));
    }

    /** Fixture keys present on the screen, with each row's received and profit amounts. */
    private function screen(array $query): array
    {
        $response = $this->actingAs($this->admin)->get(route('admin.report.profit-loss', $query));
        $response->assertOk();
        $rows = [];
        foreach ($response->viewData('profitLossData') as $row) {
            $key = array_search($row->customer_name, $this->names, true);
            if ($key !== false) {
                $rows[$key] = [round((float) $row->client_received_amount, 2), round((float) $row->profit_loss, 2)];
            }
        }
        ksort($rows);
        return ['rows' => $rows, 'label' => $response->viewData('financialYearLabel'), 'html' => $response->getContent()];
    }

    /** Fixture keys present in the XLSX or CSV download. */
    private function download(array $query, string $format): array
    {
        \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder());
        $response = $this->actingAs($this->admin)->get(route('admin.report.profit-loss.export', $query + ['format' => $format]));
        $this->assertSame(200, $response->getStatusCode(), $format.' '.json_encode($query));
        $cells = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false);
        $keys = [];
        foreach ($cells as $row) {
            foreach ($row as $value) {
                $key = array_search((string) $value, $this->names, true);
                if ($key !== false) {
                    $keys[] = $key;
                }
            }
        }
        $keys = array_values(array_unique($keys));
        sort($keys);
        return $keys;
    }

    private function assertScope(string $case, array $query, array $expected): array
    {
        sort($expected);
        $screen = $this->screen($query);
        $this->assertSame($expected, array_keys($screen['rows']), $case.': screen bookings');
        foreach ($screen['rows'] as $key => [$received, $profit]) {
            // The period only selects bookings; each booking's amounts are the same in every scope.
            $this->assertSame(30000.0, $received, $case.': received '.$key);
        }
        $this->assertSame($expected, $this->download($query, 'xlsx'), $case.': xlsx bookings');
        $this->assertSame($expected, $this->download($query, 'csv'), $case.': csv bookings');
        return $screen;
    }

    public function test_default_is_current_financial_year_on_the_last_second_of_31_march(): void
    {
        $this->freezeAt('2027-03-31 23:59:59');
        $screen = $this->assertScope('default 31 Mar 23:59:59', [], ['fy_start', 'fy_end']);
        $this->assertSame('FY 2026–27 · 1 Apr 2026–31 Mar 2027', $screen['label']);
        // The applied range is shown, with the way to All time.
        $this->assertStringContainsString('FY 2026–27 · 1 Apr 2026–31 Mar 2027', $screen['html']);
        $this->assertStringContainsString('data-pnl-range="all"', $screen['html']);
        $this->assertStringContainsString('value="2026-04-01"', $screen['html']);
        $this->assertStringContainsString('value="2027-03-31"', $screen['html']);
    }

    public function test_default_moves_to_the_new_financial_year_one_second_after_midnight_on_1_april(): void
    {
        $this->freezeAt('2027-04-01 00:00:01');
        $screen = $this->assertScope('default 1 Apr 00:00:01', [], ['next_fy_start']);
        $this->assertSame('FY 2027–28 · 1 Apr 2027–31 Mar 2028', $screen['label']);
    }

    public function test_previous_financial_year_custom_range_all_time_and_other_filters_override_the_default(): void
    {
        $this->freezeAt('2026-12-09 11:00:00');
        $default = $this->assertScope('default (current FY 2026-27)', [], ['fy_start', 'fy_end']);

        $previous = $this->assertScope('previous FY explicit', ['from_payment_date' => '2025-04-01', 'to_payment_date' => '2026-03-31'], ['prev_fy_end']);
        $this->assertNull($previous['label'], 'an explicit range is not labelled as the default FY');

        $this->assertScope('custom range across the boundary', ['from_payment_date' => '2026-03-31', 'to_payment_date' => '2026-04-01'], ['prev_fy_end', 'fy_start']);
        // Existing rule: a from date without a to date runs to today (2026-12-09 here), on screen and in exports.
        $this->assertScope('open-ended from date', ['from_payment_date' => '2026-03-31'], ['prev_fy_end', 'fy_start']);

        // Sales person filter: an all-time download needs one filter (large-export guard, unchanged).
        $all = $this->assertScope('all time', ['payment_range' => 'all', 'representative_user_id' => $this->rep->id], ['prev_fy_end', 'fy_start', 'fy_end', 'next_fy_start']);
        $this->assertSame('All time · all payment dates', $all['label']);
        $this->assertStringContainsString('data-pnl-range="current-fy"', $all['html']);
        $this->assertStringContainsString('<input type="hidden" name="payment_range" value="all">', $all['html']);
        // Same bookings carry the same amounts in the default and the all-time view.
        foreach ($default['rows'] as $key => $amounts) {
            $this->assertSame($amounts, $all['rows'][$key]);
        }

        // An explicit date wins over payment_range=all.
        $this->assertScope('explicit dates with all', ['payment_range' => 'all', 'from_payment_date' => '2025-04-01', 'to_payment_date' => '2026-03-31'], ['prev_fy_end']);

        // Service-date filters keep their scope: no payment-date default is added.
        $this->assertScope('service date only', ['from_date' => '2026-03-01', 'to_date' => '2027-04-30'], ['prev_fy_end', 'fy_start', 'fy_end', 'next_fy_start']);

        // Owner reporting period keeps its own period.
        $this->assertScope('owner period April 2026', ['period' => 'monthly', 'month' => '2026-04'], ['fy_start']);
        $this->assertScope('owner period March 2026', ['period' => 'monthly', 'month' => '2026-03'], ['prev_fy_end']);
    }

    public function test_all_time_does_not_bypass_the_large_export_guard_and_rejects_unknown_ranges(): void
    {
        $this->freezeAt('2026-12-09 11:00:00');
        // As before the FY default: an unfiltered all-time export needs at least one filter.
        $this->actingAs($this->admin)->from(route('admin.report.profit-loss'))
            ->get(route('admin.report.profit-loss.export', ['payment_range' => 'all', 'format' => 'xlsx']))
            ->assertRedirect(route('admin.report.profit-loss'))
            ->assertSessionHas('error', 'Please apply at least one filter before exporting large reports.');
        $this->assertSame(['fy_end', 'fy_start', 'next_fy_start', 'prev_fy_end'],
            $this->download(['payment_range' => 'all', 'representative_user_id' => $this->rep->id], 'xlsx'));

        $this->actingAs($this->admin)->from(route('admin.report.profit-loss'))
            ->get(route('admin.report.profit-loss', ['payment_range' => 'lifetime']))
            ->assertSessionHasErrors('payment_range');
    }
}
