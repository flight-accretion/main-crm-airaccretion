<?php
namespace Tests\Feature;

use App\Http\Controllers\ClientController;
use App\Models\{Lead, LeadFollowup, PaymentAuditTrail, User};
use App\Services\EffectiveCustomerPayments;
use App\Services\Owner\OwnerDashboardService;
use App\Services\Reports\ProfitLossSummaryService;
use App\Services\SalesAmountCalculator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Wave 4 (working IDs W4-01..W4-10) amount-consistency regressions.
 * Runs only against the isolated QA PostgreSQL database; every test rolls back.
 */
class Wave4AmountConsistencyPostgresTest extends IsolatedWave2PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $path = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($path)) (require $path)->up();
        $this->actingAs(User::where('email', 'super-admin@wave1.invalid')->firstOrFail());
    }

    /** Booking with one submitted followup carrying approved audit(s). */
    private function booking(float $total = 28000, array $approved = [10000], int $status = 4): array
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->id = (string) Str::uuid();
        $lead->saveQuietly();
        $followup = LeadFollowup::where('lead_id', $base->id)->firstOrFail()->replicate();
        $followup->forceFill(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => $status,
            'total_amount' => $total, 'service_amount' => $total, 'discount_amount' => 0,
            'pricing_revision' => true, 'received_amount' => array_sum($approved) ?: null, 'file' => null,
            'created_at' => now()->subMinutes(30), 'updated_at' => now()->subMinutes(30)])->saveQuietly();
        $payments = collect($approved)->map(function ($amount) use ($followup) {
            $p = new PaymentAuditTrail();
            $p->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id, 'paid_amount' => $amount,
                'payment_status' => 1, 'paid_date' => now(), 'payment_method' => 'Bank Transfer',
                'created_by' => auth()->id()])->saveQuietly();
            return $p;
        });
        return [$lead, $followup, $payments];
    }

    private function followup(Lead $lead, array $attributes, int $minutesAgo): LeadFollowup
    {
        $template = LeadFollowup::where('lead_id', $lead->id)->firstOrFail()->replicate();
        $template->forceFill(array_merge(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'file' => null,
            'received_amount' => null, 'pricing_revision' => null,
            'created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now()->subMinutes($minutesAgo)], $attributes))->saveQuietly();
        return $template;
    }

    // W4-01: a later zero-total informational follow-up must not erase the booking price in the form.
    public function test_add_followup_prefill_uses_latest_valid_pricing_snapshot(): void
    {
        [$lead] = $this->booking(28000);
        $this->followup($lead, ['status' => 1, 'total_amount' => 0, 'service_amount' => 0, 'service_details' => null], 5);

        $data = app(ClientController::class)->buildLeadFollowupViewData($lead->fresh());

        $this->assertEquals(28000, (float) $data['lastFollowupTotalAmount']);
    }

    // W4-03 (scenarios 09-11): approved cash survives a later received_amount=0 follow-up; rejected is excluded.
    public function test_approved_partial_payment_survives_later_zero_and_rejected_is_excluded(): void
    {
        [$lead, $followup] = $this->booking(30000, [16363]);
        $this->followup($lead, ['status' => 10, 'total_amount' => 30000, 'received_amount' => 0], 4);
        $rejected = $this->followup($lead, ['status' => 4, 'total_amount' => 30000, 'received_amount' => 5000], 3);
        $audit = new PaymentAuditTrail();
        $audit->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $rejected->id, 'paid_amount' => 5000,
            'payment_status' => 2, 'paid_date' => now(), 'payment_method' => 'UPI', 'created_by' => auth()->id()])->saveQuietly();

        $this->assertSame(16363.0, app(EffectiveCustomerPayments::class)->approvedForLead($lead->id));
        $pl = app(ProfitLossSummaryService::class)->forFollowup(LeadFollowup::latestPricingSnapshot($lead->id));
        $this->assertEquals(16363, $pl['cash_received']);
        $this->assertEquals(30000, $pl['booking_amount'] ?? $pl['chargeable_revenue']);
    }

    // W4-07 + correction: Owner "Sales by Product" shows the same fee-adjusted achieved sales and follows a
    // revision saved under Active; Booking Profit's chargeable amount is not fee-reduced.
    public function test_owner_dashboard_uses_pricing_revision_saved_after_payment(): void
    {
        $dashboard = app(OwnerDashboardService::class);
        $method = new \ReflectionMethod($dashboard, 'productSales');
        $method->setAccessible(true);
        $month = Carbon::parse('2026-10-01');

        [$lead, $followup] = $this->ownBooking(28000);
        $this->approve($followup, 10000, '2026-10-10');
        $before = $method->invoke($dashboard, $month)['company']['total'];

        $this->followup($lead, ['status' => 1, 'total_amount' => 25000, 'service_amount' => 25000,
            'discount_amount' => 0, 'pricing_revision' => true], 1);
        $after = $method->invoke($dashboard, $month)['company']['total'];

        $this->assertEqualsWithDelta(-2700, $after - $before, 0.01);
        $this->assertEquals(22500, $this->achievement($lead, '2026-10-01', '2026-10-31')['amount']);

        $plRow = app(ProfitLossSummaryService::class)->forFollowup(LeadFollowup::latestPricingSnapshot($lead->id));
        $this->assertEquals(25000, $plRow['chargeable_revenue']);
    }

    // W4-08: an explicit zero price copied by a preserved follow-up stays zero for incentives.
    public function test_preserved_zero_total_is_authoritative_for_sales_amount(): void
    {
        $preserved = new LeadFollowup(['total_amount' => 0, 'service_amount' => 30000, 'discount_amount' => 0]);
        $preserved->pricing_revision = false;
        $legacy = new LeadFollowup(['total_amount' => 0, 'service_amount' => 30000, 'discount_amount' => 2000]);
        $legacy->pricing_revision = null;

        $this->assertSame(0.0, SalesAmountCalculator::grossTotalForFollowup($preserved));
        $this->assertSame(28000.0, SalesAmountCalculator::grossTotalForFollowup($legacy));
    }

    // W4-03 / W4-07: refund details show approved cash only (not original + approval child + rejected).
    public function test_refund_details_received_amount_is_effective_approved_cash(): void
    {
        [$lead, $submitted] = $this->booking(28000, [10000]);
        $this->followup($lead, ['status' => 8, 'total_amount' => 28000, 'received_amount' => 10000,
            'parent_followup_id' => $submitted->id], 20);
        $this->followup($lead, ['status' => 9, 'total_amount' => 28000, 'received_amount' => 4000], 15);
        $cancelled = $this->followup($lead, ['status' => 2, 'total_amount' => 28000], 1);

        $json = $this->getJson(route('admin.refunds.show', $cancelled->id))->assertOk()->json();

        $this->assertEquals(10000, data_get($json, 'received_amount', data_get($json, 'data.received_amount')));
    }

    // W4-03: a reversed payment must not fall back to the raw received_amount sum and inflate total_amount.
    public function test_exceptional_add_to_sales_ignores_raw_sum_after_reversal(): void
    {
        [$lead, $submitted, $payments] = $this->booking(8000, [10000]);
        $this->followup($lead, ['status' => 8, 'total_amount' => 8000, 'received_amount' => 10000,
            'parent_followup_id' => $submitted->id], 20);
        $this->postJson('/admin/payments/'.$payments[0]->id.'/reverse', [
            'reason' => 'Wave 4 synthetic reversal before exceptional review', 'reference' => (string) Str::uuid(),
        ])->assertOk();

        $this->postJson(route('admin.account.exceptional.add-to-sales', $submitted->id))->assertStatus(422);
        $this->assertEquals(8000, (float) DB::table('lead_followups')->where('id', $submitted->id)->value('total_amount'));
    }

    private function approve(LeadFollowup $followup, float $amount, string $paidDate): PaymentAuditTrail
    {
        $p = new PaymentAuditTrail();
        $p->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id, 'paid_amount' => $amount,
            'payment_status' => 1, 'paid_date' => $paidDate, 'payment_method' => 'Bank Transfer',
            'created_by' => auth()->id()])->saveQuietly();
        return $p;
    }

    private function vendorPayable(Lead $lead, float $amount): void
    {
        $vendorId = DB::table('vendors')->value('id');
        if (!$vendorId) $this->markTestSkipped('QA database has no vendor row.');
        DB::table('lead_vendor_payments')->insert(array_filter([
            'id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'vendor_id' => $vendorId,
            'voucher_id' => DB::table('vouchers')->value('id'),
            'total_service_amount' => 0, 'total_vendor_service_amount' => $amount,
            'payment_status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ], fn ($v) => $v !== null));
    }

    private function profit(Lead $lead): array
    {
        return app(ProfitLossSummaryService::class)->forFollowup(LeadFollowup::latestPricingSnapshot($lead->id)->fresh());
    }

    // Business rule 3-6: cross-month partial payments count once in the first month; profit is unaffected.
    public function test_cross_month_partial_payments_count_once_and_do_not_change_booking_profit(): void
    {
        [$lead, $followup] = $this->booking(28000, []);
        $this->vendorPayable($lead, 20000);
        $this->approve($followup, 10000, '2026-10-10');
        $octoberProfit = $this->profit($lead)['booking_profit'];

        $this->approve($followup, 18000, '2026-11-05');

        $cohort = app(\App\Services\Sales\SalesBookingCohortService::class);
        $this->assertTrue($cohort->leadIdsForPeriod(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'))->contains($lead->id));
        $this->assertFalse($cohort->leadIdsForPeriod(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))->contains($lead->id));
        $this->assertEquals(8000, $octoberProfit);
        $this->assertEquals(8000, $this->profit($lead)['booking_profit']);
        $this->assertEquals(28000, $this->profit($lead)['cash_received']);

        $incentives = app(\App\Services\TargetIncentiveService::class);
        $this->assertSame(1, $incentives->ledgerForPeriod(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'))->where('lead_id', $lead->id)->count());
        $this->assertSame(0, $incentives->ledgerForPeriod(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))->where('lead_id', $lead->id)->count());
    }

    // Business rule 6/9: a later pricing revision corrects the amount but keeps the original month.
    public function test_pricing_revision_after_payment_keeps_reporting_month(): void
    {
        [$lead, $followup] = $this->booking(30000, []);
        $this->approve($followup, 10000, '2026-10-10');
        $this->followup($lead, ['status' => 1, 'total_amount' => 28000, 'service_amount' => 30000,
            'discount_amount' => 2000, 'pricing_revision' => true], 1);

        $this->assertEquals(28000, $this->profit($lead)['chargeable_revenue']);
        $this->assertTrue(app(\App\Services\Sales\SalesBookingCohortService::class)
            ->leadIdsForPeriod(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'))->contains($lead->id));
        $this->assertEquals(30000, (float) DB::table('lead_followups')->where('id', $followup->id)->value('total_amount'));
    }

    // Business rule 1-2: discount applied once; multi-vendor liabilities summed once.
    public function test_discount_once_and_multi_vendor_cost_without_duplication(): void
    {
        [$lead, $followup] = $this->booking(28000, [5000]);
        $followup->forceFill(['service_amount' => 30000, 'discount_amount' => 2000])->saveQuietly();
        $this->vendorPayable($lead, 12000);
        $this->vendorPayable($lead, 6000);

        $pl = $this->profit($lead);
        $this->assertEquals(28000, $pl['chargeable_revenue']);
        $this->assertEquals(18000, $pl['vendor_cost']);
        $this->assertEquals(10000, $pl['booking_profit']);
    }

    // Business rule 2/3/8: approved refunds reduce chargeable; pending refunds and vendor installments do not.
    public function test_refunds_and_vendor_installments_are_separate_from_booking_profit(): void
    {
        [$lead, $followup] = $this->booking(28000, [28000]);
        $this->vendorPayable($lead, 20000);
        foreach ([[1000, 2], [500, 0]] as [$amount, $status]) {
            DB::table('lead_refunds')->insert(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id,
                'original_amount' => 28000, 'refund_amount' => $amount, 'refund_reason' => 'Wave 4 synthetic',
                'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
        $before = $this->profit($lead);
        DB::table('lead_vendor_payments')->where('lead_id', $lead->id)->update(['payment_status' => 2]);
        $after = $this->profit($lead);

        $this->assertEquals(27000, $before['chargeable_revenue']);
        $this->assertEquals(1000, $before['customer_refunded']);
        $this->assertEquals(7000, $before['booking_profit']);
        $this->assertEquals($before['booking_profit'], $after['booking_profit']);
        $this->assertEquals(28000, $after['cash_received']);
    }

    // Business rule 1-2: a partially paid cancellation keeps only the assessed cancellation charge.
    public function test_partially_paid_cancellation_uses_assessed_cancellation_charge(): void
    {
        [$lead, $followup] = $this->booking(28000, [10000]);
        $this->vendorPayable($lead, 1500);
        $cancelled = $this->followup($lead, ['status' => 2, 'total_amount' => 28000, 'pricing_revision' => false], 1);
        $refundId = (string) Str::uuid();
        DB::table('lead_refunds')->insert(['id' => $refundId, 'lead_followup_id' => $cancelled->id,
            'original_amount' => 10000, 'refund_amount' => 7000, 'refund_reason' => 'Cancelled',
            'status' => 2, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_refund_settlements')->insert(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'lead_followup_id' => $cancelled->id, 'lead_refund_id' => $refundId, 'approved_paid' => 10000,
            'cancellation_amount' => 3000, 'refund_due' => 7000, 'reason' => 'Cancelled',
            'assessed_by' => auth()->id(), 'assessed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->paidRefundTransaction($refundId, 7000);

        $pl = $this->profit($lead);
        $this->assertEquals(3000, $pl['chargeable_revenue']);
        $this->assertEquals(1500, $pl['vendor_cost']);
        $this->assertEquals(1500, $pl['booking_profit']);
        $this->assertEquals(10000, $pl['cash_received']);
        $this->assertEquals(7000, $pl['customer_refunded']);
    }

    // ---------------------------------------------------------------------
    // Owner-confirmed final decisions (sales target, cancellation, Booking
    // Profit, Owner card, voucher integrity, invoice versions).
    // ---------------------------------------------------------------------

    private function achievement(Lead $lead, string $from, string $to): ?array
    {
        return app(\App\Services\Sales\SalesAchievementService::class)
            ->breakdownForPeriod(Carbon::parse($from), Carbon::parse($to), [(string) $lead->representative_user_id])
            ->firstWhere('lead_id', (string) $lead->id);
    }

    /** Booking owned by the acting user, priced with one service row carrying a 10% applicable fee. */
    private function ownBooking(float $total): array
    {
        [$lead, $followup] = $this->booking($total, []);
        $lead->forceFill(['representative_user_id' => auth()->id()])->saveQuietly();
        $followup->forceFill(['service_details' => [[
            'id' => (string) DB::table('services')->value('id'), 'type' => 'service',
            'original_amount' => $total, 'discount_amount' => 0, 'final_amount' => $total, 'fees_percent' => 10,
        ]]])->saveQuietly();
        return [$lead->fresh(), $followup->fresh()];
    }

    private function incentiveRow(Lead $lead, string $from, string $to): ?array
    {
        return app(\App\Services\TargetIncentiveService::class)
            ->ledgerForPeriod(Carbon::parse($from), Carbon::parse($to))->firstWhere('lead_id', (string) $lead->id);
    }

    private function settle(Lead $lead, float $paid, float $charge, int $refundStatus): void
    {
        $total = LeadFollowup::latestPricingSnapshot($lead->id)->total_amount;
        $cancelled = $this->followup($lead, ['status' => 2, 'total_amount' => $total, 'pricing_revision' => false], 1);
        $refundId = (string) Str::uuid();
        DB::table('lead_refunds')->insert(['id' => $refundId, 'lead_followup_id' => $cancelled->id,
            'original_amount' => $paid, 'refund_amount' => $paid - $charge, 'refund_reason' => 'Cancelled',
            'status' => $refundStatus, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_refund_settlements')->insert(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'lead_followup_id' => $cancelled->id, 'lead_refund_id' => $refundId, 'approved_paid' => $paid,
            'cancellation_amount' => $charge, 'refund_due' => $paid - $charge, 'reason' => 'Cancelled',
            'assessed_by' => auth()->id(), 'assessed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        if ($refundStatus === 2 && $paid > $charge) {
            $this->paidRefundTransaction($refundId, $paid - $charge);
        }
    }

    /**
     * A settlement-linked refund only reaches status 2 (Paid) with a due amount
     * through CustomerRefundTwoStepController::pay(), which always records the
     * customer_refund_transactions row. Fixtures must mirror that real state.
     */
    private function paidRefundTransaction(string $refundId, float $amount): void
    {
        DB::table('customer_refund_transactions')->insert(['id' => (string) Str::uuid(),
            'settlement_id' => DB::table('customer_refund_settlements')->where('lead_refund_id', $refundId)->value('id'),
            'request_id' => (string) Str::uuid(), 'amount' => $amount, 'refund_type' => 'Bank Transfer',
            'refund_date' => now()->toDateString(), 'refund_proof' => 'wave4-synthetic-proof.pdf',
            'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
    }

    // Owner correction example: 28,000 booking, 10% fees -> 25,200 target achievement and incentive basis
    // in the first-approval month; the next month's installment adds 0. Booking Profit is not fee-reduced.
    public function test_fee_deducted_achievement_and_incentive_count_once_in_first_approval_month(): void
    {
        [$lead, $followup] = $this->ownBooking(28000);
        $this->vendorPayable($lead, 20000);
        $this->approve($followup, 14000, '2026-10-10');
        $this->approve($followup, 14000, '2026-11-05');

        $this->assertEquals(25200, $this->achievement($lead, '2026-10-01', '2026-10-31')['amount']);
        $this->assertEquals(25200, $this->incentiveRow($lead, '2026-10-01', '2026-10-31')['amount']);
        $this->assertNull($this->achievement($lead, '2026-11-01', '2026-11-30'));
        $this->assertNull($this->incentiveRow($lead, '2026-11-01', '2026-11-30'));

        $pl = $this->profit($lead);
        $this->assertEquals(28000, $pl['chargeable_revenue']);
        $this->assertEquals(8000, $pl['booking_profit']);
    }

    // Same metric everywhere: Target page, Sales dashboard and notifications read SalesAchievementService.
    public function test_target_dashboard_and_notification_share_fee_adjusted_achievement(): void
    {
        [$lead, $followup] = $this->ownBooking(28000);
        $this->approve($followup, 14000, '2026-10-10');
        $userId = (string) auth()->id();
        $service = app(\App\Services\Sales\SalesAchievementService::class)->amountForUsers([$userId], 2026, 10);

        $dashboard = app(\App\Http\Controllers\DashboardController::class)
            ->calculateAchievedAmountForRepIds([$userId], 2026, 10);
        $notification = new \ReflectionMethod(\App\Http\Controllers\SalesExecutiveNotificationController::class, 'getSalesCompleted');
        $notification->setAccessible(true);
        $notified = $notification->invoke(app(\App\Http\Controllers\SalesExecutiveNotificationController::class), $userId, 2026, 10);

        // Target page path; the synthetic target row is not persisted (UPDATE touches 0 rows).
        $target = new \App\Models\Target();
        $target->forceFill(['id' => (string) Str::uuid(), 'sales_executive_id' => $userId, 'year' => 2026, 'month' => 10]);
        $target->exists = true;
        $target->syncOriginal();
        $targetAchieved = $target->updateAchievedAmount();

        $this->assertGreaterThanOrEqual(25200, $service);
        $this->assertEqualsWithDelta($service, $dashboard, 0.01);
        $this->assertEqualsWithDelta($service, (float) $notified, 0.01);
        $this->assertEqualsWithDelta($service, $targetAchieved, 0.01);
    }

    // KPI export "achieved" previously counted a booking again in any month with an approved installment.
    public function test_kpi_export_achievement_does_not_recount_next_month_installment(): void
    {
        [$lead, $followup] = $this->ownBooking(28000);
        $this->approve($followup, 14000, '2026-10-10');
        $this->approve($followup, 14000, '2026-11-05');
        $userId = (string) auth()->id();
        $export = new \App\Exports\KPIReportIndividualExport([], $userId);
        $stats = new \ReflectionMethod($export, 'calculateTargetStatsForRep');
        $stats->setAccessible(true);
        $service = app(\App\Services\Sales\SalesAchievementService::class);

        $this->assertEqualsWithDelta($service->amountForUsers([$userId], 2026, 10),
            $stats->invoke($export, $userId, ['year' => 2026, 'month' => 10])['achieved_amount'], 0.01);
        $this->assertEqualsWithDelta($service->amountForUsers([$userId], 2026, 11),
            $stats->invoke($export, $userId, ['year' => 2026, 'month' => 11])['achieved_amount'], 0.01);
        $this->assertNull($service->breakdownForPeriod(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'), [$userId])
            ->firstWhere('lead_id', (string) $lead->id));
    }

    // Option A: the saved assessment immediately revises achievement and incentive basis in the original cohort.
    public function test_cancellation_revises_original_cohort_and_incentive_basis(): void
    {
        [$lead, $followup] = $this->ownBooking(30000);
        $this->approve($followup, 10000, '2026-10-10');
        $incentiveBefore = $this->incentiveRow($lead, '2026-10-01', '2026-10-31')['amount'];
        $this->assertEquals(27000, $incentiveBefore);

        $this->settle($lead, 10000, 3000, 0);
        $refund = DB::table('lead_refunds')->whereIn('lead_followup_id', DB::table('lead_followups')->where('lead_id', $lead->id)->select('id'));
        foreach (['pending', 'rejected', null] as $undecided) {
            (clone $refund)->update(['approval_status' => $undecided]);
            $waiting = $this->achievement($lead, '2026-10-01', '2026-10-31');
            $this->assertEquals(27000, $waiting['amount']);
            $this->assertTrue($waiting['pending_review']);
        }
        (clone $refund)->update(['approval_status' => 'approved']);

        $row = $this->achievement($lead, '2026-10-01', '2026-10-31');
        $this->assertEquals(2700, $row['amount']);
        $this->assertSame('cancellation_settlement', $row['basis']);
        $this->assertFalse($row['pending_review']);
        $this->assertNull($this->achievement($lead, '2026-11-01', '2026-12-31'));
        $this->assertEquals(2700, $this->incentiveRow($lead, '2026-10-01', '2026-10-31')['amount']);
        $this->assertEquals(30000, (float) DB::table('lead_followups')->where('id', $followup->id)->value('total_amount'));
    }

    // Decision 2: cancelled without an assessed settlement -> explicit pending review, no fabricated charge.
    public function test_unsettled_cancellation_is_flagged_pending_review(): void
    {
        [$lead, $followup] = $this->ownBooking(30000);
        $this->approve($followup, 10000, '2026-10-10');
        $this->followup($lead, ['status' => 2, 'total_amount' => 30000, 'pricing_revision' => false], 1);

        $row = $this->achievement($lead, '2026-10-01', '2026-10-31');
        $this->assertTrue($row['pending_review']);
        $this->assertEquals(27000, $row['amount']);
        $this->assertTrue($this->profit($lead)['cancellation_review_pending']);
    }

    // A refunded cancellation settlement is not double-reduced: achievement = fee-adjusted charge,
    // Booking Profit chargeable = the charge itself (no sales fee deduction).
    public function test_cancellation_charge_is_not_double_reduced_after_refund_is_paid(): void
    {
        [$lead, $followup] = $this->ownBooking(30000);
        $this->approve($followup, 10000, '2026-10-10');
        $this->settle($lead, 10000, 3000, 2);

        $this->assertEquals(2700, $this->achievement($lead, '2026-10-01', '2026-10-31')['amount']);
        $this->assertEquals(3000, $this->profit($lead)['chargeable_revenue']);
        $this->assertEquals(7000, $this->profit($lead)['customer_refunded']);
    }

    /**
     * Cases excluded from the Owner eligible booking summary under approved rule E
     * (OwnerDashboardService::ownerRefundPositions):
     * - approved unpaid: refund_due > 0 and the linked refund is approved;
     * - completed / full / partial (with fees) / cross-month: an effective refund transaction;
     * - refund payment corrected: transaction reversed, but the approved obligation remains;
     * - legacy processed refund: an unlinked positive refund with status 2 (refunded);
     * - legacy approved unpaid / processing: status 0 or 1 with an approved decision;
     * - partially paid refund: an effective refund transaction.
     * Kept: no refund, pending, rejected, edited (pending) assessments, a zero refund
     * (cancellation with no refund), a cancellation without a settlement, and legacy
     * pending, rejected or unapproved refunds.
     */
    private const OWNER_RULE_E_EXCLUDED = [
        'approved unpaid', 'completed refund', 'full refund', 'partial cancellation',
        'partial cancellation with fees', 'cross-month installments', 'refund payment corrected',
        'legacy processed refund', 'legacy approved unpaid', 'legacy approved processing with fees',
        'partially paid refund',
    ];

    public static function salesReconciliationCases(): array
    {
        return [
            'normal paid' => [20000, null, null, 0, 20000],
            'normal partial' => [10000, null, null, 0, 20000],
            // A cancellation charge replaces the booking value only once its refund is
            // approved or completed.
            'saved pending' => [20000, 5000, 'pending', 0, 20000],
            'saved unapproved' => [20000, 5000, null, 0, 20000],
            'approved unpaid' => [20000, 5000, 'approved', 0, 5000],
            'rejected assessment' => [20000, 5000, 'rejected', 0, 20000],
            'completed refund' => [20000, 5000, 'paid', 0, 5000],
            'full refund' => [20000, 0, 'paid', 0, 0],
            'partial cancellation' => [10000, 3000, 'paid', 0, 3000],
            'partial cancellation with fees' => [10000, 3000, 'paid', 10, 2700],
            'cancellation with no refund' => [20000, 20000, 'paid', 0, 20000],
            'cross-month installments' => [20000, 5000, 'paid', 0, 5000, true],
            'refund payment corrected' => [20000, 5000, 'corrected', 0, 5000],
            'assessment edited' => [10000, 3000, 'edited', 0, 20000],
            'missing settlement' => [10000, null, 'missing', 0, 20000],
            'legacy processed refund' => [10000, null, 'legacy', 10, 11000],
            // Approved decision 2026-12-25: only approved or effectively paid legacy refunds
            // reduce Sales Amount. Legacy refund of 7,000 = [status, approval_status].
            'legacy pending refund' => [10000, null, 'legacy', 0, 20000, false, [1, 'pending']],
            'legacy rejected refund' => [10000, null, 'legacy', 0, 20000, false, [1, 'rejected']],
            'legacy unapproved processing' => [10000, null, 'legacy', 0, 20000, false, [1, null]],
            'legacy approved unpaid' => [10000, null, 'legacy', 0, 13000, false, [0, 'approved']],
            'legacy approved processing with fees' => [10000, null, 'legacy', 10, 11000, false, [1, 'approved']],
            // Two-step refund of 15,000 approved and partly paid (6,000): the 5,000 settlement
            // charge is the basis; the refund is never subtracted from it again.
            'partially paid refund' => [20000, 5000, 'partial', 0, 5000],
        ];
    }

    /** @dataProvider salesReconciliationCases */
    public function test_sales_reconciliation_after_assessment(
        float $paid, ?float $charge, ?string $decision, float $feePercent,
        float $expected, bool $installments = false, ?array $legacyRefund = null
    ): void {
        [$legacyStatus, $legacyApproval] = $legacyRefund ?? [2, null];
        $year = 2041;
        $month = 10;
        $from = Carbon::parse('2041-10-01');
        $to = Carbon::parse('2041-10-31');
        $rep = (string) auth()->id();
        $achievement = app(\App\Services\Sales\SalesAchievementService::class);
        $incentives = app(\App\Services\TargetIncentiveService::class);
        $owner = app(OwnerDashboardService::class);
        $beforeAchievement = $achievement->amountForUsers([$rep], $year, $month);
        $beforeLedger = $incentives->ledgerForPeriod($from, $to)->sum('amount');
        $beforeOwnerCompany = $owner->productSales($from, $to, true)['company'];
        $beforeOwner = $beforeOwnerCompany['total'];
        // The fixture booking has no product: the filtered (row aggregation) path uses that key.
        $personScope = ['scope' => 'company', 'product' => 'unknown'];
        $beforeOwnerPerson = $owner->filteredProductSales($from, $personScope, null, $to);

        [$lead, $followup] = $this->ownBooking(20000);
        $lead->forceFill(['created_at' => $from])->saveQuietly();
        $details = $followup->service_details;
        $details[0]['fees_percent'] = $feePercent;
        $followup->forceFill(['service_details' => $details])->saveQuietly();
        $this->vendorPayable($lead, 1000);
        $this->approve($followup, $installments ? $paid / 2 : $paid, '2041-10-10');
        if ($installments) {
            $this->approve($followup, $paid / 2, '2041-11-05');
        }

        if ($charge !== null) {
            $this->settle($lead, $paid, $decision === 'edited' ? 8000 : $charge, in_array($decision, ['paid', 'corrected'], true) ? 2 : 0);
            $settlement = DB::table('customer_refund_settlements')->where('lead_id', $lead->id)->first();
            DB::table('lead_refunds')->where('id', $settlement->lead_refund_id)->update([
                'approval_status' => in_array($decision, ['paid', 'corrected', 'partial'], true) ? 'approved' : ($decision === 'edited' ? 'pending' : $decision),
            ]);
            if ($decision === 'partial') {
                $this->paidRefundTransaction($settlement->lead_refund_id, 6000);
            }
            DB::table('customer_refund_transactions')->where('settlement_id', $settlement->id)
                ->update(['refund_date' => '2041-11-05']);
            if ($decision === 'corrected') {
                DB::table('customer_refund_transactions')->where('settlement_id', $settlement->id)->update([
                    'reversed_at' => now(), 'reversed_by' => auth()->id(), 'reversal_reason' => 'Synthetic correction',
                ]);
            }
            if ($decision === 'edited') {
                DB::table('customer_refund_settlements')->where('id', $settlement->id)->update([
                    'cancellation_amount' => $charge, 'refund_due' => $paid - $charge,
                ]);
                DB::table('lead_refunds')->where('id', $settlement->lead_refund_id)->update(['refund_amount' => $paid - $charge]);
            }
        } elseif (in_array($decision, ['missing', 'legacy'], true)) {
            $cancelled = $this->followup($lead, ['status' => 2, 'total_amount' => 20000, 'pricing_revision' => false], 1);
            if ($decision === 'legacy') {
                DB::table('lead_refunds')->insert(['id' => (string) Str::uuid(), 'lead_followup_id' => $cancelled->id,
                    'original_amount' => $paid, 'refund_amount' => 7000, 'refund_reason' => 'Historical refund fixture',
                    'status' => $legacyStatus, 'approval_status' => $legacyApproval,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $filters = ['year' => $year, 'month' => $month];
        $export = new \App\Exports\SalesReportExport($filters, collect([$lead->id]));
        $salesRows = collect(iterator_to_array($export->generator(), false));
        $this->assertCount(1, $salesRows);
        $sale = $salesRows->first();
        $this->assertEquals($expected, $sale->sales_amount);
        $this->assertIsFloat($sale->sales_amount);
        $this->assertEquals($paid, $sale->received_amount);

        $request = \Illuminate\Http\Request::create('/admin/report/sales', 'GET', $filters);
        $request->setUserResolver(fn () => auth()->user());
        $request->setLaravelSession(app('session.store'));
        $screen = collect(app(\App\Http\Controllers\ReportController::class)->salesReport($request)->getData()['salesData']);
        $this->assertEquals($expected, $screen->firstWhere('lead_id', $lead->id)->sales_amount);

        // Sales-Adjusted Refund Amount (approved 2026-12-25): only approved or effectively paid
        // customer refunds, identical on screen and export; pending, rejected and unapproved
        // refunds are excluded.
        $settlementRefundCounts = in_array($decision, ['approved', 'paid', 'corrected', 'partial'], true);
        $legacyRefundCounts = $decision === 'legacy' && ($legacyStatus === 2 || $legacyApproval === 'approved');
        $expectedSalesRefund = $charge !== null ? ($settlementRefundCounts ? $paid - $charge : 0) : ($legacyRefundCounts ? 7000 : 0);
        $this->assertEquals($expectedSalesRefund, $sale->refund_amount, 'export Sales-Adjusted Refund Amount');
        $this->assertEquals($expectedSalesRefund, $screen->firstWhere('lead_id', $lead->id)->refund_amount, 'screen Sales-Adjusted Refund Amount');
        $this->assertContains('Sales-Adjusted Refund Amount', $export->headings());
        if ($charge === null || !$settlementRefundCounts) {
            // Without a decided cancellation charge the column reconciles to Sales Amount exactly:
            // net booking value after fees minus the deducted refund.
            $this->assertEquals(round(20000 * (1 - $feePercent / 100) - $expectedSalesRefund, 2), $sale->sales_amount);
        }
        $this->assertEquals($expected, $this->achievement($lead, '2041-10-01', '2041-10-31')['amount']);
        $this->assertEquals($expected, $this->incentiveRow($lead, '2041-10-01', '2041-10-31')['amount']);
        $this->assertEquals($expected, $achievement->amountForUsers([$rep], $year, $month) - $beforeAchievement);
        $this->assertEquals($expected, $incentives->ledgerForPeriod($from, $to)->sum('amount') - $beforeLedger);
        $this->assertEquals($expected, $owner->productSales($from, $to, true)['company']['total'] - $beforeOwner);

        $target = new \App\Models\Target();
        $target->forceFill(['id' => (string) Str::uuid(), 'sales_executive_id' => $rep, 'year' => $year, 'month' => $month,
            'target_amount' => 20000, 'achieved_amount' => 20000, 'status' => 'active', 'incentive_enabled' => true,
            'incentive_basis' => 'individual', 'incentive_multiplier' => 0.01, 'incentive_eligibility_slab_amount' => 1000]);
        $expectedIncentive = $expected >= 1000 ? round($expected * 0.01, 2) : 0;
        $reportService = app(\App\Services\TargetIncentiveReportService::class);
        $index = array_search('Sales Amount', $export->headings(), true);
        foreach ([true, false] as $singlePerson) {
            $report = $reportService->build(collect([auth()->user()]), collect([$target]), $year, $month, $singlePerson);
            $this->assertCount(1, $report['detail']);
            $this->assertEquals($expected, $report['detail']->first()[$index]);
            $this->assertEquals($expected + $beforeAchievement, $report['summary']->first()[5]);
            $this->assertEquals($expected, $report['summary']->first()[8]);
            $this->assertEquals($expectedIncentive, $report['summary']->first()[10]);
            $this->assertEquals($expectedIncentive, $report['detail']->first()[21]);
        }

        $payload = new \ReflectionMethod(\App\Http\Controllers\TargetController::class, 'targetPayload');
        $payload->setAccessible(true);
        $this->assertEquals($expected, $payload->invoke(app(\App\Http\Controllers\TargetController::class), $target, true)['achieved_amount']);

        if ($decision === 'paid' && ($charge === 3000.0 || $charge === 0.0)) {
            $this->assertCancellationExportFiles($export, $report, $expected, $expectedIncentive, $rep);
        }

        foreach ([(new \App\Exports\KPIReportExport([]))->sheets()[0], new \App\Exports\KPIReportIndividualExport([], $rep)] as $kpi) {
            $stats = new \ReflectionMethod($kpi, 'calculateTargetStatsForRep');
            $stats->setAccessible(true);
            $this->assertEquals($expected + $beforeAchievement, $stats->invoke($kpi, $rep, $filters)['achieved_amount']);
        }

        // P&L is unchanged by the Sales Amount refund decision: it still deducts legacy refunds
        // in status 1 or 2 (ProfitLossSummaryService), and two-step refunds by effective payments.
        $financial = $this->profit($lead);
        $plLegacyRefund = $decision === 'legacy' && in_array($legacyStatus, [1, 2], true) ? 7000 : 0;
        $chargeable = $charge ?? (20000 - $plLegacyRefund);
        $this->assertEquals($chargeable, $financial['chargeable_revenue']);
        $this->assertEquals($chargeable - 1000, $financial['booking_profit']);
        $expectedRefundPaid = $decision === 'paid' ? $paid - $charge
            : ($decision === 'partial' ? 6000 : $plLegacyRefund);
        $this->assertEquals($expectedRefundPaid, $financial['customer_refunded']);

        // Owner rule E (approved): the eligible booking summary excludes a booking with an approved
        // or effectively paid positive customer refund. The shared Sales Amount above is unchanged.
        $eligible = !in_array($this->dataName(), self::OWNER_RULE_E_EXCLUDED, true);
        // Owner chargeable: the settlement charge, otherwise the booking value (refunds never reduce it).
        $ownerChargeable = $charge ?? 20000;
        $afterOwnerCompany = $owner->productSales($from, $to, true)['company'];
        $afterOwnerPerson = $owner->filteredProductSales($from, $personScope, null, $to);
        foreach ([[$beforeOwnerCompany, $afterOwnerCompany], [$beforeOwnerPerson, $afterOwnerPerson]] as [$before, $after]) {
            $this->assertEquals($expected, $after['total'] - $before['total'], 'shared Sales Amount');
            $this->assertSame(1, $after['sales_bookings'] - $before['sales_bookings'], 'shared sales booking');
            $this->assertSame($eligible ? 1 : 0, $after['bookings'] - $before['bookings'], 'rule E eligible booking');
            $this->assertEquals($eligible ? $ownerChargeable : 0, $after['chargeable_amount'] - $before['chargeable_amount']);
            $this->assertEquals($eligible ? 1000 : 0, $after['vendor_cost'] - $before['vendor_cost']);
        }
        $this->assertEquals(
            $eligible ? $ownerChargeable - 1000 : 0,
            round($afterOwnerPerson['profit_amount'] - $beforeOwnerPerson['profit_amount'], 2),
            'Owner Booking Profit follows rule E'
        );

        // Owner's chart and product total both attribute the retained sale to the original cohort.
        Carbon::setTestNow(Carbon::parse('2041-11-30'));
        try {
            $chart = new \ReflectionMethod($owner, 'salesChart');
            $chart->setAccessible(true);
            $series = $chart->invoke($owner, ['start' => $from, 'last_day' => $to, 'months' => 1]);
            $this->assertEquals($expected + $beforeOwner, array_sum($series['company']));
            $this->assertEquals($expected, $series['company'][9]);
            $series = $chart->invoke($owner, ['start' => $from, 'last_day' => Carbon::parse('2041-11-30'), 'months' => 2]);
            $this->assertEquals([$expected + $beforeOwner, 0], $series['company']);
        } finally {
            Carbon::setTestNow();
        }
        $this->assertNull($this->achievement($lead, '2041-11-01', '2041-11-30'));
        $this->assertNull($this->incentiveRow($lead, '2041-11-01', '2041-11-30'));
    }

    private function assertCancellationExportFiles(\App\Exports\SalesReportExport $sales, array $report, float $amount, float $incentive, string $rep): void
    {
        $workbook = new \App\Exports\TargetIncentiveWorkbookExport($report['detail'], $report['summary']);
        foreach ([$sales, $workbook] as $export) {
            $path = tempnam(sys_get_temp_dir(), 'crm-sales-');
            try {
                file_put_contents($path, \Maatwebsite\Excel\Facades\Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX));
                // Restore the ordinary reader binder after the incentive writer's
                // custom text binder, which otherwise reads untyped numeric XML as strings.
                \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder());
                $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
                $detail = $book->getSheet(0);
                $this->assertSame('n', $detail->getCell('H2')->getDataType(), get_class($export).' H2='.var_export($detail->getCell('H2')->getValue(), true));
                $this->assertEquals($amount, $detail->getCell('H2')->getValue());
                if ($export === $workbook) {
                    $this->assertEquals($amount, $detail->getCell('H3')->getCalculatedValue());
                    $this->assertEquals($incentive, $detail->getCell('V3')->getCalculatedValue());
                    $summary = $book->getSheet(1);
                    $this->assertSame('n', $summary->getCell('I2')->getDataType());
                    $this->assertEquals($amount, $summary->getCell('I2')->getValue());
                    $this->assertEquals($incentive, $summary->getCell('K3')->getCalculatedValue());
                }
                $book->disconnectWorksheets();
            } finally {
                @unlink($path);
            }
        }

        $kpiFilters = ['month' => '2041-10', 'representative_user_id' => $rep];
        $kpiCompany = new \App\Exports\KPIReportExport($kpiFilters);
        $kpiPerson = new \App\Exports\KPIReportIndividualExport($kpiFilters, $rep);
        foreach ([$kpiCompany, $kpiPerson] as $export) {
            $path = tempnam(sys_get_temp_dir(), 'crm-kpi-');
            try {
                file_put_contents($path, \Maatwebsite\Excel\Facades\Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX));
                \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder());
                $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
                $sheet = $book->getSheet(0);
                if ($export === $kpiCompany) {
                    $cell = $sheet->getCell('H2');
                } else {
                    $cell = $sheet->getCell('B' . ($sheet->getHighestDataRow() - 1));
                }
                $this->assertSame('n', $cell->getDataType());
                $this->assertEquals($amount, $cell->getValue());
                $book->disconnectWorksheets();
            } finally {
                @unlink($path);
            }
        }

        $incentiveDetail = new \App\Exports\TargetIncentiveSalesExport($report['detail'], false);
        $salesCsv = new \App\Exports\SalesReportExport(['year' => 2041, 'month' => 10, 'format' => 'csv']);
        foreach ([$salesCsv, $incentiveDetail] as $export) {
            $stream = fopen('php://temp', 'w+');
            try {
                fwrite($stream, \Maatwebsite\Excel\Facades\Excel::raw($export, \Maatwebsite\Excel\Excel::CSV));
                rewind($stream);
                $headings = fgetcsv($stream);
                $row = fgetcsv($stream);
                $this->assertSame('Sales Amount', $headings[7]);
                $this->assertTrue(is_numeric($row[7]), get_class($export).' CSV amount='.$row[7]);
                $this->assertEquals($amount, (float) $row[7]);
                if ($export === $incentiveDetail) {
                    $total = fgetcsv($stream);
                    $this->assertSame('TOTAL', $total[0]);
                    $this->assertEquals($amount, (float) $total[7]);
                    $this->assertEquals($incentive, (float) $total[21]);
                }
            } finally {
                fclose($stream);
            }
        }
    }

    // Acceptance 8: Owner Booking Profit equals the P&L report's booking profit for the same month and scope.
    public function test_owner_booking_profit_reconciles_with_profit_loss_report(): void
    {
        [$lead, $followup] = $this->ownBooking(28000);
        $this->vendorPayable($lead, 20000);
        $this->approve($followup, 14000, '2026-10-10');

        $owner = app(OwnerDashboardService::class)->overview(Carbon::parse('2026-10-01'))['health'];
        $report = $this->get(route('admin.report.profit-loss', [
            'from_payment_date' => '2026-10-01', 'to_payment_date' => '2026-10-31',
        ]))->assertOk()->viewData('profitSummary');

        $this->assertEqualsWithDelta((float) $report['gross_profit'], (float) $owner['booking_profit'], 0.01);
        $this->assertEqualsWithDelta(
            app(ProfitLossSummaryService::class)->forPeriod(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'))['booking_profit'],
            (float) $owner['booking_profit'], 0.01
        );

        // The Owner link parameters (Monthly and Custom) resolve to the same cohort as the cards.
        $monthly = $this->get(route('admin.report.profit-loss', ['period' => 'monthly', 'month' => '2026-10']))
            ->assertOk()->viewData('profitSummary');
        $this->assertEqualsWithDelta((float) $owner['booking_profit'], (float) $monthly['gross_profit'], 0.01);

        $customPeriod = \App\Services\Owner\OwnerReportingPeriod::fromInput(
            ['period' => 'custom', 'from_month' => '2026-09', 'to_month' => '2026-10']
        );
        $ownerCustom = app(OwnerDashboardService::class)->overviewForPeriod($customPeriod)['health'];
        $custom = $this->get(route('admin.report.profit-loss', $customPeriod['query']))
            ->assertOk()->viewData('profitSummary');
        $this->assertEqualsWithDelta((float) $ownerCustom['booking_profit'], (float) $custom['gross_profit'], 0.01);

        // Both months of a Custom period are included; the next month is not (half-open boundary).
        $cohort = app(\App\Services\Sales\SalesBookingCohortService::class);
        $this->assertTrue($cohort->leadIdsForPeriod($customPeriod['start'], $customPeriod['last_day'])->contains($lead->id));
        $this->assertFalse($cohort->leadIdsForPeriod(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))->contains($lead->id));

        // A period and explicit payment dates together are ambiguous and rejected.
        $this->get(route('admin.report.profit-loss', [
            'period' => 'monthly', 'month' => '2026-10', 'from_payment_date' => '2026-10-01',
        ]))->assertSessionHasErrors('period');
        $this->get(route('admin.report.profit-loss', ['period' => 'quarterly']))->assertSessionHasErrors('period');
    }

    private function voucherFixture(float $customer = 28000, float $vendor = 20000): array
    {
        [$lead, $followup] = $this->booking($customer, [14000]);
        $ops = User::where('status', 1)->whereHas('userType', fn ($q) => $q->where('user_type', \App\Models\UserType::OPERATIONS_MANAGER))->first();
        $service = \App\Models\Service::where('service', 'Wave One Invoice QA')->first();
        $vendorRow = \App\Models\Vendor::where('email', 'invoice-vendor@wave1.invalid')->first();
        if (!$ops || !$service || !$vendorRow) $this->markTestSkipped('QA seed lacks Operations user, service or vendor.');
        $voucher = \App\Models\Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'operation_team_user_id' => $ops->id, 'status' => 1]);
        $payload = ['lead_id' => $lead->id, 'client_name' => $lead->client->name, 'client_email' => $lead->client->email,
            'client_phone' => '9999990004', 'operation_team_user_id' => $ops->id,
            'services' => [['service_id' => $service->id, 'vendor_id' => $vendorRow->id, 'amount' => $customer, 'vendor_amount' => $vendor]],
            'passengers' => [['name' => 'Wave Four Passenger', 'age' => 30]]];
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));
        return [$lead, $followup, $voucher, $payload, $vendorRow];
    }

    // Acceptance 9: a customer-amount correction keeps paid vendor history and status; removing a paid vendor is refused.
    public function test_paid_vendor_history_survives_voucher_correction(): void
    {
        [$lead, $followup, $voucher, $payload, $vendorRow] = $this->voucherFixture();
        $lvp = \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->sole();
        $paid = \App\Models\VendorPayment::create(['id' => (string) Str::uuid(), 'lead_vendor_payment_id' => $lvp->id,
            'payment_method' => 'Bank Transfer', 'paid_amount' => 20000, 'paid_date' => now()->toDateString(), 'status' => 1]);
        $lvp->update(['payment_status' => 'paid']);
        $audits = DB::table('payment_audit_trail')->where('lead_followup_id', $followup->id)->get()->toJson();

        $payload['services'][0]['amount'] = 27000;
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));

        $recreated = \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->sole();
        $this->assertSame('paid', $recreated->payment_status);
        $this->assertSame($recreated->id, $paid->fresh()->lead_vendor_payment_id);
        $this->assertEquals(20000, (float) $recreated->total_vendor_service_amount);
        $this->assertSame($audits, DB::table('payment_audit_trail')->where('lead_followup_id', $followup->id)->get()->toJson());

        $otherVendor = \App\Models\Vendor::where('id', '!=', $vendorRow->id)->first();
        if ($otherVendor) {
            $payload['services'][0]['vendor_id'] = $otherVendor->id;
            $this->post(route('admin.vouchers.store'), $payload)->assertRedirect()->assertSessionHas('error');
            $this->assertSame($recreated->id, \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->sole()->id);
            $this->assertSame($recreated->id, $paid->fresh()->lead_vendor_payment_id);
        }
    }

    // Item 6: duplicate service rows are refused (they doubled the invoice total).
    public function test_voucher_refuses_duplicate_service_rows(): void
    {
        [$lead, , $voucher, $payload] = $this->voucherFixture();
        $payload['services'][] = $payload['services'][0];
        $before = \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->get()->toJson();

        $this->post(route('admin.vouchers.store'), $payload)->assertSessionHasErrors('services.1.service_id');
        $this->assertSame($before, \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->get()->toJson());
    }

    // Item 6: ride details of a completed ride cannot be changed through the voucher.
    public function test_completed_ride_details_cannot_be_changed_through_voucher(): void
    {
        [$lead, , $voucher, $payload] = $this->voucherFixture();
        $ride = \App\Models\LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'from_place' => 'Mumbai', 'to_place' => 'Pune', 'from_date' => '2026-10-20 09:00:00',
            'to_date' => '2026-10-20 10:00:00', 'is_tba' => false]);
        $this->followup($lead, ['status' => 5], 1);

        $payload['rides'] = [['id' => $ride->id, 'from_place' => 'Goa', 'to_place' => 'Pune', 'service_date' => '2026-10-20',
            'time_from' => '09:00', 'time_to' => '10:00']];
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect()->assertSessionHas('error');
        $this->assertSame('Mumbai', $ride->fresh()->from_place);

        $payload['rides'][0]['from_place'] = 'Mumbai';
        $payload['services'][0]['amount'] = 27500;
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));
    }

    // Item 6: vendor-only extras survive a voucher re-save as vendor liabilities with zero customer amount.
    public function test_vendor_only_extras_are_persisted_not_deleted(): void
    {
        $vendorExtra = \App\Models\ExtraService::create(['id' => (string) Str::uuid(), 'extra_service' => 'Wave Four Vendor Fuel',
            'extra_service_amount' => 0, 'status' => 1, 'usage_scope' => \App\Models\ExtraService::SCOPE_VENDOR]);
        [$lead, , $voucher, $payload, $vendorRow] = $this->voucherFixture();
        $payload['vendor_extra_services'] = [['vendor_id' => $vendorRow->id, 'items' => [
            $vendorExtra->id => ['extra_service_id' => $vendorExtra->id, 'selected' => '1', 'amount' => 1500],
        ]]];

        foreach ([1, 2] as $_) {
            $this->post(route('admin.vouchers.store'), $payload)->assertRedirect();
            $this->assertNull(session('error'), (string) session('error'));
        }

        $detail = \App\Models\LeadVendorPaymentDetail::whereIn('lead_vendor_payment_id',
            \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->pluck('id'))
            ->where('service_id', $vendorExtra->id)->sole();
        $this->assertEquals(0, (float) $detail->service_amount);
        $this->assertEquals(1500, (float) $detail->vendor_service_amount);
    }

    // Item 6: a legacy voucher without customer detail rows uses the current pricing snapshot, not a stale payment copy.
    public function test_invoice_fallback_uses_current_pricing_snapshot(): void
    {
        [$lead, $followup] = $this->booking(30000, [10000]);
        $this->followup($lead, ['status' => 1, 'total_amount' => 28000, 'service_amount' => 30000,
            'discount_amount' => 2000, 'pricing_revision' => true], 1);
        $method = new \ReflectionMethod(\App\Http\Controllers\InvoiceController::class, 'fallbackInvoiceBookingTotal');
        $method->setAccessible(true);

        $this->assertEquals(28000, $method->invoke(app(\App\Http\Controllers\InvoiceController::class), $lead, $followup));
    }

    // Acceptance 10: regeneration adds a version; earlier versions, invoice number and status stay unchanged.
    public function test_invoice_version_history_is_immutable_on_regeneration(): void
    {
        $migration = database_path('migrations/2026_11_21_143358_create_invoice_versions_table.php');
        if (!\Illuminate\Support\Facades\Schema::hasTable('invoice_versions') && is_file($migration)) {
            require_once $migration;
            (new \CreateInvoiceVersionsTable())->up();
        }
        [$lead, , $voucher] = $this->voucherFixture();
        $lead->client->update(['gst_number' => null, 'company_name' => null]);
        $paths = [];
        try {
            $this->postJson(route('admin.account.invoices.generate', $voucher->id), ['gst_number' => '', 'company_name' => ''])
                ->assertOk()->assertJsonPath('success', true);
            $invoice = \App\Models\Invoice::where('voucher_id', $voucher->id)->sole();
            $this->assertEmpty($invoice->gst_number);
            $v1 = \App\Models\InvoiceVersion::where('invoice_id', $invoice->id)->sole();
            $v1Before = $v1->getAttributes();
            $paths[] = $v1->pdf_path;

            $level = \Illuminate\Support\Facades\DB::transactionLevel();
            $this->postJson(route('admin.account.invoices.generate', $voucher->id), ['gst_number' => '', 'company_name' => ''])
                ->assertOk()->assertJsonPath('invoice_id', $invoice->invoice_id);
            $this->assertSame($level, \Illuminate\Support\Facades\DB::transactionLevel());
            $this->assertSame(1, \App\Models\InvoiceVersion::where('invoice_id', $invoice->id)->count());

            $this->postJson(route('admin.account.invoices.regenerate', $invoice->id))->assertOk()->assertJsonPath('success', true);

            $versions = \App\Models\InvoiceVersion::where('invoice_id', $invoice->id)->orderBy('version_number')->get();
            $paths = array_merge($paths, $versions->pluck('pdf_path')->all());
            $this->assertSame([1, 2], $versions->pluck('version_number')->all());
            $this->assertSame($v1Before, $versions->first()->fresh()->getAttributes());
            $this->assertSame($v1Before['pdf_sha256'], hash('sha256', \Illuminate\Support\Facades\Storage::disk('local')->get($v1->pdf_path)));
            $this->assertSame($invoice->invoice_id, $invoice->fresh()->invoice_id);
            $this->assertSame((int) $invoice->status, (int) $invoice->fresh()->status);
        } finally {
            foreach (array_unique(array_filter($paths)) as $path) \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
        }
    }

    // ---------------------------------------------------------------------
    // Final corrections: Owner cards (T-048 / T-069) and multi-vendor vouchers.
    // ---------------------------------------------------------------------

    private function ownerUser(): User
    {
        $type = \App\Models\UserType::where('user_type', \App\Models\UserType::OWNER)->first()
            ?? \App\Models\UserType::create(['id' => (string) Str::uuid(), 'user_type' => \App\Models\UserType::OWNER]);
        return User::create(['id' => (string) Str::uuid(), 'name' => 'Wave Four Owner',
            'email' => 'wave4-owner-'.Str::random(8).'@wave1.invalid', 'password' => bcrypt('x'),
            'user_type_id' => $type->id, 'status' => 1]);
    }

    // T-048 + T-069: two distinct metrics, approved labels, P&L navigation, no duplicated card.
    public function test_owner_cards_show_booking_and_earned_revenue_profit_loss_once_with_pl_links(): void
    {
        $html = $this->actingAs($this->ownerUser())
            ->get(route('admin.owner.dashboard', ['month' => '2026-10']))->assertOk()->getContent();
        // Both P&L cards open P&L for the Owner's selected reporting period.
        $profitLossUrl = e(route('admin.report.profit-loss', ['period' => 'monthly', 'month' => '2026-10']));

        $this->assertSame(1, substr_count($html, '<span class="ow-kpi-label">Earned Revenue Profit/Loss</span>'));
        $this->assertSame(1, substr_count($html, '<span class="ow-kpi-label">Booking Profit/Loss</span>'));
        $this->assertStringNotContainsString('Commission earned', $html);
        $this->assertMatchesRegularExpression(
            '~<a\s[^>]*href="'.preg_quote($profitLossUrl, '~').'"[^>]*aria-label="Open booking profitability in the Profit and Loss Report"~', $html);
        $this->assertMatchesRegularExpression(
            '~<a\s[^>]*href="'.preg_quote($profitLossUrl, '~').'"[^>]*aria-label="Open Booking Profit/Loss in the Profit and Loss Report"~', $html);
        $this->assertStringContainsString('Effective approved receipts capped at chargeable revenue, less adjusted vendor cost', $html);
        $this->assertStringContainsString('class="ow-grid ow-kpi-row"', $html);

        // Booking profit uses chargeable revenue. Earned-revenue profit uses the lesser of cash and chargeable revenue.
        [$lead, $followup] = $this->ownBooking(28000);
        $this->vendorPayable($lead, 20000);
        $this->approve($followup, 14000, '2026-10-10');
        $health = app(OwnerDashboardService::class)->overview(Carbon::parse('2026-10-01'))['health'];
        $period = app(ProfitLossSummaryService::class)->forPeriod(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));
        $this->assertEqualsWithDelta($period['booking_profit'], $health['booking_profit'], 0.01);
        $this->assertEqualsWithDelta($period['commission'], $health['profit_loss'], 0.01);
        $row = $this->profit($lead);
        $this->assertEquals(8000, $row['booking_profit']);
        $this->assertEquals(-6000, $row['profit']);
    }

    private function multiVendorFixture(array $rows): array
    {
        [$lead, $followup, $voucher, $payload, $vendorA] = $this->voucherFixture();
        $vendorB = \App\Models\Vendor::where('id', '!=', $vendorA->id)->first();
        if (!$vendorB) $this->markTestSkipped('QA seed has only one vendor.');
        $serviceId = $payload['services'][0]['service_id'];
        $payload['services'] = array_map(fn ($r) => ['service_id' => $serviceId,
            'vendor_id' => $r[0] === 'A' ? $vendorA->id : $vendorB->id, 'amount' => $r[1], 'vendor_amount' => $r[2]], $rows);
        // The correction is a later save; distinct timestamps keep the pricing snapshot order deterministic.
        Carbon::setTestNow(now()->addMinutes(5));
        return [$lead, $voucher, $payload, $vendorA, $vendorB];
    }

    private function voucherTotals(\App\Models\Voucher $voucher): array
    {
        $details = \App\Models\LeadVendorPaymentDetail::whereIn('lead_vendor_payment_id',
            \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->pluck('id'))->get();
        $invoice = new \ReflectionMethod(\App\Http\Controllers\InvoiceController::class, 'getVoucherCustomerInvoiceData');
        $invoice->setAccessible(true);
        return [
            'customer' => (float) $details->sum('service_amount'),
            'vendor' => (float) $details->sum('vendor_service_amount'),
            'invoice' => (float) $invoice->invoke(app(\App\Http\Controllers\InvoiceController::class), $voucher->fresh())['total_amount'],
            'rows' => $details->count(),
        ];
    }

    // T-069 example: one service, two vendors -> revenue 50,000 once, vendor cost 35,000, Booking Profit 15,000.
    public function test_one_service_two_vendors_keeps_both_liabilities_and_counts_customer_once(): void
    {
        [$lead, $voucher, $payload] = $this->multiVendorFixture([['A', 50000, 20000], ['B', 0, 15000]]);

        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(session('error'), (string) session('error'));

        $totals = $this->voucherTotals($voucher);
        $this->assertSame(2, $totals['rows']);
        $this->assertEquals(50000, $totals['customer']);
        $this->assertEquals(50000, $totals['invoice']);
        $this->assertEquals(35000, $totals['vendor']);
        $pl = $this->profit($lead);
        $this->assertEquals(50000, $pl['chargeable_revenue']);
        $this->assertEquals(35000, $pl['vendor_cost']);
        $this->assertEquals(15000, $pl['booking_profit']);
    }

    // A repeated service with separate vendors and separate customer charges is a legitimate line item.
    public function test_repeated_service_with_different_vendors_is_not_rejected_and_sums_once_each(): void
    {
        [$lead, $voucher, $payload] = $this->multiVendorFixture([['A', 30000, 24000], ['B', 20000, 15000]]);

        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(session('error'), (string) session('error'));

        $totals = $this->voucherTotals($voucher);
        $this->assertEquals(50000, $totals['invoice']);
        $this->assertEquals(39000, $totals['vendor']);
        $this->assertEquals(50000, $this->profit($lead)['chargeable_revenue']);
    }

    // The edit form shows every vendor row (previously last-row-wins hid and then dropped the other vendor).
    public function test_edit_form_shows_each_vendor_row_of_a_multi_vendor_service(): void
    {
        [$lead, $voucher, $payload] = $this->multiVendorFixture([['A', 50000, 20000], ['B', 0, 15000]]);
        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $before = \App\Models\LeadVendorPaymentDetail::orderBy('id')->get()->toJson();

        $rows = $this->get(route('admin.vouchers.form', $lead->id))->assertOk()->viewData('selectedServices');

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing([20000, 15000], $rows->map(fn ($r) => (float) $r->vendor_amount)->all());
        $this->assertSame($before, \App\Models\LeadVendorPaymentDetail::orderBy('id')->get()->toJson());
    }

    // Extra-service customer amount is counted once on the invoice and in booking pricing.
    public function test_extra_service_customer_amount_is_counted_once(): void
    {
        [$lead, , $voucher, $payload, $vendorRow] = $this->voucherFixture();
        $service = \App\Models\Service::findOrFail($payload['services'][0]['service_id']);
        $extra = \App\Models\ExtraService::create(['id' => (string) Str::uuid(), 'extra_service' => 'Wave Four Photo',
            'extra_service_amount' => 5000, 'status' => 1, 'usage_scope' => 'both']);
        DB::table('service_extra_service')->insert(['service_id' => $service->id, 'extra_service_id' => $extra->id]);
        $payload['extra_services'] = [['extra_service_id' => $extra->id, 'vendor_id' => $vendorRow->id,
            'amount' => 5000, 'vendor_amount' => 4000]];
        Carbon::setTestNow(now()->addMinutes(5));

        $this->post(route('admin.vouchers.store'), $payload)->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));

        $totals = $this->voucherTotals($voucher);
        $this->assertEquals(33000, $totals['invoice']);
        $this->assertEquals(33000, $this->profit($lead)['chargeable_revenue']);
    }

    // Legacy duplicate data (same service + same vendor in two parents, as created by a concurrent save)
    // is shown as-is, not silently merged on view, and an unchanged re-save is refused with an actionable message.
    public function test_legacy_duplicate_rows_are_not_silently_mutated(): void
    {
        [$lead, , $voucher, $payload, $vendorRow] = $this->voucherFixture();
        $original = \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->sole();
        $copy = $original->replicate();
        $copy->id = (string) Str::uuid();
        $copy->save();
        foreach (\App\Models\LeadVendorPaymentDetail::where('lead_vendor_payment_id', $original->id)->get() as $detail) {
            $dup = $detail->replicate();
            $dup->id = (string) Str::uuid();
            $dup->lead_vendor_payment_id = $copy->id;
            $dup->save();
        }
        $snapshot = fn () => [\App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->orderBy('id')->get()->toJson(),
            \App\Models\LeadVendorPaymentDetail::orderBy('id')->get()->toJson()];
        $before = $snapshot();

        $rows = $this->get(route('admin.vouchers.form', $lead->id))->assertOk()->viewData('selectedServices');
        $this->assertCount(2, $rows);
        $this->assertSame($before, $snapshot());

        $payload['services'][] = $payload['services'][0];
        $response = $this->post(route('admin.vouchers.store'), $payload)->assertSessionHasErrors('services.1.service_id');
        $this->assertStringContainsString('is already listed for vendor', session('errors')->first('services.1.service_id'));
        $this->assertStringContainsString('row 1', session('errors')->first('services.1.service_id'));
        $this->assertSame($before, $snapshot());
    }

    // Server-side authorization: a Sales user cannot modify voucher amounts.
    public function test_sales_user_cannot_modify_voucher(): void
    {
        [$lead, , $voucher, $payload] = $this->voucherFixture();
        $before = \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->get()->toJson();
        $salesType = \App\Models\UserType::where('user_type', \App\Models\UserType::SALES_EXECUTIVE)->first();
        if (!$salesType) $this->markTestSkipped('QA seed has no Sales Executive type.');
        $sales = User::create(['id' => (string) Str::uuid(), 'name' => 'Wave Four Sales',
            'email' => 'wave4-sales-'.Str::random(8).'@wave1.invalid', 'password' => bcrypt('x'),
            'user_type_id' => $salesType->id, 'status' => 1]);

        $payload['services'][0]['amount'] = 1;
        $status = $this->actingAs($sales)->post(route('admin.vouchers.store'), $payload)->getStatusCode();

        $this->assertContains($status, [302, 403]);
        $this->assertSame($before, \App\Models\LeadVendorPayment::where('voucher_id', $voucher->id)->get()->toJson());
    }

    // W4-04 / W4-10: vendor payable must be a non-negative number when posted.
    public function test_voucher_rejects_negative_vendor_amount(): void
    {
        [$lead] = $this->booking(28000, [10000]);
        $this->from('/admin/vouchers')->post(route('admin.vouchers.store'), [
            'lead_id' => $lead->id,
            'services' => [['service_id' => (string) Str::uuid(), 'vendor_id' => (string) Str::uuid(),
                'amount' => 28000, 'vendor_amount' => -5]],
            'extra_services' => [['extra_service_id' => (string) Str::uuid(), 'vendor_id' => (string) Str::uuid(),
                'amount' => 5000, 'vendor_amount' => 'abc']],
        ])->assertSessionHasErrors(['services.0.vendor_amount', 'extra_services.0.vendor_amount']);
    }
}
