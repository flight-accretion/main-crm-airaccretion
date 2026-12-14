<?php

namespace Tests\Feature;

use App\Models\{Invoice, Lead, LeadFollowup, LeadRide, LeadVendorPayment, PaymentAuditTrail, User, UserType, VendorPayment, VendorRefund, Voucher};
use App\Services\AirpointsIntegrationService;
use App\Services\Reports\ProfitLossSummaryService;
use App\Services\Sales\SalesBookingCohortService;
use App\Services\SidebarPendingCounts;
use App\Services\TargetIncentiveService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Before/after evidence for Ride Completed restoration and first-time completion across the
 * dashboards, incentive report, financial reports and their XLSX/CSV downloads.
 *
 * Booking and approved payments are in November 2026; the correction happens in December 2026.
 * Set CRM_RIDE_PARITY_EVIDENCE_DIR to keep the per-endpoint diffs as JSON evidence.
 */
class RideCompletionReportingParityPostgresTest extends IsolatedWave2PostgresTestCase
{
    /** Screens and downloads whose currency amounts must not move when only the status is corrected. */
    private const FINANCIAL = [
        'pl_nov', 'pl_dec', 'pl_nov_xlsx', 'pl_nov_csv',
        'incentives_nov', 'incentives_dec', 'incentives_nov_xlsx', 'incentives_nov_csv',
        'sales_report_nov', 'sales_report_dec', 'sales_report_nov_xlsx', 'sales_report_nov_csv',
        'owner_nov', 'owner_dec', 'owner_custom', 'admin_report',
        'ride_status', 'ride_status_xlsx', 'ride_status_csv', 'sales_target_progress',
    ];

    private User $admin;
    private User $owner;
    private User $rep;

    protected function setUp(): void
    {
        parent::setUp();
        $reversals = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($reversals)) (require $reversals)->up();
        $this->admin = User::where('email', 'super-admin@wave1.invalid')->firstOrFail();
        $this->owner = $this->userWithRole(UserType::OWNER);
        $this->rep = $this->userWithRole(UserType::SALES_EXECUTIVE);
        $this->mock(AirpointsIntegrationService::class, fn ($mock) => $mock->shouldReceive('checkRideSynced')
            ->andReturn(['success' => true, 'synced' => true, 'point_claim_id' => 91]));
    }

    private function userWithRole(string $role): User
    {
        $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);
        return User::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Parity '.$role,
            'email' => 'parity-'.Str::random(10).'@wave1.invalid', 'password' => bcrypt('synthetic-only'),
            'status' => 1, 'user_type_id' => $type->id]);
    }

    private function freezeAt(string $moment): void
    {
        Carbon::setTestNow(Carbon::parse($moment, config('app.timezone')));
    }

    private function append(Lead $lead, int $status, array $attributes = []): LeadFollowup
    {
        return LeadFollowup::forceCreate($attributes + [
            'id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => $status, 'followed_by' => $this->admin->id,
            'followup_note' => 'Parity QA status '.$status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function approve(LeadFollowup $followup, float $amount): void
    {
        (new PaymentAuditTrail())->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id,
            'paid_amount' => $amount, 'payment_status' => PaymentAuditTrail::STATUS_APPROVED, 'paid_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer', 'created_by' => $this->admin->id])->saveQuietly();
    }

    /**
     * November booking: partial then full approved payment, voucher with vendor payable, a recorded
     * vendor payment, an invoice and a segment. 'completed' adds the original November completion.
     */
    private function booking(string $name, bool $completed, bool $fullyPaid = true): array
    {
        $this->freezeAt('2026-11-10 10:00:00');
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->forceFill(['id' => (string) Str::uuid(), 'representative_user_id' => $this->rep->id])->saveQuietly();
        $lead->client->forceFill(['name' => $name])->saveQuietly();
        $service = \App\Models\Service::where('service', 'Wave One Invoice QA')->first();
        $vendor = \App\Models\Vendor::where('email', 'invoice-vendor@wave1.invalid')->first();
        $ops = User::where('status', 1)->whereHas('userType', fn ($q) => $q->where('user_type', UserType::OPERATIONS_MANAGER))->first();
        if (!$service || !$vendor || !$ops) $this->markTestSkipped('QA seed lacks service, vendor or Operations user.');

        $partial = $this->append($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, [
            'total_amount' => 30000, 'service_amount' => 30000, 'discount_amount' => 0, 'pricing_revision' => true,
            'service_ids' => json_encode([(string) $service->id]),
        ]);
        $this->approve($partial, 10000);
        $voucher = Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'operation_team_user_id' => $ops->id, 'status' => 1]);
        $this->actingAs($this->admin)->post(route('admin.vouchers.store'), [
            'lead_id' => $lead->id, 'client_name' => $name, 'client_email' => $lead->client->email,
            'client_phone' => '9999990004', 'operation_team_user_id' => $ops->id,
            'services' => [['service_id' => $service->id, 'vendor_id' => $vendor->id, 'amount' => 30000, 'vendor_amount' => 20000]],
            'passengers' => [['name' => 'Parity Passenger', 'age' => 30]],
        ])->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));
        $vendorBooking = LeadVendorPayment::where('lead_id', $lead->id)->firstOrFail();
        VendorPayment::create(['lead_vendor_payment_id' => $vendorBooking->id, 'payment_method' => 'Bank Transfer',
            'paid_amount' => 15000, 'paid_date' => now()->toDateString(), 'status' => 1]);
        $ride = LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'from_place' => 'Parity Origin',
            'to_place' => 'Parity Destination', 'from_date' => Carbon::parse('2026-11-18 09:00'), 'to_date' => Carbon::parse('2026-11-18 10:00')]);
        if (!$fullyPaid) {
            return [$lead->fresh(), $ride, $voucher, $vendorBooking];
        }

        $this->freezeAt('2026-11-12 10:00:00');
        $full = $this->append($lead, LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, $partial->only([
            'total_amount', 'service_amount', 'discount_amount', 'pricing_revision', 'service_ids',
        ]));
        $this->approve($full, 20000);
        Invoice::create(['id' => (string) Str::uuid(), 'invoice_id' => 'INV-QA-PARITY-'.Str::random(6),
            'voucher_id' => $voucher->id, 'status' => 1]);

        if ($completed) {
            $this->freezeAt('2026-11-20 10:00:00');
            $this->append($lead, LeadFollowup::STATUS_RIDE_COMPLETED, $partial->only([
                'total_amount', 'service_amount', 'discount_amount', 'pricing_revision', 'service_ids',
            ]) + ['followup_note' => 'Ride has been completed successfully.']);
        }

        return [$lead->fresh(), $ride, $voucher, $vendorBooking];
    }

    private function cancelWithRefunds(Lead $lead, LeadRide $ride, LeadVendorPayment $vendorBooking): void
    {
        $this->freezeAt('2026-12-01 10:00:00');
        $cancelled = $this->append($lead, LeadFollowup::STATUS_CANCELLED);
        $refundId = (string) Str::uuid();
        DB::table('lead_refunds')->insert(['id' => $refundId, 'lead_followup_id' => $cancelled->id,
            'original_amount' => 30000, 'refund_amount' => 5000, 'refund_reason' => 'Parity cancellation',
            'status' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $settlementId = (string) Str::uuid();
        DB::table('customer_refund_settlements')->insert(['id' => $settlementId, 'lead_id' => $lead->id,
            'lead_followup_id' => $cancelled->id, 'lead_refund_id' => $refundId, 'approved_paid' => 30000,
            'cancellation_amount' => 25000, 'refund_due' => 5000, 'reason' => 'Parity cancellation',
            'assessed_by' => $this->admin->id, 'assessed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_refund_transactions')->insert(['id' => (string) Str::uuid(), 'settlement_id' => $settlementId,
            'request_id' => (string) Str::uuid(), 'amount' => 5000, 'refund_type' => 'Bank Transfer',
            'refund_date' => now()->toDateString(), 'refund_proof' => 'parity-proof.pdf',
            'created_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        VendorRefund::create(['lead_id' => $lead->id, 'lead_vendor_payment_id' => $vendorBooking->id,
            'vendor_id' => $vendorBooking->vendor_id, 'ride_id' => $ride->id, 'refund_amount' => 3000,
            'status' => VendorRefund::STATUS_COMPLETED, 'no_refund_required' => false, 'created_by' => $this->admin->id]);
    }

    private function laterFollowups(Lead $lead): void
    {
        $this->freezeAt('2026-12-02 10:00:00');
        $this->append($lead, LeadFollowup::STATUS_SALES_FOLLOW_UP, ['next_followup_date' => Carbon::parse('2026-12-08 12:00')]);
        $this->freezeAt('2026-12-03 10:00:00');
        $this->append($lead, LeadFollowup::STATUS_CLOSE_FOLLOW_UP, ['followup_note' => 'Parity closing remark']);
    }

    private function endpoints(Lead $lead): array
    {
        $nov = ['period' => 'monthly', 'month' => '2026-11'];
        $rideFilters = ['from_date' => '2026-11-01', 'to_date' => '2026-11-30', 'name' => $lead->client->name];
        $salesNov = ['year' => 2026, 'month' => 11];
        return [
            'pl_nov' => [$this->admin, route('admin.report.profit-loss', $nov)],
            'pl_dec' => [$this->admin, route('admin.report.profit-loss', ['period' => 'monthly', 'month' => '2026-12'])],
            'pl_nov_xlsx' => [$this->admin, route('admin.report.profit-loss.export', $nov + ['format' => 'xlsx'])],
            'pl_nov_csv' => [$this->admin, route('admin.report.profit-loss.export', $nov + ['format' => 'csv'])],
            'incentives_nov' => [$this->admin, route('admin.report.incentives', ['year' => 2026, 'month' => 11])],
            'incentives_dec' => [$this->admin, route('admin.report.incentives', ['year' => 2026, 'month' => 12])],
            'incentives_nov_xlsx' => [$this->admin, route('admin.report.incentives.download', ['year' => 2026, 'month' => 11, 'file_type' => 'excel'])],
            'incentives_nov_csv' => [$this->admin, route('admin.report.incentives.download', ['year' => 2026, 'month' => 11, 'file_type' => 'csv'])],
            'sales_report_nov' => [$this->admin, route('admin.report.sales', $salesNov)],
            'sales_report_dec' => [$this->admin, route('admin.report.sales', ['year' => 2026, 'month' => 12])],
            'sales_report_nov_xlsx' => [$this->admin, route('admin.report.sales.export', $salesNov + ['format' => 'xlsx'])],
            'sales_report_nov_csv' => [$this->admin, route('admin.report.sales.export', $salesNov + ['format' => 'csv'])],
            'sales_report_completed' => [$this->admin, route('admin.report.sales', $salesNov + ['status' => 5])],
            'sales_report_cancelled' => [$this->admin, route('admin.report.sales', $salesNov + ['status' => 2])],
            'admin_report' => [$this->admin, route('admin.report', ['from_date' => '2026-11-01', 'to_date' => '2026-12-31'])],
            'ride_status' => [$this->admin, route('admin.rides.ride-status', $rideFilters)],
            'ride_status_xlsx' => [$this->admin, route('admin.rides.ride-status.export', $rideFilters + ['format' => 'xlsx'])],
            'ride_status_csv' => [$this->admin, route('admin.rides.ride-status.export', $rideFilters + ['format' => 'csv'])],
            'owner_nov' => [$this->owner, route('admin.owner.dashboard', ['month' => '2026-11'])],
            'owner_dec' => [$this->owner, route('admin.owner.dashboard', ['month' => '2026-12'])],
            'owner_custom' => [$this->owner, route('admin.owner.dashboard', ['period' => 'custom', 'from_month' => '2026-11', 'to_month' => '2026-12'])],
            'sales_dashboard' => [$this->admin, route('admin.sales-dashboard')],
            'sales_overview' => [$this->admin, route('admin.sales-dashboard.overview-data', ['user_id' => $this->rep->id])],
            'sales_target_progress' => [$this->admin, route('admin.sales-dashboard.target-progress', ['user_id' => $this->rep->id, 'target_year' => 2026, 'target_month' => 11])],
            'sales_today_followups' => [$this->admin, route('admin.sales-dashboard.today-followups', ['user_id' => $this->rep->id])],
            'operations_home' => [$this->admin, route('admin.operations.dashboard')],
            'operations_index' => [$this->admin, route('admin.operations.index')],
            'kpi' => [$this->admin, route('admin.kpi.index')],
        ];
    }

    /** @return array<string, array{amounts: array, lines: array, numeric_cells?: array}> */
    private function capture(Lead $lead): array
    {
        $result = [];
        foreach ($this->endpoints($lead) as $label => [$user, $url]) {
            // PhpSpreadsheet's value binder is process-static and an export with a custom binder
            // leaves it set. Each production request is a new process, so start every download fresh.
            \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder());
            $response = $this->actingAs($user)->get($url);
            $this->assertSame(200, $response->getStatusCode(), $label.' '.$url);
            $result[$label] = $this->normalize($response->baseResponse);
        }
        $result['_services'] = ['lines' => [json_encode([
            'cohort_nov' => app(SalesBookingCohortService::class)->leadIdsForPeriod(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))->contains($lead->id),
            'cohort_dec' => app(SalesBookingCohortService::class)->leadIdsForPeriod(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))->contains($lead->id),
            'incentive_nov' => app(TargetIncentiveService::class)->ledgerForPeriod(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))->firstWhere('lead_id', (string) $lead->id),
            'incentive_dec' => app(TargetIncentiveService::class)->ledgerForPeriod(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))->firstWhere('lead_id', (string) $lead->id),
            'pl_nov' => app(ProfitLossSummaryService::class)->forPeriod(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')),
            'pl_dec' => app(ProfitLossSummaryService::class)->forPeriod(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')),
            'booking_profit' => app(ProfitLossSummaryService::class)->forFollowup(LeadFollowup::latestPricingSnapshot((string) $lead->id)->fresh()),
            'badges' => collect(['customer_refund', 'vendor_refund', 'account_vendor_refund'])
                ->mapWithKeys(fn ($key) => [$key => (new SidebarPendingCounts())->countFor($this->admin, $key)]),
        ])], 'amounts' => []];
        return $result;
    }

    private function normalize($response): array
    {
        if ($response instanceof BinaryFileResponse) {
            $path = $response->getFile()->getPathname();
            $sheet = IOFactory::load($path)->getActiveSheet();
            $lines = [];
            $amounts = [];
            $numericCells = [];
            $serialColumns = [];
            foreach ($sheet->getRowIterator() as $row) {
                $cells = [];
                $numericColumns = [];
                foreach ($row->getCellIterator() as $cell) {
                    $value = $cell->getValue();
                    // A row's serial number depends on its list position, not on money: leave it out.
                    if ($row->getRowIndex() === 1 && preg_match('/^(s\.?\s*no\.?|sr\.?\s*no\.?|serial)$/i', trim((string) $value))) {
                        $serialColumns[] = $cell->getColumn();
                    }
                    if (in_array($cell->getColumn(), $serialColumns, true)) {
                        continue;
                    }
                    $cells[] = (string) $value;
                    if ($cell->getDataType() === DataType::TYPE_NUMERIC) {
                        $numericColumns[] = $cell->getColumn();
                        $amounts[] = number_format((float) $value, 2, '.', '');
                    } elseif (is_string($value) && preg_match('/^-?[\d,]+\.\d{2}$/', trim($value))) {
                        $amounts[] = number_format((float) str_replace(',', '', $value), 2, '.', '');
                    }
                }
                $lines[] = implode(' | ', $cells);
                // Content-free: which columns are typed numeric per row (a status label may change; a money type may not).
                $numericCells[] = implode(',', $numericColumns);
            }
            sort($amounts);
            sort($numericCells);
            return ['lines' => $lines, 'amounts' => $amounts, 'numeric_cells' => $numericCells];
        }

        $content = (string) $response->getContent();
        if (str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            $text = json_encode(json_decode($content, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } else {
            $text = preg_replace('~<(script|style)\b.*?</\1>~is', ' ', $content);
            $text = html_entity_decode(strip_tags(preg_replace('~<[^>]+>~', "\n", $text)), ENT_QUOTES);
        }
        $lines = array_values(array_filter(array_map(fn ($line) => preg_replace('/\s+/u', ' ', trim($line)), preg_split('/\R/', $text))));
        preg_match_all('/-?\d{1,3}(?:,\d{2,3})*\.\d{2}\b|-?\d+\.\d{2}\b/', $text, $matches);
        $amounts = array_map(fn ($amount) => number_format((float) str_replace(',', '', $amount), 2, '.', ''), $matches[0]);
        sort($amounts);
        return ['lines' => $lines, 'amounts' => $amounts];
    }

    /** @param string[] $expectedChanges labels whose change is asserted separately by the scenario */
    private function compare(string $scenario, array $before, array $after, array $expectedChanges = []): array
    {
        $evidence = [];
        foreach ($before as $label => $snapshot) {
            $evidence[$label] = [
                'removed' => array_values(array_diff($snapshot['lines'], $after[$label]['lines'])),
                'added' => array_values(array_diff($after[$label]['lines'], $snapshot['lines'])),
                'amounts_equal' => $snapshot['amounts'] === $after[$label]['amounts'],
            ];
            if (isset($snapshot['numeric_cells'])) {
                $evidence[$label]['numeric_cells_equal'] = $snapshot['numeric_cells'] === $after[$label]['numeric_cells'];
            }
        }
        $dir = getenv('CRM_RIDE_PARITY_EVIDENCE_DIR');
        if ($dir && is_dir($dir)) {
            file_put_contents(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$scenario.'.json',
                json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        $failures = [];
        foreach (array_diff(self::FINANCIAL, $expectedChanges) as $label) {
            if (!$evidence[$label]['amounts_equal']) {
                $failures[] = $label.' amounts: removed='.json_encode(array_slice($evidence[$label]['removed'], 0, 12), JSON_UNESCAPED_UNICODE)
                    .' added='.json_encode(array_slice($evidence[$label]['added'], 0, 12), JSON_UNESCAPED_UNICODE);
            }
            if (($evidence[$label]['numeric_cells_equal'] ?? true) === false) {
                $failures[] = $label.' numeric XLSX cell types changed';
            }
        }
        $this->assertSame([], $failures, $scenario);
        return $evidence;
    }

    /** Asserts the exact amount movement of an endpoint whose change is an expected consequence of an existing rule. */
    private function assertAmountDelta(string $label, array $before, array $after, array $removed, array $added): void
    {
        $fmt = fn (array $values) => array_map(fn ($v) => number_format((float) $v, 2, '.', ''), $values);
        $expected = $before[$label]['amounts'];
        foreach ($fmt($removed) as $value) {
            $key = array_search($value, $expected, true);
            $this->assertNotFalse($key, $label.' expected '.$value.' before restoration');
            unset($expected[$key]);
        }
        $expected = array_merge(array_values($expected), $fmt($added));
        sort($expected);
        $this->assertSame($expected, $after[$label]['amounts'], $label.' amount delta');
    }

    private function assertServiceInvariants(array $before, array $after): void
    {
        $b = json_decode($before['_services']['lines'][0], true);
        $a = json_decode($after['_services']['lines'][0], true);
        $this->assertTrue($a['cohort_nov']);
        $this->assertFalse($a['cohort_dec']);
        $this->assertEquals($b['incentive_nov'], $a['incentive_nov']);
        $this->assertNull($a['incentive_dec']);
        $this->assertEquals($b['pl_nov'], $a['pl_nov']);
        $this->assertEquals($b['pl_dec'], $a['pl_dec']);
        $this->assertEquals($b['booking_profit'], $a['booking_profit']);
        $this->assertEquals($b['badges'], $a['badges']);
    }

    private function restore(Lead $lead, string $reason): void
    {
        $this->freezeAt('2026-12-08 11:00:00');
        $this->actingAs($this->admin)->postJson(route('admin.leads.follow-up.store', $lead), [
            'status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => $reason,
        ])->assertOk()->assertJsonPath('success', true);
    }

    public function test_restoration_from_cancelled_keeps_dashboards_reports_and_downloads_financially_unchanged(): void
    {
        [$lead, $ride, , $vendorBooking] = $this->booking('PARITY-CANCELLED-'.Str::random(6), true);
        $this->cancelWithRefunds($lead, $ride, $vendorBooking);
        $this->laterFollowups($lead);
        $this->freezeAt('2026-12-08 10:00:00');
        $before = $this->capture($lead);

        $this->restore($lead, 'Cancellation was recorded on the wrong booking');
        $after = $this->capture($lead);

        $evidence = $this->compare('restored-from-cancelled', $before, $after, ['owner_nov', 'owner_custom']);
        $this->assertServiceInvariants($before, $after);
        // Admin Report reads the latest pricing snapshot, so its amounts are already the booking's before
        // restoration and stay identical (compare() above asserts no amount moved).
        // Existing Owner analytics rule excludes currently-Cancelled bookings; the restored booking
        // returns to its original month (November), never to December. Needs business confirmation.
        $this->assertAmountDelta('owner_nov', $before, $after, [128000, 40000, 40000, 14.81, 1.28, 1.28, 1.28], [153000, 70000, 70000, 18.52, 1.53, 1.53, 1.53]);
        $this->assertAmountDelta('owner_custom', $before, $after,
            [200000, 96000, -2000, -2.08, 25.81, 2.00, 2.00, 2.00], [225000, 126000, 28000, 22.22, 29.03, 2.25, 2.25, 2.25]);
        // Refund history stays visible on the Ride Status card after restoration (display only).
        foreach (['Due ₹12,000.00', 'Assessed ₹5,000.00', 'Paid ₹5,000.00', 'Outstanding ₹0.00'] as $line) {
            $this->assertContains($line, $after['ride_status']['lines'], 'restored card hides '.$line);
        }
        $this->assertDatabaseMissing('ride_completion_work', ['lead_id' => $lead->id]);
        $this->assertContains('Ride Completed', array_merge(...array_map(
            fn ($line) => array_map('trim', explode('|', $line)), $after['ride_status_csv']['lines'])));
        $this->assertNotEmpty($evidence);
    }

    public function test_restoration_from_active_keeps_dashboards_reports_and_downloads_financially_unchanged(): void
    {
        [$lead] = $this->booking('PARITY-ACTIVE-'.Str::random(6), true);
        $this->freezeAt('2026-12-01 10:00:00');
        $this->append($lead, LeadFollowup::STATUS_ACTIVE);
        $this->laterFollowups($lead);
        $this->freezeAt('2026-12-08 10:00:00');
        $before = $this->capture($lead);

        $this->restore($lead, 'Active was selected by mistake');
        $after = $this->capture($lead);

        // No endpoint may move an amount, the Admin Report included (it reads the latest pricing snapshot).
        $this->compare('restored-from-active', $before, $after, []);
        $this->assertServiceInvariants($before, $after);
        $this->assertDatabaseMissing('ride_completion_work', ['lead_id' => $lead->id]);
    }

    public function test_first_time_completion_keeps_financial_amounts_and_reporting_month(): void
    {
        [$lead, , $voucher] = $this->booking('PARITY-FIRST-'.Str::random(6), false);
        $this->freezeAt('2026-12-08 10:00:00');
        $before = $this->capture($lead);

        $this->freezeAt('2026-12-08 11:00:00');
        $this->actingAs($this->admin)->postJson(route('admin.leads.follow-up.store', $lead), [
            'status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Ride flown as booked',
        ])->assertOk()->assertJsonPath('success', true);
        $after = $this->capture($lead);

        $this->compare('first-time-completion', $before, $after);
        $this->assertServiceInvariants($before, $after);
        $this->assertSame(1, Invoice::where('voucher_id', $voucher->id)->count());
        $this->assertDatabaseHas('ride_completion_work', ['lead_id' => $lead->id]);
    }

    // ---------------------------------------------------------------------------------------------
    // Global consistency: one booking, the same metric on every screen and export that shows it.
    // ---------------------------------------------------------------------------------------------

    public static function bookingKinds(): array
    {
        return array_combine($kinds = ['partial', 'full', 'completed', 'sales_and_close_followups', 'multi_segment',
            'cancelled_with_refunds', 'restored_from_cancelled', 'first_time_completion'], array_map(fn ($k) => [$k], $kinds));
    }

    private static function money(?string $value): float
    {
        return round((float) preg_replace('/[^\d.\-]/', '', (string) $value), 2);
    }

    /** Header => value for the export row whose client name matches. */
    private function exportRow(string $url, string $name): array
    {
        \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder());
        $response = $this->actingAs($this->admin)->get($url);
        $this->assertSame(200, $response->getStatusCode(), $url);
        $rows = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false);
        $header = array_map(fn ($h) => trim((string) $h), array_shift($rows));
        $matches = array_values(array_filter($rows, fn ($row) => in_array($name, array_map('strval', $row), true)));
        $this->assertCount(1, $matches, 'one export row for '.$name.' in '.$url);
        return array_combine($header, array_slice(array_pad($matches[0], count($header), null), 0, count($header)));
    }

    /** Header => cell text for the screen table row whose cells mention the client name. */
    private function tableRow(string $url, string $name): array
    {
        $html = $this->actingAs($this->admin)->get($url)->getContent();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        $row = $xpath->query('//tr[td[contains(normalize-space(.), "'.$name.'")]]')->item(0);
        $this->assertNotNull($row, 'screen row for '.$name.' in '.$url);
        $table = $xpath->query('ancestor::table[1]', $row)->item(0);
        $headers = array_map(fn ($th) => trim(preg_replace('/\s+/u', ' ', $th->textContent)), iterator_to_array($xpath->query('.//thead//th', $table)));
        $cells = array_map(fn ($td) => trim(preg_replace('/\s+/u', ' ', $td->textContent)), iterator_to_array($xpath->query('./td', $row)));
        return array_combine($headers, array_slice(array_pad($cells, count($headers), ''), 0, count($headers)));
    }

    /** @dataProvider bookingKinds */
    public function test_same_booking_metrics_are_consistent_across_modules_and_exports(string $kind): void
    {
        $name = 'CONSIST-'.strtoupper($kind).'-'.Str::random(4);
        [$lead, $ride, , $vendorBooking] = $this->booking($name, in_array($kind, ['completed', 'cancelled_with_refunds', 'restored_from_cancelled'], true), $kind !== 'partial');
        if ($kind === 'multi_segment') {
            LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'from_place' => 'Parity Destination',
                'to_place' => 'Parity Origin', 'from_date' => Carbon::parse('2026-11-25 09:00'), 'to_date' => Carbon::parse('2026-11-25 10:00')]);
        }
        if (in_array($kind, ['cancelled_with_refunds', 'restored_from_cancelled'], true)) {
            $this->cancelWithRefunds($lead, $ride, $vendorBooking);
        }
        if (in_array($kind, ['sales_and_close_followups', 'cancelled_with_refunds', 'restored_from_cancelled'], true)) {
            $this->laterFollowups($lead);
        }
        if ($kind === 'restored_from_cancelled') {
            $this->restore($lead, 'Cancellation was recorded on the wrong booking');
        }
        if ($kind === 'first_time_completion') {
            $this->freezeAt('2026-12-08 11:00:00');
            $this->actingAs($this->admin)->postJson(route('admin.leads.follow-up.store', $lead), [
                'status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Ride flown as booked',
            ])->assertOk()->assertJsonPath('success', true);
        }
        $this->freezeAt('2026-12-08 12:00:00');
        $lead = $lead->fresh();

        // Approved definitions (services), then each consumer.
        $total = round((float) LeadFollowup::latestPricingSnapshot((string) $lead->id)->total_amount, 2);
        $received = round((float) PaymentAuditTrail::whereIn('lead_followup_id', $lead->leadFollowups()->pluck('id'))
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)->sum('paid_amount'), 2);
        $balance = max(0.0, round($total - $received, 2));
        $businessStatus = app(\App\Services\LeadStatusTransitionService::class)->displayedBusinessStatus($lead);
        $observed = ['kind' => $kind, 'business_status' => $businessStatus, 'total' => $total, 'received' => $received, 'balance' => $balance];

        $sales = $this->exportRow(route('admin.report.sales.export', ['year' => 2026, 'month' => 11, 'format' => 'xlsx']), $name);
        $observed['sales_report'] = $sales;
        $this->assertSame($total, self::money($sales['Total Customer Amount']), 'Sales Report total');
        $this->assertSame($received, self::money($sales['Customer Received Amount']), 'Sales Report received');
        $this->assertSame($balance, self::money($sales['Customer Balance (Signed)']), 'Sales Report balance');
        // Existing definitions: Paid Date = first approved payment; Booking Date = latest status follow-up, which a
        // historical restoration must not move.
        $this->assertSame('2026-11-10', Carbon::parse((string) $sales['Paid Date'])->toDateString(), 'paid date');
        if ($kind === 'restored_from_cancelled') {
            $this->assertNotSame('2026-12-08', Carbon::parse((string) $sales['Booking Date'])->toDateString(), 'restoration must not move the booking date');
        }
        // Screen and export show the same row.
        $screen = $this->tableRow(route('admin.report.sales', ['year' => 2026, 'month' => 11]), $name);
        $observed['sales_report_screen'] = $screen;
        foreach (['Customer Received Amount', 'Customer Balance (Signed)', 'Total Customer Amount', 'Sales Amount'] as $column) {
            $this->assertSame(self::money($sales[$column]), self::money($screen[$column]), 'Sales Report screen vs export: '.$column);
        }
        // Screen and export select rows by LeadFollowup::SALES_REPORT_ROW_STATUSES, so a later Sales or Close
        // Follow-up never moves the Booking Date of either.
        foreach (['Paid Date', 'Booking Date'] as $column) {
            $this->assertSame(Carbon::parse((string) $sales[$column])->toDateString(), Carbon::parse($screen[$column])->toDateString(), 'Sales Report screen vs export: '.$column);
        }
        if (in_array($kind, ['sales_and_close_followups', 'cancelled_with_refunds', 'restored_from_cancelled'], true)) {
            $this->assertNotSame('2026-12-02', Carbon::parse((string) $sales['Booking Date'])->toDateString(), 'Sales Follow-up must not be the booking date');
        }
        $this->assertNotContains($sales['Ride Status'], ['Sales Follow-up', 'Close Follow-up'], 'Sales Report ride status is a business status');
        // CSV carries the same row as Excel.
        $salesCsv = $this->exportRow(route('admin.report.sales.export', ['year' => 2026, 'month' => 11, 'format' => 'csv']), $name);
        $observed['sales_report_csv'] = $salesCsv;
        foreach (['Customer Received Amount', 'Customer Balance (Signed)', 'Total Customer Amount', 'Refund Amount', 'Sales Amount'] as $column) {
            $this->assertSame(self::money((string) $sales[$column]), self::money((string) $salesCsv[$column]), 'Sales Report xlsx vs csv: '.$column);
        }
        foreach (['Paid Date', 'Booking Date'] as $column) {
            $this->assertSame(Carbon::parse((string) $sales[$column])->toDateString(), Carbon::parse((string) $salesCsv[$column])->toDateString(), 'Sales Report xlsx vs csv: '.$column);
        }
        $this->assertSame((string) $sales['Ride Status'], (string) $salesCsv['Ride Status'], 'Sales Report xlsx vs csv: Ride Status');
        $this->assertSame(self::money($sales['Refund Amount']), self::money($screen['Legacy Processed Customer Refund Amount']), 'Sales Report refund');
        $this->assertStringStartsWith('2026-11-18', (string) $sales['Service Date'], 'first segment is the service date');

        $rides = $this->exportRow(route('admin.rides.ride-status.export', ['from_date' => '2026-11-01', 'to_date' => '2026-11-30',
            'name' => $name, 'format' => 'xlsx']), $name);
        $observed['ride_status'] = $rides;
        [$rideReceived, $rideTotal] = array_map([self::class, 'money'], explode('/', (string) $rides['Customer Received Amount / Total Customer Amount']));
        $this->assertSame([$received, $total], [$rideReceived, $rideTotal], 'Ride Status received / total');
        $this->assertSame($balance, self::money($rides['Pending Amount']), 'Ride Status balance');

        $page = $this->actingAs($this->admin)->get(route('admin.leads.follow-up.create', $lead));
        $page->assertOk();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $pending = $dom->getElementById('pending_amount_value');
        $this->assertNotNull($pending, 'Add Follow-up pending amount field');
        $observed['add_followup_pending'] = $pending->getAttribute('value');
        $this->assertSame($balance, self::money($pending->getAttribute('value')), 'Add Follow-up Pending Amount');

        $admin = $this->tableRow(route('admin.report', ['from_date' => '2026-11-01', 'to_date' => '2026-12-31']), $name);
        $observed['admin_report'] = ['Pending Amount' => $admin['Pending Amount'] ?? null, 'Total Customer Amount' => $admin['Total Customer Amount'] ?? null,
            'Status' => $admin['Status'] ?? null];
        // Admin Report reads the latest pricing snapshot, so an unpriced cancellation keeps the booking total.
        $this->assertSame($total, self::money($admin['Total Customer Amount']), 'Admin Report total');
        $this->assertSame($balance, self::money($admin['Pending Amount']), 'Admin Report pending amount');

        $cohort = app(SalesBookingCohortService::class);
        $this->assertTrue($cohort->leadIdsForPeriod(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))->contains($lead->id), 'November reporting month');
        $this->assertFalse($cohort->leadIdsForPeriod(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))->contains($lead->id), 'never moves to December');

        $dir = getenv('CRM_RIDE_PARITY_EVIDENCE_DIR');
        if ($dir && is_dir($dir)) {
            file_put_contents(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'consistency-'.$kind.'.json',
                json_encode($observed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }
}
