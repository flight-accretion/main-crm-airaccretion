<?php

namespace Tests\Feature;

use App\Http\Controllers\TargetController;
use App\Models\PaymentAuditTrail;
use App\Models\Target;
use App\Models\User;
use App\Services\Sales\SalesAchievementService;
use App\Services\Sales\SalesBookingCohortService;
use App\Services\TargetIncentiveService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Incentive Eligibility Slab: booking cohort and reversal rules (QA 7-8) and
 * cross-screen/export parity (QA 10-11) on isolated in-memory SQLite data.
 * Reuses the TargetIncentiveReportTest fixtures: the sales person has one
 * October booking (gross 1000, fee 10%, refund 100 => 800) paid in two
 * approved installments, target slab 500, individual multiplier 0.002.
 */
class IncentiveEligibilitySlabTest extends TargetIncentiveReportTest
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('customer_payment_reversals', function (Blueprint $table) {
            $table->string('id')->primary(); $table->string('payment_audit_id'); $table->string('lead_id')->nullable();
            $table->decimal('amount', 15, 2)->default(0); $table->timestamp('created_at')->nullable();
        });
        // HTML Sales Report reads pending transfers; none exist in these fixtures.
        Schema::create('lead_transfers', function (Blueprint $table) {
            $table->string('id')->primary(); $table->string('lead_id'); $table->string('status');
            foreach (['from_user_id', 'to_user_id', 'requested_by'] as $column) $table->string($column)->nullable();
            $table->timestamps();
        });
    }

    private function salesLead(): string
    {
        return DB::table('leads')->where('representative_user_id', User::where('name', '=Sales Person')->value('id'))->value('id');
    }

    private function salesId(): string
    {
        return User::where('name', '=Sales Person')->value('id');
    }

    private function paymentsFor(string $leadId)
    {
        return PaymentAuditTrail::withReversed()->whereHas('leadFollowup', fn ($q) => $q->where('lead_id', $leadId))->orderBy('id')->get();
    }

    private function reverse(PaymentAuditTrail $payment, string $leadId): void
    {
        DB::table('customer_payment_reversals')->insert(['id' => (string) Str::uuid(), 'payment_audit_id' => $payment->id,
            'lead_id' => $leadId, 'amount' => $payment->paid_amount, 'created_at' => '2026-10-20 10:00:00']);
    }

    private function october(): array
    {
        return [Carbon::create(2026, 10, 1), Carbon::create(2026, 10, 31)];
    }

    private function pageIncentive(string $personId): array
    {
        $actor = User::findOrFail('hr'); auth()->setUser($actor);
        $request = Request::create('/admin/targets/incentives', 'GET', ['year' => 2026, 'month' => 10, 'person_id' => $personId]);
        $request->setUserResolver(fn () => $actor); $request->setLaravelSession(app('session.store')); app()->instance('request', $request);
        return collect((new TargetController(new TargetIncentiveService()))->incentives($request)->getData()['rows'])->firstWhere('id', $personId);
    }

    public function test_full_reversal_contributes_zero_but_keeps_history_and_cohort(): void
    {
        $lead = $this->salesLead();
        $this->assertSame(1.6, $this->pageIncentive($this->salesId())['incentive']);

        // QA 8: reversal before finalization recalculates the current entitlement.
        foreach ($this->paymentsFor($lead) as $payment) $this->reverse($payment, $lead);
        [$from, $to] = $this->october();

        $this->assertSame(0.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 10));
        $this->assertFalse((new TargetIncentiveService())->ledger(2026, 10)->contains('lead_id', $lead));
        $row = $this->pageIncentive($this->salesId());
        $this->assertSame(0.0, $row['incentive']);
        $this->assertSame('below_slab', $row['eligibility']['status']);
        // Historical audit and cohort attribution are retained.
        $this->assertTrue(app(SalesBookingCohortService::class)->leadIdsForPeriod($from, $to)->contains($lead));
        $this->assertFalse(app(SalesBookingCohortService::class)->effectiveLeadIdsForPeriod($from, $to)->contains($lead));
        $this->assertSame(2, $this->paymentsFor($lead)->count());
    }

    public function test_partial_reversal_keeps_one_booking_in_original_month(): void
    {
        $lead = $this->salesLead();
        $this->reverse($this->paymentsFor($lead)->first(), $lead);
        [$from, $to] = $this->october();
        $this->assertSame(1, app(SalesBookingCohortService::class)->effectiveLeadIdsForPeriod($from, $to)->filter(fn ($id) => $id === $lead)->count());
        $this->assertSame(800.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 10));
        $this->assertSame(1.6, $this->pageIncentive($this->salesId())['incentive']);
    }

    public function test_surviving_later_installment_keeps_original_booking_month(): void
    {
        $lead = $this->salesLead();
        $payments = $this->paymentsFor($lead);
        // Second installment moves to November and survives; the October installment is reversed.
        DB::table('payment_audit_trail')->where('id', $payments[1]->id)->update(['paid_date' => '2026-11-05']);
        $this->reverse($payments[0], $lead);

        [$from, $to] = $this->october();
        $cohort = app(SalesBookingCohortService::class);
        $this->assertTrue($cohort->effectiveLeadIdsForPeriod($from, $to)->contains($lead));
        $this->assertFalse($cohort->effectiveLeadIdsForPeriod(Carbon::create(2026, 11, 1), Carbon::create(2026, 11, 30))->contains($lead));
        $this->assertSame(800.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 10));
        $this->assertSame(0.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 11));
    }

    public function test_replacement_payment_after_full_reversal_restores_one_booking(): void
    {
        $lead = $this->salesLead();
        foreach ($this->paymentsFor($lead) as $payment) $this->reverse($payment, $lead);
        $followup = DB::table('lead_followups')->where('lead_id', $lead)->value('id');
        DB::table('payment_audit_trail')->insert(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup,
            'payment_status' => PaymentAuditTrail::STATUS_APPROVED, 'paid_amount' => 1000, 'paid_date' => '2026-10-25']);

        [$from, $to] = $this->october();
        $this->assertSame([$lead], app(SalesBookingCohortService::class)->effectiveLeadIdsForPeriod($from, $to)
            ->filter(fn ($id) => $id === $lead)->values()->all());
        $this->assertSame(800.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 10));
        $this->assertSame(1.6, $this->pageIncentive($this->salesId())['incentive']);
    }

    public function test_batch_primed_achievement_equals_per_user_achievement(): void
    {
        $this->sale('manager', 300, 0, 0);
        [$from, $to] = $this->october();
        $ids = [$this->salesId(), User::where('name', 'Manager Person')->value('id'), User::where('name', 'Operations Person')->value('id')];
        $batch = app(SalesAchievementService::class)->amountsByUserForPeriod($from, $to, $ids);
        foreach ($ids as $id) {
            $this->assertSame(app(SalesAchievementService::class)->amountForUsers([$id], 2026, 10), $batch[$id]);
        }
    }

    public function test_earned_incentive_matches_across_targets_page_account_report_csv_and_xlsx(): void
    {
        $person = $this->salesId();
        $target = Target::where('sales_executive_id', $person)->firstOrFail();
        $targets = (new TargetIncentiveService())->forTarget($target)['incentive'];
        $page = $this->pageIncentive($person)['incentive'];

        DB::table('user_types')->insert(['id' => 'accounts', 'user_type' => \App\Models\UserType::ACCOUNTS_MANAGER]);
        $account = User::create(['name' => 'Accounts Person', 'user_type_id' => 'accounts', 'status' => 1]);
        auth()->setUser($account);
        $request = Request::create('/admin/report/incentives', 'GET', ['year' => 2026, 'month' => 10, 'person_id' => $person]);
        $request->setUserResolver(fn () => $account); app()->instance('request', $request);
        $accounts = collect((new TargetController(new TargetIncentiveService()))->accountIncentives($request)->getData()['rows'])->firstWhere('id', $person)['incentive'];

        $rows = $this->csv($person);
        $csv = (float) end($rows)[21];

        $path = tempnam(sys_get_temp_dir(), 'slab-parity-');
        try {
            file_put_contents($path, $this->download('excel', $person));
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $summary = $book->getSheetByName('Employee Summary');
            $xlsx = null; $slabStatus = null;
            foreach (range(2, $summary->getHighestDataRow()) as $r) {
                if ($summary->getCell('A' . $r)->getValue() === '=Sales Person' || $summary->getCell('A' . $r)->getValue() === "'=Sales Person") {
                    $xlsx = (float) $summary->getCell('K' . $r)->getValue();
                    $slabStatus = $summary->getCell('W' . $r)->getValue();
                    $this->assertSame(500.0, (float) $summary->getCell('U' . $r)->getValue());
                    $this->assertSame(800.0, (float) $summary->getCell('V' . $r)->getValue());
                }
            }
            $book->disconnectWorksheets();
        } finally { @unlink($path); }

        $this->assertSame([1.6, 1.6, 1.6, 1.6, 1.6], [$targets, $page, $accounts, $csv, $xlsx]);
        $this->assertSame('Slab reached', $slabStatus);
    }

    public function test_targets_and_incentive_pages_render_slab_status(): void
    {
        // Minimal stand-in for the admin layout so only the page body renders.
        $layouts = sys_get_temp_dir() . '/slab-layout-' . Str::random(8);
        mkdir($layouts . '/admin/layouts', 0777, true);
        file_put_contents($layouts . '/admin/layouts/header.blade.php', "@yield('content')");
        app('view')->getFinder()->prependLocation($layouts);
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        try {
            Target::where('sales_executive_id', User::where('name', 'Manager Person')->value('id'))->update(['incentive_eligibility_slab_amount' => null]);
            $actor = User::findOrFail('hr'); auth()->setUser($actor);
            $request = Request::create('/admin/targets/incentives', 'GET', ['year' => 2026, 'month' => 10]);
            $request->setUserResolver(fn () => $actor); $request->setLaravelSession(app('session.store')); app()->instance('request', $request);
            $html = (new TargetController(new TargetIncentiveService()))->incentives($request)->render();
            $this->assertStringContainsString('data-incentive-eligibility="unlocked"', $html);
            $this->assertStringContainsString('data-incentive-eligibility="below_slab"', $html);
            $this->assertStringContainsString('data-incentive-eligibility="missing_slab"', $html);
            $this->assertStringContainsString('Slab not configured - review required', $html);

            $request = Request::create('/admin/targets', 'GET', ['year' => 2026, 'month' => 10]);
            $request->setUserResolver(fn () => $actor); $request->setLaravelSession(app('session.store')); app()->instance('request', $request);
            $html = (new TargetController(new TargetIncentiveService()))->index($request)->render();
            $this->assertStringContainsString('name="incentive_eligibility_slab_amount"', $html);
            $this->assertStringContainsString('Slab not set', $html);
            $this->assertStringContainsString('Slab reached', $html);
        } finally {
            @unlink($layouts . '/admin/layouts/header.blade.php'); @rmdir($layouts . '/admin/layouts'); @rmdir($layouts . '/admin'); @rmdir($layouts);
        }
    }

    private function htmlSalesLeadIds(int $month, int $year = 2026): array
    {
        $actor = User::findOrFail('super'); auth()->setUser($actor);
        $request = Request::create('/admin/report/sales', 'GET', ['year' => $year, 'month' => $month]);
        $request->setUserResolver(fn () => $actor); $request->setLaravelSession(app('session.store')); app()->instance('request', $request);
        return collect(app(\App\Http\Controllers\ReportController::class)->salesReport($request)->getData()['salesData'])
            ->pluck('lead_id')->map(fn ($id) => (string) $id)->sort()->values()->all();
    }

    private function exportRows(int $month, int $year = 2026): \Illuminate\Support\Collection
    {
        return collect(iterator_to_array((new \App\Exports\SalesReportExport(['year' => $year, 'month' => $month]))->generator(), false));
    }

    /** Incentive download for any period (the parent helper is fixed to 2026). */
    private function incentiveDownload(int $year, int $month, string $type, ?string $person = null): string
    {
        auth()->setUser(User::findOrFail('hr'));
        $request = Request::create('/admin/targets/download-incentive', 'GET', ['year' => $year, 'month' => $month, 'file_type' => $type, 'person_id' => $person]);
        $request->setUserResolver(fn () => auth()->user()); app()->instance('request', $request);
        $response = (new TargetController(new TargetIncentiveService()))->downloadIncentive($request);
        ob_start(); try { $response->sendContent(); return ob_get_contents(); } finally { ob_end_clean(); }
    }

    /**
     * Earned incentive of one person from the incentive CSV (TOTAL row) and the
     * XLSX Employee Summary, plus whether the booking client is in each detail.
     *
     * @return array{csv: float, xlsx: ?float, csv_has_sale: bool, xlsx_has_sale: bool, csv_sale_count: int}
     */
    private function incentiveExports(int $year, int $month, string $person, string $client = 'Client sales'): array
    {
        $stream = fopen('php://temp', 'r+'); fwrite($stream, $this->incentiveDownload($year, $month, 'csv', $person)); rewind($stream);
        $rows = []; while (($row = fgetcsv($stream)) !== false) $rows[] = $row; fclose($stream);
        $detail = collect(array_slice($rows, 1, -1));

        $path = tempnam(sys_get_temp_dir(), 'slab-export-');
        try {
            file_put_contents($path, $this->incentiveDownload($year, $month, 'excel', $person));
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $xlsx = null;
            $summary = $book->getSheetByName('Employee Summary');
            foreach (range(2, $summary->getHighestDataRow()) as $r) {
                if (in_array($summary->getCell('A' . $r)->getValue(), ['=Sales Person', "'=Sales Person"], true)) {
                    $xlsx = (float) $summary->getCell('K' . $r)->getValue();
                }
            }
            $xlsxHasSale = collect($book->getSheetByName('Sales Detail')->toArray())->pluck(0)->contains($client);
            $book->disconnectWorksheets();
        } finally { @unlink($path); }

        return ['csv' => (float) end($rows)[21], 'xlsx' => $xlsx, 'csv_has_sale' => $detail->contains(0, $client),
            'xlsx_has_sale' => $xlsxHasSale, 'csv_sale_count' => $detail->where(0, $client)->count()];
    }

    public function test_sales_report_html_csv_xlsx_keep_original_month_when_only_a_later_receipt_survives(): void
    {
        // October first receipt reversed; the surviving receipt is dated November.
        $lead = $this->salesLead();
        $payments = $this->paymentsFor($lead);
        DB::table('payment_audit_trail')->where('id', $payments[1]->id)->update(['paid_date' => '2026-11-05']);
        $this->reverse($payments[0], $lead);

        $october = $this->exportRows(10);
        $this->assertTrue($october->contains('lead_id', $lead), 'October CSV/XLSX source keeps the booking');
        $row = $october->firstWhere('lead_id', $lead);
        $this->assertSame('05-11-2026', $row->paid_date, 'shows the surviving receipt date');
        $this->assertEquals(500, $row->received_amount, 'effective cash is the surviving receipt only');
        $this->assertSame(1, $october->where('lead_id', $lead)->count());
        $this->assertFalse($this->exportRows(11)->contains('lead_id', $lead), 'no second booking in November');

        // HTML and export list the same bookings for both months.
        $this->assertSame($october->pluck('lead_id')->sort()->values()->all(), $this->htmlSalesLeadIds(10));
        $this->assertSame($this->exportRows(11)->pluck('lead_id')->sort()->values()->all(), $this->htmlSalesLeadIds(11));

        // CSV and XLSX downloads include it and the incentive workbook still reconciles.
        $rows = $this->csv();
        $csv = collect(array_slice($rows, 1, -1))->firstWhere(0, 'Client sales');
        $this->assertNotNull($csv);
        $paidDateColumn = array_search('Paid Date', $rows[0], true);
        $this->assertNotFalse($paidDateColumn);
        $this->assertSame('05-11-2026', $csv[$paidDateColumn]);
        $this->assertSame(500.0, $this->amount($csv[array_search('Customer Received Amount', $rows[0], true)]));
        $path = tempnam(sys_get_temp_dir(), 'parity-');
        try {
            file_put_contents($path, $this->download('excel'));
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $names = collect($book->getSheetByName('Sales Detail')->toArray())->pluck(0);
            $this->assertTrue($names->contains('Client sales'));
            $book->disconnectWorksheets();
        } finally { @unlink($path); }

        // Incentive exports: the October booking still earns its incentive, exactly once.
        $exports = $this->incentiveExports(2026, 10, $this->salesId());
        $this->assertSame(1.6, $exports['csv']);
        $this->assertSame(1.6, $exports['xlsx']);
        $this->assertSame(1, $exports['csv_sale_count']);
        $this->assertTrue($exports['xlsx_has_sale']);
        $this->assertSame(1, (new TargetIncentiveService())->ledger(2026, 10)->where('lead_id', $lead)->count());
        $this->assertFalse((new TargetIncentiveService())->ledger(2026, 11)->contains('lead_id', $lead));
    }

    public function test_fully_reversed_booking_is_absent_from_html_and_exports(): void
    {
        $lead = $this->salesLead();
        foreach ($this->paymentsFor($lead) as $payment) $this->reverse($payment, $lead);
        $this->assertFalse($this->exportRows(10)->contains('lead_id', $lead));
        $this->assertNotContains($lead, $this->htmlSalesLeadIds(10));
        $this->assertNull(collect(array_slice($this->csv(), 1, -1))->firstWhere(0, 'Client sales'));
    }

    public function test_locked_target_exports_zero_without_breaking_reconciliation(): void
    {
        Target::where('sales_executive_id', $this->salesId())->update(['incentive_eligibility_slab_amount' => 800.01]);
        $rows = $this->csv($this->salesId());
        $this->assertSame(3, count($rows));
        $this->assertSame(800.0, $this->amount($rows[1][7]));
        $this->assertSame(0.0, (float) end($rows)[21]);
        $this->assertSame(0.0, $this->pageIncentive($this->salesId())['incentive']);
    }

    /* ---------------- Sales Report paid-date parity (HTML = CSV = XLSX) ---------------- */

    /** @return array<string, string> lead_id => Paid Date shown by the HTML Sales Report */
    private function htmlPaidDates(array $filters): array
    {
        $actor = User::findOrFail('super'); auth()->setUser($actor);
        $request = Request::create('/admin/report/sales', 'GET', $filters);
        $request->setUserResolver(fn () => $actor); $request->setLaravelSession(app('session.store')); app()->instance('request', $request);
        return collect(app(\App\Http\Controllers\ReportController::class)->salesReport($request)->getData()['salesData'])
            ->mapWithKeys(fn ($row) => [(string) $row->lead_id => $row->paid_date])->sortKeys()->all();
    }

    /** @return array<string, string> lead_id => Paid Date in the CSV/XLSX export rows */
    private function exportPaidDates(array $filters): array
    {
        return collect(iterator_to_array((new \App\Exports\SalesReportExport($filters))->generator(), false))
            ->mapWithKeys(fn ($row) => [(string) $row->lead_id => $row->paid_date])->sortKeys()->all();
    }

    private function assertPaidDateParity(array $filters, string $label): array
    {
        $html = $this->htmlPaidDates($filters);
        $export = $this->exportPaidDates($filters);
        $this->assertSame($html, $export, $label . ': HTML and CSV/XLSX show the same bookings and Paid Date');
        return $export;
    }

    public function test_paid_date_is_identical_in_html_csv_and_xlsx_for_every_filter_shape(): void
    {
        $lead = $this->salesLead();
        $payments = $this->paymentsFor($lead);
        // Two surviving receipts in the same month: 03-10 and 20-10.
        DB::table('payment_audit_trail')->where('id', $payments[1]->id)->update(['paid_date' => '2026-10-20']);

        foreach ([['year' => 2026, 'month' => 10], ['year' => 2026], []] as $filters) {
            $dates = $this->assertPaidDateParity($filters, json_encode($filters));
            $this->assertSame('03-10-2026', $dates[$lead] ?? null, json_encode($filters) . ': first surviving receipt');
        }

        // First receipt reversed: the next surviving receipt (same month) is shown; cohort month unchanged.
        $this->reverse($payments[0], $lead);
        foreach ([['year' => 2026, 'month' => 10], ['year' => 2026], []] as $filters) {
            $dates = $this->assertPaidDateParity($filters, 'reversed ' . json_encode($filters));
            $this->assertSame('20-10-2026', $dates[$lead] ?? null);
        }
        $this->assertArrayNotHasKey($lead, $this->assertPaidDateParity(['year' => 2026, 'month' => 11], 'november'));

        // CSV and XLSX downloads carry the same date, and the incentive workbook reconciles.
        $rows = $this->csv();
        $paid = array_search('Paid Date', $rows[0], true);
        $this->assertSame('20-10-2026', collect(array_slice($rows, 1, -1))->firstWhere(0, 'Client sales')[$paid]);
        $path = tempnam(sys_get_temp_dir(), 'paid-date-');
        try {
            file_put_contents($path, $this->download('excel'));
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $detail = $book->getSheetByName('Sales Detail')->toArray();
            $column = array_search('Paid Date', $detail[0], true);
            $this->assertSame('20-10-2026', collect($detail)->firstWhere(0, 'Client sales')[$column]);
            $book->disconnectWorksheets();
        } finally { @unlink($path); }
        $exports = $this->incentiveExports(2026, 10, $this->salesId());
        $this->assertSame([1.6, 1.6, 1], [$exports['csv'], $exports['xlsx'], $exports['csv_sale_count']]);
    }

    public function test_paid_date_parity_cross_month_and_cross_year(): void
    {
        $lead = $this->salesLead();
        $payments = $this->paymentsFor($lead);
        DB::table('payment_audit_trail')->where('id', $payments[1]->id)->update(['paid_date' => '2026-11-05']);
        $this->reverse($payments[0], $lead);
        foreach ([['year' => 2026, 'month' => 10], ['year' => 2026, 'month' => 11], ['year' => 2026], []] as $filters) {
            $this->assertPaidDateParity($filters, 'cross-month ' . json_encode($filters));
        }
        $this->assertSame('05-11-2026', $this->exportPaidDates(['year' => 2026, 'month' => 10])[$lead]);

        DB::table('payment_audit_trail')->where('id', $payments[0]->id)->update(['paid_date' => '2026-12-20']);
        DB::table('payment_audit_trail')->where('id', $payments[1]->id)->update(['paid_date' => '2027-01-05']);
        foreach ([['year' => 2026, 'month' => 12], ['year' => 2027, 'month' => 1], ['year' => 2026], ['year' => 2027]] as $filters) {
            $this->assertPaidDateParity($filters, 'cross-year ' . json_encode($filters));
        }
        $this->assertSame('05-01-2027', $this->exportPaidDates(['year' => 2026, 'month' => 12])[$lead]);
        $this->assertArrayNotHasKey($lead, $this->exportPaidDates(['year' => 2027]));
    }

    /* ---------------- Survivor with no paid_date AND no created_at ---------------- */

    public function test_survivor_without_any_timestamp_is_kept_with_unknown_paid_date(): void
    {
        $this->assertFalse(Schema::hasColumn('payment_audit_trail', 'created_at'), 'fixture: no record timestamp exists');
        $lead = $this->salesLead();
        $payments = $this->paymentsFor($lead);
        // Dated original (03-10) reversed; the survivor has neither paid_date nor created_at.
        DB::table('payment_audit_trail')->where('id', $payments[1]->id)->update(['paid_date' => null]);
        $this->reverse($payments[0], $lead);
        $before = DB::table('payment_audit_trail')->where('id', $payments[1]->id)->first();

        // Achievement and incentives count it in the original cohort month.
        [$from, $to] = $this->october();
        $this->assertTrue(app(SalesBookingCohortService::class)->effectiveLeadIdsForPeriod($from, $to)->contains($lead));
        $this->assertSame(800.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 10));

        // Sales Report HTML = CSV/XLSX: kept once, Paid Date "Unknown" (no date invented).
        foreach ([['year' => 2026, 'month' => 10], ['year' => 2026], []] as $filters) {
            $dates = $this->assertPaidDateParity($filters, 'no timestamps ' . json_encode($filters));
            $this->assertSame(\App\Support\SurvivingReceiptDate::UNKNOWN, $dates[$lead] ?? null, json_encode($filters));
        }
        $this->assertSame(1, $this->exportRows(10)->where('lead_id', $lead)->count());
        $this->assertEquals(500, $this->exportRows(10)->firstWhere('lead_id', $lead)->received_amount);

        // CSV/XLSX downloads and the incentive workbook reconcile.
        $rows = $this->csv();
        $this->assertSame('Unknown', collect(array_slice($rows, 1, -1))->firstWhere(0, 'Client sales')[array_search('Paid Date', $rows[0], true)]);
        $exports = $this->incentiveExports(2026, 10, $this->salesId());
        $this->assertSame([1.6, 1.6, 1, true], [$exports['csv'], $exports['xlsx'], $exports['csv_sale_count'], $exports['xlsx_has_sale']]);

        // Legacy payment row untouched; a fully reversed booking still drops.
        $this->assertEquals($before, DB::table('payment_audit_trail')->where('id', $payments[1]->id)->first());
        $this->reverse($payments[1], $lead);
        $this->assertArrayNotHasKey($lead, $this->assertPaidDateParity(['year' => 2026, 'month' => 10], 'fully reversed'));
    }

    public function test_booking_without_any_dated_approval_stays_unattributed(): void
    {
        // Data-integrity limit: with no dated approval ever, no cohort month exists.
        $lead = $this->salesLead();
        DB::table('payment_audit_trail')->whereIn('id', $this->paymentsFor($lead)->pluck('id'))->update(['paid_date' => null]);
        foreach ([[2026, 10], [2026, 11]] as [$year, $month]) {
            $from = Carbon::create($year, $month, 1);
            $this->assertFalse(app(SalesBookingCohortService::class)->leadIdsForPeriod($from, $from->copy()->endOfMonth())->contains($lead));
            $this->assertArrayNotHasKey($lead, $this->assertPaidDateParity(['year' => $year, 'month' => $month], "unattributed $year-$month"));
        }
        $this->assertSame(0.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 10));
    }

    public function test_surviving_receipt_date_rule(): void
    {
        $p = fn ($paid, $created = null) => (object) ['paid_date' => $paid, 'created_at' => $created ? Carbon::parse($created) : null];
        $rule = fn (array $payments) => \App\Support\SurvivingReceiptDate::display(collect($payments));
        $this->assertNull($rule([]), 'no survivor → excluded');
        $this->assertSame('03-10-2026', $rule([$p('2026-10-20'), $p('2026-10-03')]), 'earliest dated');
        $this->assertSame('03-10-2026', $rule([$p(null, '2026-09-01'), $p('2026-10-03')]), 'dated beats undated');
        $this->assertSame('07-10-2026', $rule([$p(null, '2026-10-09'), $p(null, '2026-10-07')]), 'earliest record date');
        $this->assertSame('09-10-2026', $rule([$p('not-a-date', '2026-10-09')]), 'unparseable → record date');
        $this->assertSame('Unknown', $rule([$p(null), $p('')]), 'no timestamps');
    }

    /* ---------------- QA fix 4: cross-year original-month parity ---------------- */

    public function test_cross_year_reversed_december_receipt_with_surviving_january_receipt(): void
    {
        $lead = $this->salesLead();
        $payments = $this->paymentsFor($lead);
        DB::table('payment_audit_trail')->where('id', $payments[0]->id)->update(['paid_date' => '2026-12-20']);
        DB::table('payment_audit_trail')->where('id', $payments[1]->id)->update(['paid_date' => '2027-01-05']);
        $this->reverse($payments[0], $lead);
        foreach ([[2026, 12], [2027, 1]] as [$year, $month]) {
            Target::create(['id' => (string) Str::uuid(), 'sales_executive_id' => $this->salesId(), 'assigned_by' => 'hr', 'year' => $year, 'month' => $month,
                'target_amount' => 100000, 'incentive_eligibility_slab_amount' => 500, 'status' => 'active', 'incentive_enabled' => true,
                'incentive_basis' => 'individual', 'incentive_multiplier' => 0.002]);
        }

        // Sales Report HTML / CSV-XLSX source: December keeps the booking once, January has none.
        $december = $this->exportRows(12, 2026);
        $this->assertSame(1, $december->where('lead_id', $lead)->count());
        $this->assertSame('05-01-2027', $december->firstWhere('lead_id', $lead)->paid_date);
        $this->assertEquals(500, $december->firstWhere('lead_id', $lead)->received_amount);
        $this->assertFalse($this->exportRows(1, 2027)->contains('lead_id', $lead));
        $this->assertFalse($this->exportRows(10, 2026)->contains('lead_id', $lead));
        $this->assertSame($december->pluck('lead_id')->sort()->values()->all(), $this->htmlSalesLeadIds(12, 2026));
        $this->assertSame($this->exportRows(1, 2027)->pluck('lead_id')->sort()->values()->all(), $this->htmlSalesLeadIds(1, 2027));

        // Achievement and incentive stay in December 2026.
        $this->assertSame(800.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 12));
        $this->assertSame(0.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2027, 1));
        $dec = $this->incentiveExports(2026, 12, $this->salesId());
        $this->assertSame([1.6, 1.6, 1, true], [$dec['csv'], $dec['xlsx'], $dec['csv_sale_count'], $dec['xlsx_has_sale']]);
        $jan = $this->incentiveExports(2027, 1, $this->salesId());
        $this->assertSame([0.0, 0.0, false, false], [$jan['csv'], $jan['xlsx'], $jan['csv_has_sale'], $jan['xlsx_has_sale']]);
    }

    /* ---------------- QA fix 2: legacy undated surviving approval ---------------- */

    public function test_legacy_undated_surviving_approval_keeps_booking_consistent_everywhere(): void
    {
        // Production payment_audit_trail has timestamps; the shared fixture does not.
        if (!Schema::hasColumn('payment_audit_trail', 'created_at')) {
            Schema::table('payment_audit_trail', fn (Blueprint $table) => $table->timestamp('created_at')->nullable());
        }
        $lead = $this->salesLead();
        $payments = $this->paymentsFor($lead);
        // Dated original (2026-10-03) is reversed; the surviving approval is a legacy undated row.
        DB::table('payment_audit_trail')->where('id', $payments[1]->id)->update(['paid_date' => null, 'created_at' => '2026-10-07 11:00:00']);
        $this->reverse($payments[0], $lead);

        [$from, $to] = $this->october();
        $cohort = app(SalesBookingCohortService::class);
        $this->assertTrue($cohort->leadIdsForPeriod($from, $to)->contains($lead), 'cohort month from the dated original');
        $this->assertTrue($cohort->effectiveLeadIdsForPeriod($from, $to)->contains($lead), 'undated survivor proves current eligibility');

        // Sales Achievement and Incentive Ledger.
        $this->assertSame(800.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 10));
        $this->assertSame(1, (new TargetIncentiveService())->ledger(2026, 10)->where('lead_id', $lead)->count());
        $this->assertSame(1.6, $this->pageIncentive($this->salesId())['incentive']);

        // Owner Bookings (active_bookings) uses the same effective cohort.
        $owner = app(\App\Services\Owner\OwnerDashboardService::class);
        $health = new \ReflectionMethod($owner, 'health'); $health->setAccessible(true);
        $money = ['vendor_paid' => 0.0, 'customer_refunded' => 0.0, 'net' => 0.0, 'collected' => 0.0];
        $profit = ['commission' => 0.0, 'booking_profit' => 0.0];
        $active = fn () => $health->invoke($owner, $money, $money, Carbon::create(2026, 10, 1), $profit, $profit)['active_bookings'];
        $this->assertSame($cohort->effectiveLeadIdsForPeriod($from, $to)->unique()->count(), $active());
        $this->assertSame(2, $active(), 'sales + manager bookings');

        // Reporting: one row in HTML and CSV/XLSX, dated by the survivor record date.
        $rows = $this->exportRows(10);
        $this->assertSame(1, $rows->where('lead_id', $lead)->count());
        $this->assertSame('07-10-2026', $rows->firstWhere('lead_id', $lead)->paid_date);
        $this->assertEquals(500, $rows->firstWhere('lead_id', $lead)->received_amount);
        $this->assertSame($rows->pluck('lead_id')->sort()->values()->all(), $this->htmlSalesLeadIds(10));
        $exports = $this->incentiveExports(2026, 10, $this->salesId());
        $this->assertSame([1.6, 1.6, 1, true], [$exports['csv'], $exports['xlsx'], $exports['csv_sale_count'], $exports['xlsx_has_sale']]);

        // Reversing the undated survivor too drops the booking everywhere at once.
        $this->reverse($payments[1], $lead);
        $this->assertFalse($cohort->effectiveLeadIdsForPeriod($from, $to)->contains($lead));
        $this->assertSame(1, $active());
        $this->assertSame(0.0, app(SalesAchievementService::class)->amountForUsers([$this->salesId()], 2026, 10));
        $this->assertFalse($this->exportRows(10)->contains('lead_id', $lead));
        $this->assertNotContains($lead, $this->htmlSalesLeadIds(10));
    }

    /* ---------------- QA fix 1: slab read authorization ---------------- */

    /** @return array<string, array{0: User, 1: bool}> actor and whether it may read the slab */
    private function slabReaders(): array
    {
        DB::table('user_types')->insert([['id' => 'senior', 'user_type' => \App\Models\UserType::SENIOR_SALES_MANAGER],
            ['id' => 'owner', 'user_type' => \App\Models\UserType::OWNER]]);
        foreach (['senior' => 'Senior Person', 'owner' => 'Owner Person'] as $id => $name) {
            $user = new User(['name' => $name, 'user_type_id' => $id, 'status' => 1]); $user->id = $id; $user->save();
        }
        DB::table('sales_executive_assignments')->insert(['id' => (string) Str::uuid(), 'manager_id' => 'senior', 'sales_executive_id' => $this->salesId(), 'status' => 1]);

        return [
            'Admin' => [User::findOrFail('admin'), false],
            'Senior Sales Manager' => [User::findOrFail('senior'), false],
            'Sales Manager' => [User::where('name', 'Manager Person')->firstOrFail(), false],
            'Sales Executive' => [User::findOrFail($this->salesId()), false],
            'HR' => [User::findOrFail('hr'), true],
            'Owner' => [User::findOrFail('owner'), true],
            'Super Admin' => [User::findOrFail('super'), true],
        ];
    }

    /** Run the real route middleware for a target route, then the controller action. */
    private function targetRoute(string $routeName, User $actor, Request $request, \Closure $action)
    {
        auth()->setUser($actor);
        $request->setUserResolver(fn () => $actor); $request->setLaravelSession(app('session.store')); app()->instance('request', $request);
        $route = app('router')->getRoutes()->getByName($routeName);
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'role:')) {
                (new \App\Http\Middleware\RoleMiddleware())->handle($request, fn () => response('ok'), ...explode(',', substr($middleware, 5)));
            }
        }
        return $action($request);
    }

    public function test_show_json_projects_slab_only_for_configurers(): void
    {
        $target = Target::where('sales_executive_id', $this->salesId())->firstOrFail();
        foreach ($this->slabReaders() as $role => [$actor, $canRead]) {
            $request = Request::create('/admin/targets/' . $target->id, 'GET', [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
            $response = $this->targetRoute('admin.targets.show', $actor, $request,
                fn ($r) => (new TargetController(new TargetIncentiveService()))->show($r, $target->id));
            $payload = $response->getData(true)['target'];
            $json = $response->getContent();

            $this->assertSame($target->id, $payload['id'], $role);
            $this->assertSame($canRead, array_key_exists('incentive_eligibility_slab_amount', $payload), $role);
            $this->assertSame($canRead, str_contains($json, 'slab'), $role . ': no slab text in JSON');
            $this->assertStringNotContainsString('eligibility"', str_replace('incentive_eligibility_slab_amount"', '', $json), $role);
            $this->assertSame(['id', 'name'], array_keys($payload['sales_executive']), $role . ': explicit user projection');
            if ($canRead) $this->assertEquals(500, $payload['incentive_eligibility_slab_amount'], $role);
        }

        // Record scope is unchanged: an out-of-scope executive still gets 403.
        try {
            $request = Request::create('/admin/targets/' . $target->id, 'GET', [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
            $this->targetRoute('admin.targets.show', User::findOrFail('own'), $request,
                fn ($r) => (new TargetController(new TargetIncentiveService()))->show($r, $target->id));
            $this->fail('Out-of-scope target was readable.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // The configuration (edit) endpoint stays configurer-only.
        foreach (['admin', 'senior'] as $id) {
            try {
                $request = Request::create('/admin/targets/' . $target->id . '/edit', 'GET', [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
                $this->targetRoute('admin.targets.edit', User::findOrFail($id), $request,
                    fn ($r) => (new TargetController(new TargetIncentiveService()))->edit($r, $target->id));
                $this->fail($id . ' reached edit.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_rendered_targets_page_shows_slab_only_to_configurers(): void
    {
        $layouts = sys_get_temp_dir() . '/slab-auth-layout-' . Str::random(8);
        mkdir($layouts . '/admin/layouts', 0777, true);
        file_put_contents($layouts . '/admin/layouts/header.blade.php', "@yield('content')");
        app('view')->getFinder()->prependLocation($layouts);
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        try {
            foreach ($this->slabReaders() as $role => [$actor, $canRead]) {
                $html = $this->targetRoute('admin.targets.index', $actor, Request::create('/admin/targets', 'GET', ['year' => 2026, 'month' => 10]),
                    fn ($r) => (new TargetController(new TargetIncentiveService()))->index($r)->render());
                $this->assertStringContainsString('Sales Person', $html, $role . ' sees the in-scope target row');
                foreach (['data-incentive-eligibility', 'Slab ₹', 'Slab not set', 'Slab reached', 'name="incentive_eligibility_slab_amount"', 'Below eligibility slab'] as $needle) {
                    if ($canRead && in_array($needle, ['Slab not set', 'Below eligibility slab'], true)) continue;
                    $this->assertSame($canRead, str_contains($html, $needle), $role . ': ' . $needle);
                }
                if ($canRead) $this->assertStringContainsString('Slab ₹500.00', $html, $role);
            }
        } finally {
            @unlink($layouts . '/admin/layouts/header.blade.php'); @rmdir($layouts . '/admin/layouts'); @rmdir($layouts . '/admin'); @rmdir($layouts);
        }
    }

    /* ---------------- QA fix 5: Targets page query count ---------------- */

    private function addPersonWithSale(string $userType, string $name, ?string $managerId, string $basis): string
    {
        $user = User::create(['name' => $name, 'user_type_id' => $userType, 'status' => 1]);
        if ($managerId) {
            DB::table('sales_executive_assignments')->insert(['id' => (string) Str::uuid(), 'manager_id' => $managerId, 'sales_executive_id' => $user->id, 'status' => 1]);
        }
        $lead = (string) Str::uuid(); $followup = (string) Str::uuid();
        DB::table('clients')->insert(['id' => $lead, 'name' => 'Client ' . $name, 'contact_number' => '9876543210', 'email' => 'client@example.test']);
        DB::table('leads')->insert(['id' => $lead, 'client_id' => $lead, 'representative_user_id' => $user->id, 'product_ids' => '[]', 'service_ids' => '[]', 'created_at' => '2026-10-02', 'updated_at' => '2026-10-02']);
        DB::table('lead_followups')->insert(['id' => $followup, 'lead_id' => $lead, 'status' => 3, 'total_amount' => 600, 'service_ids' => '[]', 'extra_service_ids' => '[]',
            'service_details' => json_encode([['final_amount' => 600, 'fees_percent' => 0]]), 'created_at' => '2026-10-02']);
        DB::table('payment_audit_trail')->insert(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup, 'payment_status' => 1, 'paid_amount' => 600, 'paid_date' => '2026-10-04']);
        Target::create(['id' => (string) Str::uuid(), 'sales_executive_id' => $user->id, 'assigned_by' => 'hr', 'year' => 2026, 'month' => 10, 'target_amount' => 100000,
            'incentive_eligibility_slab_amount' => 500, 'status' => 'active', 'incentive_enabled' => true, 'incentive_basis' => $basis,
            'incentive_multiplier' => 0.002, 'incentive_team_multiplier' => $basis === 'team' ? 0.005 : null]);
        return $user->id;
    }

    /** @return array{total: int, achievement: int} queries of one Targets index request */
    private function targetsIndexQueries(): array
    {
        $actor = User::findOrFail('hr'); auth()->setUser($actor);
        $request = Request::create('/admin/targets', 'GET', ['year' => 2026, 'month' => 10]);
        $request->setUserResolver(fn () => $actor); $request->setLaravelSession(app('session.store')); app()->instance('request', $request);
        DB::flushQueryLog(); DB::enableQueryLog();
        (new TargetController(new TargetIncentiveService()))->index($request);
        $log = DB::getQueryLog(); DB::disableQueryLog();
        return ['total' => count($log), 'achievement' => collect($log)->filter(fn ($q) => str_contains($q['query'], 'payment_audit_trail'))->count()];
    }

    public function test_targets_index_query_count_is_constant_across_targets_and_managers(): void
    {
        Target::query()->update(['achieved_amount' => 0]);
        $this->targetsIndexQueries(); // cold run persists achieved_amount
        foreach (Target::all() as $target) {
            $this->assertEquals(app(SalesAchievementService::class)->amountForUsers([(string) $target->sales_executive_id], 2026, 10),
                (float) $target->achieved_amount, 'persisted achieved_amount refreshed');
        }
        $small = $this->targetsIndexQueries();

        // Two more managers (team basis) with one executive each: 3 -> 7 targets, 1 -> 3 managers.
        foreach ([1, 2] as $n) {
            $manager = $this->addPersonWithSale('manager', 'Extra Manager ' . $n, null, 'team');
            $this->addPersonWithSale('own', 'Extra Exec ' . $n, $manager, 'individual');
        }
        $this->targetsIndexQueries(); // persist the new rows' achieved_amount
        $large = $this->targetsIndexQueries();

        $this->assertSame(7, Target::count());
        $this->assertSame($small['achievement'], $large['achievement'], 'achievement queries do not grow per target');
        $this->assertSame($small['total'], $large['total'], 'total queries do not grow per target or manager');
        foreach (Target::all() as $target) {
            $this->assertEquals(app(SalesAchievementService::class)->amountForUsers([(string) $target->sales_executive_id], 2026, 10),
                (float) $target->achieved_amount);
        }
    }
}
