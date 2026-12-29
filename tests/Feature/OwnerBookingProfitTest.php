<?php

namespace Tests\Feature;

use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\UserType;
use App\Services\Owner\OwnerDashboardService;
use App\Services\Owner\OwnerReportingPeriod;
use App\Services\Reports\ProfitLossSummaryService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Owner Dashboard booking figures (approved Owner rules A-E): Booking Profit,
 * Sales Amount, margin, eligible booking population and refund eligibility.
 * Isolated in-memory SQLite fixtures; PostgreSQL parity is covered separately.
 */
class OwnerBookingProfitTest extends TestCase
{
    private string $originalConnection;
    private string $product;
    private string $rep;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = DB::getDefaultConnection();
        config()->set('database.connections.owner_profit_testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        config()->set('database.default', 'owner_profit_testing');
        DB::purge('owner_profit_testing');
        DB::setDefaultConnection('owner_profit_testing');
        app(\App\Services\EffectiveCustomerPayments::class)->forgetAvailability();

        $this->createSchema();

        $this->product = (string) Str::uuid();
        DB::table('products')->insert(['id' => $this->product, 'product' => 'Joyride']);
        $this->rep = $this->user('Rep One', UserType::SALES_EXECUTIVE);
    }

    protected function tearDown(): void
    {
        DB::disconnect('owner_profit_testing');
        DB::setDefaultConnection($this->originalConnection);
        DB::purge('owner_profit_testing');

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* Tests 1 and 2: partial payment, then the remaining installment      */
    /* ------------------------------------------------------------------ */

    public function test_booking_profit_and_sales_amount_do_not_depend_on_installments(): void
    {
        $lead = $this->booking(100000, 60000, [[30000, '2026-10-05']], [
            'service_details' => json_encode([['type' => 'service', 'final_amount' => 100000, 'fees_percent' => 5]]),
        ]);

        $assertOctober = function (float $received) {
            $report = $this->report('2026-10');
            $this->assertSame(1, $report['bookings']);
            $this->assertEquals(100000, $report['chargeable_amount']);
            $this->assertEquals(60000, $report['vendor_cost']);
            $this->assertEquals(40000, $report['profit_amount'], 'Booking Profit');
            $this->assertEquals(95000, $report['total'], 'Sales Amount = 100,000 - 5,000 fees');
            $this->assertEquals(40.0, $report['profit_percentage'], 'Booking Profit Margin');
            $this->assertEquals($received, $report['received']);

            $health = $this->health('2026-10');
            $this->assertEquals(40000, $health['booking_profit']);
            $this->assertSame(1, $health['active_bookings']);
        };

        $assertOctober(30000);

        $this->pay($lead, 70000, '2026-11-02');

        $assertOctober(100000);
        $this->assertSame(0, $this->report('2026-11')['bookings'], 'a later installment never adds a booking');
    }

    /* ------------------------------------------------------------------ */
    /* Test 3: refund and cancellation eligibility and valuation           */
    /* ------------------------------------------------------------------ */

    public function test_refund_and_cancellation_eligibility_and_valuation(): void
    {
        $f = [];

        // Included.
        $f['cancelled_no_refund'] = $this->booking(20000, 10000, [[5000, '2026-10-02']], ['status' => 2]);
        $f['cancelled_settlement'] = $this->booking(20000, 1000, [[5000, '2026-10-02']], ['status' => 2]);
        $this->settlement($f['cancelled_settlement'], 3000, 2000, 'pending', 0);
        $f['pending_refund'] = $this->booking(10000, 4000, [[10000, '2026-10-03']]);
        $this->legacyRefund($f['pending_refund'], 6000, 1, 'pending');
        $f['rejected_refund'] = $this->booking(10000, 4000, [[10000, '2026-10-03']]);
        $this->legacyRefund($f['rejected_refund'], 6000, 1, 'rejected');
        $f['zero_refund'] = $this->booking(8000, 2000, [[5000, '2026-10-04']], ['status' => 2]);
        $this->settlement($f['zero_refund'], 5000, 0, 'pending', 2);
        $f['vendor_refund_only'] = $this->booking(9000, 7000, [[9000, '2026-10-04']]);
        $this->vendorRefund($f['vendor_refund_only'], 5500, 1500);
        $f['reversed_two_step_pending'] = $this->booking(10000, 2000, [[5000, '2026-10-05']], ['status' => 2]);
        $this->settlement($f['reversed_two_step_pending'], 2000, 3000, 'pending', 2, [[3000, true]]);
        // Linked legacy row (status 1, no approval recorded) is judged once, as the settlement.
        $f['duplicate_linked'] = $this->booking(10000, 2000, [[5000, '2026-10-05']], ['status' => 2]);
        $this->settlement($f['duplicate_linked'], 2000, 3000, null, 1, [[3000, true]]);
        $f['legacy_unapproved_pending'] = $this->booking(10000, 2000, [[5000, '2026-10-06']]);
        $this->legacyRefund($f['legacy_unapproved_pending'], 3000, 0, null);
        $f['legacy_cancelled_refund'] = $this->booking(10000, 2000, [[5000, '2026-10-06']]);
        $this->legacyRefund($f['legacy_cancelled_refund'], 3000, 3, 'approved');
        // Status 1 only records that refund details were saved (RefundController::store); without a
        // recorded approval or a completed payment it does not exclude the booking.
        $f['legacy_processing_no_approval'] = $this->booking(10000, 2000, [[5000, '2026-10-09']]);
        $this->legacyRefund($f['legacy_processing_no_approval'], 3000, 1, null);

        // Excluded from the Owner eligible booking summary (rule E); they keep their shared Sales Amount.
        $f['approved_refund'] = $this->booking(10000, 4000, [[10000, '2026-10-07']], ['status' => 2]);
        $this->legacyRefund($f['approved_refund'], 6000, 0, 'approved');
        $f['completed_legacy'] = $this->booking(10000, 4000, [[10000, '2026-10-07']], ['status' => 2]);
        $this->legacyRefund($f['completed_legacy'], 6000, 2, 'pending');
        $f['completed_two_step'] = $this->booking(10000, 2000, [[5000, '2026-10-08']], ['status' => 2]);
        $this->settlement($f['completed_two_step'], 1000, 4000, 'pending', 2, [[4000, false]]);
        $f['reversed_with_approved_obligation'] = $this->booking(10000, 2000, [[5000, '2026-10-08']], ['status' => 2]);
        $this->settlement($f['reversed_with_approved_obligation'], 2000, 3000, 'approved', 2, [[3000, true]]);

        $included = ['cancelled_no_refund', 'cancelled_settlement', 'pending_refund', 'rejected_refund',
            'zero_refund', 'vendor_refund_only', 'reversed_two_step_pending', 'duplicate_linked',
            'legacy_unapproved_pending', 'legacy_cancelled_refund', 'legacy_processing_no_approval'];

        $company = $this->service()->productSales(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), true)['company'];
        $this->assertSame(count($included), $company['bookings']);
        $this->assertEqualsCanonicalizing(
            array_map(fn ($key) => $f[$key], $included),
            $this->eligibleLeadIds('2026-10'),
            'eligible population'
        );

        // Valuation: [chargeable, vendor] per included booking.
        $expected = [
            'cancelled_no_refund' => [20000, 10000],      // value kept, flagged for review
            'cancelled_settlement' => [3000, 1000],       // assessed cancellation charge
            'pending_refund' => [10000, 4000],            // pending refund never reduces value
            'rejected_refund' => [10000, 4000],
            'zero_refund' => [5000, 2000],
            'vendor_refund_only' => [9000, 1500],         // vendor settlement adjusts vendor cost only
            'reversed_two_step_pending' => [2000, 2000],
            'duplicate_linked' => [2000, 2000],
            'legacy_unapproved_pending' => [10000, 2000],
            'legacy_cancelled_refund' => [10000, 2000],
            'legacy_processing_no_approval' => [10000, 2000],
        ];
        $chargeable = array_sum(array_column($expected, 0));
        $vendor = array_sum(array_column($expected, 1));
        $this->assertEquals($chargeable, $company['chargeable_amount']);
        $this->assertEquals($vendor, $company['vendor_cost']);
        $this->assertSame(1, $company['cancellation_review_pending'], 'only the cancellation without a settlement');

        // Shared Sales Summary keeps all 15 bookings (rule E never reduces Sales Amount).
        // Shared rule (SalesAchievementService, no fees configured): an assessed settlement uses its
        // cancellation charge once its refund is approved or completed; otherwise booking value less approved or effectively paid customer
        // refunds (status 2, or status 0/1 approved). Pending, rejected and unapproved refunds do not
        // reduce it (approved decision 2026-12-25).
        $sales = [
            'cancelled_no_refund' => 20000,
            'cancelled_settlement' => 20000,          // assessed, approval pending: charge not applied
            'pending_refund' => 10000,                // status 1, approval pending: not deducted
            'rejected_refund' => 10000,               // status 1, approval rejected: not deducted
            'zero_refund' => 5000, 'vendor_refund_only' => 9000,
            'reversed_two_step_pending' => 2000,
            'duplicate_linked' => 10000,              // assessed, no approval: charge not applied
            'legacy_unapproved_pending' => 10000,     // status 0, no approval: not deducted
            'legacy_cancelled_refund' => 10000,       // status 3 cancelled refund: not deducted
            'legacy_processing_no_approval' => 10000, // status 1 without approval: not deducted
            // Rule E excluded, still in Sales Amount:
            'approved_refund' => 4000,                // status 0, approved: 10,000 - 6,000
            'completed_legacy' => 4000,               // status 2 refunded: 10,000 - 6,000
            'completed_two_step' => 1000, 'reversed_with_approved_obligation' => 2000,
        ];
        $this->assertEquals(array_sum($sales), $company['total'], 'shared Sales Amount, all 15 bookings');
        $this->assertEquals(127000, $company['total']);
        $this->assertSame(count($sales), $company['sales_bookings']);
        $row = collect($company['rows'])->firstWhere('key', 'product:'.$this->product);
        $this->assertSame([15, 11], [$row['count'], $row['eligible_count']]);
        $this->assertEquals(127000, $row['amount']);
        $this->assertEquals(100.0, $row['share']);
        $achievements = app(\App\Services\Sales\SalesAchievementService::class)
            ->breakdownForFollowups(LeadFollowup::whereIn('lead_id', array_values($f))->get())
            ->keyBy('lead_id');
        foreach ($sales as $key => $amount) {
            $this->assertEquals($amount, $achievements->get($f[$key])['amount'], $key.' shared Sales Amount');
        }

        $report = $this->report('2026-10');
        $health = $this->health('2026-10');
        $this->assertEquals($chargeable - $vendor, $report['profit_amount']);
        $this->assertEquals($report['profit_amount'], $health['booking_profit'], 'headline = product Booking Profit');
        $this->assertSame($report['bookings'], $health['active_bookings'], 'headline = product Distinct Bookings');
        $this->assertSame(11, $report['bookings']);
        $this->assertSame(15, $report['sales_bookings']);
        $this->assertEquals(127000, $report['total']);
        $this->assertSame(1, $health['booking_profit_review_pending']);

        // P0-03 evidence: the shared P&L deducts a pending refund that is still being processed;
        // the Owner valuation above does not, and the shared P&L itself is unchanged.
        $pl = app(ProfitLossSummaryService::class)->forFollowup(
            LeadFollowup::where('lead_id', $f['pending_refund'])->firstOrFail()
        );
        $this->assertEquals(4000, $pl['chargeable_revenue']);
    }

    public function test_cancelled_settlement_fees_use_the_final_cancellation_charge(): void
    {
        $details = json_encode([['type' => 'service', 'final_amount' => 28000, 'fees_percent' => 10]]);
        // Normal booking (Option A): fees on the 28,000 booking value = 2,800.
        $this->booking(28000, 20000, [[7000, '2026-10-02']], ['service_details' => $details]);
        $normal = $this->report('2026-10');
        $this->assertEquals(8000, $normal['profit_amount']);
        $this->assertEquals(25200, $normal['total'], '28,000 - 2,800');

        // Cancelled with an assessed settlement: chargeable = 3,000 charge, vendor liability 1,000,
        // fees on the 3,000 charge = 300 (not 2,800 on the original 28,000).
        DB::table('leads')->delete();
        $cancelled = $this->booking(28000, 20000, [[7000, '2026-10-02']], ['status' => 2, 'service_details' => $details]);
        $this->settlement($cancelled, 3000, 4000, 'pending', 0);
        $this->vendorRefund($cancelled, 0, 1000);
        $report = $this->report('2026-10');
        $this->assertSame(1, $report['bookings']);
        $this->assertEquals(3000, $report['chargeable_amount']);
        $this->assertEquals(2000, $report['profit_amount']);
        $this->assertEquals(25200, $report['total'], 'the charge does not reach Sales Amount before approval');
        DB::table('lead_refunds')->update(['approval_status' => 'approved']);
        $this->assertEquals(2700, $this->report('2026-10')['total'], '3,000 - 300 fees on the cancellation charge');
        $this->assertEquals(66.67, $report['profit_percentage']);
        // Same fee ratio as the shared targets rule (SalesAmountCalculator::targetAchievementAmount).
        $this->assertEquals(2700, \App\Services\SalesAmountCalculator::targetAchievementAmount(
            LeadFollowup::where('lead_id', $cancelled)->firstOrFail(), 0, 3000
        ));
    }

    /* ------------------------------------------------------------------ */
    /* Test 4: payment reversal and payment status scenarios               */
    /* ------------------------------------------------------------------ */

    public function test_payment_reversal_and_status_scenarios(): void
    {
        $survivor = $this->booking(10000, 4000, [[3000, '2026-10-05'], [7000, '2026-11-05']]);
        $this->reverseFirstPayment($survivor);
        $allReversed = $this->booking(10000, 4000, [[3000, '2026-10-05']]);
        $this->reverseFirstPayment($allReversed);
        $rejected = $this->booking(10000, 4000, [[3000, '2026-10-06', PaymentAuditTrail::STATUS_REJECTED]]);
        $pending = $this->booking(10000, 4000, [[3000, '2026-10-06', PaymentAuditTrail::STATUS_PARTIAL_PAYMENT_RECEIVED_SUBMITTED]]);
        $undated = $this->booking(10000, 4000, [[3000, null]]);

        $this->assertSame([$survivor], $this->eligibleLeadIds('2026-10'), 'cohort month kept by the reversed first installment');
        $october = $this->report('2026-10');
        $this->assertEquals(7000, $october['received']);
        $this->assertEquals(6000, $october['profit_amount']);
        $this->assertSame(0, $this->report('2026-11')['bookings'], 'surviving installment does not move the booking');

        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        PaymentAuditTrail::withReversed()->whereHas('leadFollowup', fn ($q) => $q->where('lead_id', $rejected))->firstOrFail()->delete();
    }

    /* ------------------------------------------------------------------ */
    /* Test 5: financial edge cases                                        */
    /* ------------------------------------------------------------------ */

    public function test_financial_edge_cases(): void
    {
        // Empty period.
        $empty = $this->report('2026-10');
        $this->assertSame(0, $empty['bookings']);
        $this->assertEquals(0, $empty['profit_amount']);
        $this->assertNull($empty['profit_percentage']);

        // Zero chargeable amount (explicit zero revision): margin N/A.
        $this->booking(0, 0, [[1000, '2026-10-02']], ['pricing_revision' => true]);
        $this->assertNull($this->report('2026-10')['profit_percentage']);

        // Loss-making booking retains its negative Booking Profit and positive fee-adjusted sales.
        $loss = $this->booking(10000, 12000, [[2000, '2026-10-03']], [
            'service_details' => json_encode([['type' => 'service', 'final_amount' => 10000, 'fees_percent' => 10]]),
        ]);
        // Overpayment does not inflate Booking Profit; zero vendor cost.
        $this->booking(5000, 0, [[6000, '2026-10-04']]);
        // Revised booking amount and multiple follow-ups count once.
        $revised = $this->booking(30000, 20000, [[5000, '2026-10-05']]);
        $this->followup($revised, ['status' => 1, 'total_amount' => 25000, 'pricing_revision' => true], '2026-10-06 10:00:00');
        $this->followup($revised, ['status' => LeadFollowup::STATUS_SALES_FOLLOW_UP, 'total_amount' => 0], '2026-10-07 10:00:00');
        // Multiple products.
        $second = (string) Str::uuid();
        DB::table('products')->insert(['id' => $second, 'product' => 'Yatra']);
        $this->booking(4000, 1000, [[4000, '2026-10-08']], [], [$this->product, $second], null);

        $report = $this->report('2026-10');
        $this->assertSame(5, $report['bookings']);
        // chargeable: 0 + 10,000 + 5,000 + 25,000 + 4,000; vendor: 0 + 12,000 + 0 + 20,000 + 1,000
        $this->assertEquals(44000, $report['chargeable_amount']);
        $this->assertEquals(33000, $report['vendor_cost']);
        $this->assertEquals(11000, $report['profit_amount']);
        $this->assertEquals(25.0, $report['profit_percentage']);
        // Sales Amount: 0 + 9,000 + 5,000 + 25,000 + 4,000
        $this->assertEquals(43000, $report['total']);

        $people = collect($this->service()->productSales(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), true)['people']);
        $lossRow = collect($people->firstWhere('id', $this->rep)['summary']['rows'])->firstWhere('key', 'product:'.$this->product);
        $this->assertNotNull($lossRow);
        $this->assertGreaterThan(0, $report['total']);

        $multiple = $this->report('2026-10', ['scope' => 'people', 'person_id' => 'unassigned', 'product' => 'multiple']);
        $this->assertSame(1, $multiple['bookings']);
        $this->assertEquals(3000, $multiple['profit_amount']);

        $single = $this->report('2026-10', ['product' => 'product:'.$this->product]);
        $this->assertSame(4, $single['bookings']);
        $this->assertEquals(8000, $single['profit_amount'], 'filtered product totals differ from company totals');

        $lossOnly = $this->service()->productSales(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), true);
        $this->assertTrue(collect($lossOnly['company']['rows'])->every(fn ($row) => is_float($row['amount']) || is_int($row['amount'])));
        $this->assertContains($loss, $this->eligibleLeadIds('2026-10'));
    }

    /* ------------------------------------------------------------------ */
    /* Scopes, previous period and P&L parity                              */
    /* ------------------------------------------------------------------ */

    public function test_manager_scope_with_multiple_memberships_counts_each_booking_once(): void
    {
        $managerA = $this->user('Manager A', UserType::SALES_MANAGER);
        $managerB = $this->user('Manager B', UserType::SALES_MANAGER);
        foreach ([$managerA, $managerB] as $manager) {
            DB::table('sales_executive_assignments')->insert([
                'id' => (string) Str::uuid(), 'manager_id' => $manager, 'sales_executive_id' => $this->rep, 'status' => 1,
            ]);
        }
        $this->booking(10000, 4000, [[1000, '2026-10-02']]);

        $all = $this->report('2026-10', ['scope' => 'managers']);
        $this->assertSame(1, $all['bookings']);
        $this->assertEquals(6000, $all['profit_amount']);
        $one = $this->report('2026-10', ['scope' => 'managers', 'manager_id' => $managerA]);
        $this->assertSame(1, $one['bookings']);
        $person = $this->report('2026-10', ['scope' => 'people', 'person_id' => $this->rep]);
        $this->assertEquals(6000, $person['profit_amount']);
    }

    public function test_previous_period_uses_the_same_rules_and_headline_matches_profit_loss_without_refunds(): void
    {
        $this->booking(10000, 6000, [[1000, '2026-09-10']]);
        $refunded = $this->booking(10000, 6000, [[1000, '2026-09-11']], ['status' => 2]);
        $this->legacyRefund($refunded, 1000, 2, 'approved');
        $this->booking(20000, 12000, [[1000, '2026-10-10']]);

        $health = $this->health('2026-10');
        $this->assertEquals(8000, $health['booking_profit']);
        $this->assertEquals(100.0, $health['booking_profit_delta'], '8,000 vs 4,000 (refunded booking excluded)');

        // Without customer refunds the Owner figure equals the shared P&L booking profit.
        $pl = app(ProfitLossSummaryService::class)->forPeriod(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));
        $this->assertEquals($pl['booking_profit'], $health['booking_profit']);

        // Legacy health() callers without the Owner dataset keep the shared P&L figure.
        $method = new \ReflectionMethod(OwnerDashboardService::class, 'health');
        $method->setAccessible(true);
        $money = ['vendor_paid' => 0, 'customer_refunded' => 0, 'net' => 0, 'collected' => 0];
        $legacy = $method->invoke($this->service(), $money, $money, Carbon::parse('2026-10-01'), $pl, $pl);
        $this->assertSame($pl['booking_profit'], $legacy['booking_profit']);
        $this->assertSame(1, $legacy['active_bookings']);
    }

    public function test_owner_dataset_runs_a_constant_number_of_queries(): void
    {
        $count = function (int $bookings): int {
            DB::table('leads')->delete();
            for ($i = 0; $i < $bookings; $i++) {
                $lead = $this->booking(10000, 4000, [[1000, '2026-10-02'], [500, '2026-10-03']]);
                if ($i % 2) {
                    $this->legacyRefund($lead, 500, 1, 'pending');
                    $this->vendorRefund($lead, 0, 3000);
                }
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->report('2026-10');
            $queries = collect(DB::getQueryLog())->pluck('query');
            DB::disableQueryLog();
            $this->assertFalse($queries->contains(fn ($sql) => preg_match('/sum\("[a-z_\."]+\) as aggregate/i', $sql) === 1), 'no per-booking SUM aggregates');

            return $queries->count();
        };

        $count(1); // warm the request-scoped table-availability memo
        $this->assertSame($count(3), $count(12));
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    private function service(): OwnerDashboardService
    {
        return app(OwnerDashboardService::class);
    }

    private function report(string $month, array $filters = []): array
    {
        $start = Carbon::parse($month.'-01');

        return $this->service()->filteredProductSales($start, $filters + ['scope' => 'company'], null, $start->copy()->endOfMonth());
    }

    private function health(string $month): array
    {
        $period = OwnerReportingPeriod::forMonth(Carbon::parse($month.'-01'));
        $previous = OwnerReportingPeriod::previous($period);
        $service = $this->service();
        $current = $service->productSales($period['start'], $period['last_day'], true)['company'];
        $before = $service->productSales($previous['start'], $previous['last_day'], true)['company'];
        $pl = app(ProfitLossSummaryService::class);
        $money = ['vendor_paid' => 0, 'customer_refunded' => 0, 'net' => 0, 'collected' => 0];

        $method = new \ReflectionMethod(OwnerDashboardService::class, 'health');
        $method->setAccessible(true);

        return $method->invoke(
            $service, $money, $money, $period,
            $pl->forPeriod($period['start'], $period['last_day']),
            $pl->forPeriod($previous['start'], $previous['last_day']),
            $current, $before
        );
    }

    private function eligibleLeadIds(string $month): array
    {
        $start = Carbon::parse($month.'-01');
        $people = $this->service()->productSales($start, $start->copy()->endOfMonth(), true);

        // Each eligible booking contributes exactly one count; resolve ids from the fixtures.
        $ids = [];
        foreach (DB::table('leads')->pluck('id') as $id) {
            DB::table('leads')->where('id', '!=', $id)->update(['representative_user_id' => 'others']);
            DB::table('leads')->where('id', $id)->update(['representative_user_id' => 'probe']);
            $probe = collect($this->service()->productSales($start, $start->copy()->endOfMonth(), true)['people'])
                ->firstWhere('id', 'probe');
            if ($probe && $probe['summary']['bookings'] === 1) {
                $ids[] = (string) $id;
            }
        }
        DB::table('leads')->update(['representative_user_id' => $this->rep]);
        $this->assertSame(count($ids), $people['company']['bookings']);

        return $ids;
    }

    private function user(string $name, string $role): string
    {
        $type = DB::table('user_types')->where('user_type', $role)->value('id') ?? (string) Str::uuid();
        DB::table('user_types')->insertOrIgnore(['id' => $type, 'user_type' => $role, 'status' => 1]);
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::slug($name).'@example.test',
            'user_type_id' => $type, 'status' => 1]);

        return $id;
    }

    /**
     * @param array $payments [amount, paid_date, payment_status = approved]
     */
    private function booking(float $total, float $vendor, array $payments, array $followup = [], ?array $products = null, ?string $rep = 'default'): string
    {
        $lead = (string) Str::uuid();
        DB::table('leads')->insert([
            'id' => $lead,
            'representative_user_id' => $rep === 'default' ? $this->rep : $rep,
            'product_ids' => json_encode($products ?? [$this->product]),
            'created_at' => '2026-10-01 10:00:00',
        ]);
        $followupId = $this->followup($lead, $followup + ['status' => 4, 'total_amount' => $total], '2026-10-01 11:00:00');
        foreach ($payments as $payment) {
            $this->pay($lead, $payment[0], $payment[1], $payment[2] ?? PaymentAuditTrail::STATUS_APPROVED, $followupId);
        }
        DB::table('lead_vendor_payments')->insert([
            'id' => (string) Str::uuid(), 'lead_id' => $lead, 'total_vendor_service_amount' => $vendor,
        ]);

        return $lead;
    }

    private function followup(string $lead, array $values, string $createdAt): string
    {
        $id = (string) Str::uuid();
        DB::table('lead_followups')->insert($values + [
            'id' => $id, 'lead_id' => $lead, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return $id;
    }

    private function pay(string $lead, float $amount, ?string $date, int $status = PaymentAuditTrail::STATUS_APPROVED, ?string $followup = null): void
    {
        DB::table('payment_audit_trail')->insert([
            'id' => (string) Str::uuid(),
            'lead_followup_id' => $followup ?? DB::table('lead_followups')->where('lead_id', $lead)->orderBy('created_at')->value('id'),
            'payment_status' => $status,
            'paid_amount' => $amount,
            'paid_date' => $date === null ? null : $date.' 12:00:00',
        ]);
    }

    private function reverseFirstPayment(string $lead): void
    {
        $payment = DB::table('payment_audit_trail')
            ->whereIn('lead_followup_id', DB::table('lead_followups')->where('lead_id', $lead)->pluck('id'))
            ->orderBy('paid_date')->first();
        DB::table('customer_payment_reversals')->insert(['payment_audit_id' => $payment->id]);
    }

    private function legacyRefund(string $lead, float $amount, int $status, ?string $approval): string
    {
        $id = (string) Str::uuid();
        DB::table('lead_refunds')->insert([
            'id' => $id,
            'lead_followup_id' => DB::table('lead_followups')->where('lead_id', $lead)->value('id'),
            'refund_amount' => $amount,
            'status' => $status,
            'approval_status' => $approval,
        ]);

        return $id;
    }

    /**
     * @param array $transactions [amount, reversed]
     */
    private function settlement(string $lead, float $charge, float $due, ?string $approval, int $refundStatus, array $transactions = []): void
    {
        $refund = $this->legacyRefund($lead, $due, $refundStatus, $approval);
        $settlement = (string) Str::uuid();
        DB::table('customer_refund_settlements')->insert([
            'id' => $settlement, 'lead_id' => $lead, 'lead_refund_id' => $refund,
            'approved_paid' => $charge + $due, 'cancellation_amount' => $charge, 'refund_due' => $due,
        ]);
        foreach ($transactions as [$amount, $reversed]) {
            DB::table('customer_refund_transactions')->insert([
                'id' => (string) Str::uuid(), 'settlement_id' => $settlement, 'amount' => $amount,
                'reversed_at' => $reversed ? '2026-10-20 10:00:00' : null,
            ]);
        }
    }

    private function vendorRefund(string $lead, float $refund, float $cancellation): void
    {
        DB::table('vendor_refunds')->insert([
            'id' => (string) Str::uuid(),
            'lead_vendor_payment_id' => DB::table('lead_vendor_payments')->where('lead_id', $lead)->value('id'),
            'refund_amount' => $refund,
            'cancellation_amount' => $cancellation,
            'created_at' => '2026-10-15 10:00:00',
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('user_types', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('user_type');
            $t->string('parent_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('user_type_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamps();
        });
        Schema::create('sales_executive_assignments', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('manager_id')->nullable();
            $t->string('sales_executive_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamps();
        });
        Schema::create('products', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('product');
        });
        Schema::create('leads', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('representative_user_id')->nullable();
            $t->text('product_ids')->nullable();
            $t->timestamps();
        });
        Schema::create('lead_followups', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->integer('status')->default(0);
            $t->decimal('received_amount', 15, 2)->default(0);
            $t->decimal('total_amount', 15, 2)->nullable();
            $t->boolean('pricing_revision')->nullable();
            $t->text('service_details')->nullable();
            $t->timestamps();
        });
        Schema::create('payment_audit_trail', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_followup_id')->nullable();
            $t->integer('payment_status')->default(0);
            $t->decimal('paid_amount', 15, 2)->default(0);
            $t->timestamp('paid_date')->nullable();
            $t->timestamps();
        });
        Schema::create('customer_payment_reversals', function (Blueprint $t) {
            $t->string('payment_audit_id');
        });
        Schema::create('lead_refunds', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_followup_id')->nullable();
            $t->decimal('original_amount', 15, 2)->nullable();
            $t->decimal('refund_amount', 15, 2)->default(0);
            $t->integer('status')->default(0);
            $t->string('approval_status', 20)->nullable();
            $t->timestamps();
        });
        Schema::create('customer_refund_settlements', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id');
            $t->string('lead_followup_id')->nullable();
            $t->string('lead_refund_id')->nullable();
            $t->decimal('approved_paid', 15, 2)->default(0);
            $t->decimal('cancellation_amount', 15, 2)->default(0);
            $t->decimal('refund_due', 15, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('customer_refund_transactions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('settlement_id');
            $t->decimal('amount', 15, 2);
            $t->timestamp('reversed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('vendors', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name');
        });
        Schema::create('lead_vendor_payments', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_id')->nullable();
            $t->string('vendor_id')->nullable();
            $t->decimal('total_vendor_service_amount', 15, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('vendor_refunds', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('lead_vendor_payment_id')->nullable();
            $t->string('status')->nullable();
            $t->decimal('refund_amount', 15, 2)->default(0);
            $t->decimal('cancellation_amount', 15, 2)->nullable();
            $t->timestamps();
        });
    }
}
