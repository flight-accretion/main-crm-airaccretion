<?php
namespace Tests\Feature;

use App\Models\{Lead, LeadFollowup, PaymentAuditTrail, User};
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

class FinancialProtectionPostgresTest extends IsolatedWave2PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $path = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($path)) (require $path)->up();
        $this->actingAs(User::where('email', 'super-admin@wave1.invalid')->firstOrFail());
    }

    private function booking(array $installments = [5000, 3000, 2000, 4000]): array
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->id = (string) Str::uuid();
        $lead->saveQuietly();
        $followup = LeadFollowup::where('lead_id', $base->id)->firstOrFail()->replicate();
        $followup->forceFill(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'status' => 4, 'total_amount' => 28000, 'service_amount' => 28000,
            'discount_amount' => 0, 'pricing_revision' => true, 'received_amount' => array_sum($installments), 'file' => null])->saveQuietly();
        $payments = collect($installments)->map(function ($amount) use ($followup) {
            $payment = new PaymentAuditTrail();
            $payment->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id,
                'paid_amount' => $amount, 'payment_status' => 1, 'paid_date' => now(),
                'payment_method' => 'Bank Transfer', 'created_by' => auth()->id()])->saveQuietly();
            return $payment;
        });
        return [$lead, $followup, $payments];
    }

    public static function invalidReversalAuditRows(): array
    {
        return [
            'NULL payment status' => [['payment_status' => null]],
            'NULL paid amount' => [['paid_amount' => null]],
            'missing parent follow-up' => [['lead_followup_id' => null]],
            'missing payment audit' => [null],
            'rejected payment status' => [['payment_status' => PaymentAuditTrail::STATUS_REJECTED]],
        ];
    }

    private function reversalRow(string $leadId, string $paymentId): array
    {
        return [
            'id' => (string) Str::uuid(),
            'payment_audit_id' => $paymentId,
            'lead_id' => $leadId,
            'amount' => 5000,
            'reason' => 'Synthetic PostgreSQL trigger regression',
            'actor_id' => auth()->id(),
            'reference' => (string) Str::uuid(),
            'created_at' => now(),
        ];
    }

    /** @dataProvider invalidReversalAuditRows */
    public function test_database_trigger_rejects_ineligible_reversal_audits(?array $auditChanges): void
    {
        [$lead, , $payments] = $this->booking($auditChanges === null ? [] : [5000]);
        $paymentId = $payments->first()?->id ?? (string) Str::uuid();
        $audit = DB::table('payment_audit_trail')->where('id', $paymentId);
        if ($auditChanges !== null) {
            $audit->update($auditChanges);
        }
        $before = $audit->first();
        $reversal = $this->reversalRow($lead->id, $paymentId);

        // Use a savepoint so an expected PostgreSQL error leaves the fixture readable.
        try {
            DB::transaction(fn () => DB::table('customer_payment_reversals')->insert($reversal));
            $this->fail('The database trigger accepted an ineligible reversal.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
            $this->assertStringContainsString('Invalid approved installment reversal', $exception->getMessage());
        }

        $this->assertDatabaseMissing('customer_payment_reversals', ['id' => $reversal['id']]);
        $this->assertEquals($before, $audit->first());
    }

    public function test_database_trigger_accepts_a_matching_approved_reversal_without_rewriting_the_audit(): void
    {
        [$lead, , $payments] = $this->booking([5000]);
        $paymentId = $payments->sole()->id;
        $audit = DB::table('payment_audit_trail')->where('id', $paymentId);
        $before = $audit->sole();
        $reversal = $this->reversalRow($lead->id, $paymentId);

        DB::table('customer_payment_reversals')->insert($reversal);

        $this->assertDatabaseHas('customer_payment_reversals', [
            'id' => $reversal['id'],
            'payment_audit_id' => $paymentId,
            'lead_id' => $lead->id,
            'amount' => 5000,
        ]);
        $this->assertEquals($before, $audit->sole());
    }

    /** @dataProvider staffAllowedToRequestDeletion */
    public function test_financial_parent_deletion_is_a_conflict_without_partial_writes(string $actor): void
    {
        [$lead, $followup, $payments] = $this->booking();
        $this->actingAs(User::where('email', $actor.'@wave1.invalid')->firstOrFail());
        $this->deleteJson(route('admin.leads.destroy', $lead))->assertStatus(409);
        $this->assertTrue($lead->fresh()->exists);
        $this->assertSame(4, DB::table('payment_audit_trail')->whereIn('id', $payments->pluck('id'))->count());
    }

    public function staffAllowedToRequestDeletion(): array
    {
        return ['Super Admin' => ['super-admin'], 'Owner' => ['owner']];
    }

    public function test_one_approved_installment_is_reversed_without_deleting_history(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        $before = $payments->map(fn ($p) => $p->fresh()->getAttributes())->all();
        $this->postJson('/admin/payments/'.$payments[1]->id.'/reverse', [
            'reason' => 'Wrong approval of the second synthetic installment',
            'reference' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('effective_approved', 11000)->assertJsonPath('pending', 17000);
        $this->assertSame($before, $payments->map(fn ($p) => DB::table('payment_audit_trail')->where('id', $p->id)->first())->map(fn ($p) => (array) $p)->all());
        $this->assertSame(1, DB::table('customer_payment_reversals')->where('payment_audit_id', $payments[1]->id)->count());
    }

    public function test_payment_review_list_and_modal_agree_before_and_after_one_reversal(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        $rows = $this->get(route('admin.account.payment-review', ['status' => 4]))->assertOk()->viewData('payments');
        $this->assertEquals(14000, $rows->firstWhere('lead_id', $lead->id)->balance);
        $before = DB::table('payment_audit_trail')->whereIn('id', $payments->pluck('id'))->orderBy('id')->get()->toJson();
        $this->postJson('/admin/payments/'.$payments[1]->id.'/reverse', [
            'reason' => 'List and modal must agree after reversal', 'reference' => (string) Str::uuid(),
        ])->assertOk();
        $page = $this->get(route('admin.account.payment-review', ['status' => 4]))->assertOk();
        $row = $page->viewData('payments')->firstWhere('lead_id', $lead->id);
        $this->assertEquals(11000, $row->received_amount_approved);
        $this->assertEquals(17000, $row->balance);
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$page->getContent());
        $xpath = new \DOMXPath($dom);
        $htmlRow = $xpath->query('//tr[.//a[@data-id="'.$followup->id.'"]]')->item(0);
        $this->assertNotNull($htmlRow);
        $this->assertStringContainsString('11,000.00 /', $htmlRow->textContent);
        $this->assertStringContainsString('17,000.00', $htmlRow->textContent);
        $this->getJson(route('admin.account.payment-review.show', $followup))->assertOk()
            ->assertJsonPath('current_approved_received', 11000)->assertJsonPath('current_balance', 17000);
        $this->assertSame($before, DB::table('payment_audit_trail')->whereIn('id', $payments->pluck('id'))->orderBy('id')->get()->toJson());
    }

    public static function effectiveReceiptCases(): array
    {
        return [
            'no payment' => [[], 28000, 4, 1, false, 0, 1],
            'one partial' => [[5000], 28000, 4, 1, false, 5000, 1],
            'multiple installments' => [[5000, 3000, 2000, 4000], 28000, 4, 1, false, 14000, 1],
            'pending attempt' => [[14000], 28000, 4, 4, false, 0, 1],
            'rejected attempt' => [[14000], 28000, 4, 2, false, 0, 1],
            'fully paid' => [[28000], 28000, 3, 1, false, 28000, 1],
            'one reversal' => [[5000, 3000, 2000, 4000], 28000, 4, 1, true, 11000, 1],
            'explicit zero' => [[5000, 3000, 2000, 4000], 0, 4, 1, true, 11000, 1],
            'overpayment' => [[31000], 28000, 3, 1, false, 31000, 1],
            'different booking' => [[6000], 19000, 4, 1, false, 6000, 1],
            'cancelled' => [[5000, 3000, 2000, 4000], 28000, 2, 1, true, 11000, 1],
            'completed' => [[5000, 3000, 2000, 4000], 28000, 5, 1, true, 11000, 1],
            'multiple segments' => [[5000, 3000, 2000, 4000], 28000, 4, 1, true, 11000, 2],
        ];
    }

    /** @dataProvider effectiveReceiptCases */
    public function test_effective_receipts_across_list_modal_and_ride_boundaries(array $amounts, int $price, int $status, int $auditStatus, bool $reverse, int $cash, int $segments): void
    {
        [$lead, $followup, $payments] = $this->booking($amounts);
        $followup->forceFill(['total_amount' => $price, 'service_amount' => $price, 'status' => $status])->saveQuietly();
        DB::table('payment_audit_trail')->whereIn('id', $payments->pluck('id'))->update(['payment_status' => $auditStatus]);
        $vendor = \App\Models\Vendor::where('email', 'invoice-vendor@wave1.invalid')->firstOrFail();
        $payable = \App\Models\LeadVendorPayment::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'vendor_id' => $vendor->id, 'total_service_amount' => $price, 'total_vendor_service_amount' => 12000, 'payment_status' => 'unpaid']);
        $rides = collect();
        for ($index = 0; $index < $segments; $index++) {
            $rides->push(\App\Models\LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
                'from_date' => now()->addDays($index + 1), 'to_date' => now()->addDays($index + 1)->addHour()]));
        }
        $paymentsBefore = DB::table('payment_audit_trail')->whereIn('id', $payments->pluck('id'))->orderBy('id')->get()->toJson();
        $vendorBefore = $payable->fresh()->getAttributes();
        if ($reverse) $this->postJson('/admin/payments/'.$payments[1]->id.'/reverse', [
            'reason' => 'Only second installment is reversed', 'reference' => (string) Str::uuid(),
        ])->assertOk();
        $pending = max(0, $price - $cash);
        $rows = $this->get(route('admin.account.payment-review', ['status' => '']))->assertOk()->viewData('payments');
        $row = $rows->firstWhere('lead_id', $lead->id);
        if ($amounts && in_array($status, [3, 4], true)) {
            $this->assertNotNull($row);
            $this->assertEquals($price, $row->total_amount);
            $this->assertEquals($cash, $row->received_amount_approved);
            $this->assertEquals($pending, $row->balance);
            $this->assertEquals(max(0, $cash - $price), $row->excess);
            $this->assertCount(1, $rows->where('lead_id', $lead->id));
        } else {
            $this->assertNull($row, 'Preserve payment queue membership for non-payment/completed/cancelled followups.');
        }
        $this->getJson(route('admin.account.payment-review.show', $followup))->assertOk()
            ->assertJsonPath('current_booking_amount', $price)->assertJsonPath('current_approved_received', $cash)
            ->assertJsonPath('current_balance', $pending)->assertJsonPath('current_excess', max(0, $cash - $price));
        foreach ($rides as $ride) $this->getJson(route('admin.rides.ride-status.details', $ride))->assertOk()
            ->assertJsonPath('total_amount', $price)->assertJsonPath('received_amount', $cash)->assertJsonPath('balance_amount', $pending)
            ->assertJsonPath('excess_amount', max(0, $cash - $price));
        $this->assertSame($paymentsBefore, DB::table('payment_audit_trail')->whereIn('id', $payments->pluck('id'))->orderBy('id')->get()->toJson());
        $this->assertSame($vendorBefore, $payable->fresh()->getAttributes());
        $this->assertEquals($reverse ? 1 : 0, DB::table('customer_payment_reversals')->where('lead_id', $lead->id)->count());
    }

    public function test_payment_review_filters_do_not_slice_booking_cash_or_restore_old_pricing(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        $followup->forceFill(['total_amount' => 30000, 'service_amount' => 30000, 'created_at' => now()->subDays(2)])->saveQuietly();
        $revision = $followup->replicate();
        $revision->forceFill(['id' => (string) Str::uuid(), 'total_amount' => 28000, 'service_amount' => 28000,
            'received_amount' => 0, 'created_at' => now()->subDay()])->saveQuietly();
        $pending = $followup->replicate();
        $pending->forceFill(['id' => (string) Str::uuid(), 'received_amount' => 1000,
            'total_amount' => null, 'service_amount' => null, 'pricing_revision' => null, 'created_at' => now()])->saveQuietly();
        $note = $pending->replicate();
        $note->forceFill(['id' => (string) Str::uuid(), 'status' => 10, 'received_amount' => 0,
            'created_at' => now()->addMinute()])->saveQuietly();
        $this->postJson('/admin/payments/'.$payments[1]->id.'/reverse', [
            'reason' => 'All installments remain in filtered booking totals', 'reference' => (string) Str::uuid(),
        ])->assertOk();
        $page = $this->get(route('admin.account.payment-review', ['status' => 4, 'from_date' => today()->toDateString(), 'per_page' => 1]))->assertOk();
        $row = $page->viewData('payments')->firstWhere('lead_id', $lead->id);
        $this->assertNotNull($row);
        $this->assertEquals(28000, $row->total_amount);
        $this->assertEquals(11000, $row->received_amount_approved);
        $this->assertEquals(17000, $row->balance);
        $zero = $revision->replicate();
        $zero->forceFill(['id' => (string) Str::uuid(), 'total_amount' => 0, 'service_amount' => 0, 'pricing_revision' => true,
            'created_at' => now()->addMinutes(2)])->saveQuietly();
        $row = $this->get(route('admin.account.payment-review', ['status' => 4]))->assertOk()->viewData('payments')->firstWhere('lead_id', $lead->id);
        $this->assertEquals(0, $row->total_amount);
        $this->assertEquals(11000, $row->received_amount_approved);
        $this->assertEquals(0, $row->balance);
        $this->assertEquals(11000, $row->excess);
    }

    public function test_payment_review_current_totals_use_batched_queries_on_larger_pages(): void
    {
        $measure = function (int $pageSize): array {
            DB::enableQueryLog(); DB::flushQueryLog();
            $this->get(route('admin.account.payment-review', ['status' => 4, 'per_page' => $pageSize]))->assertOk();
            $queries = DB::getQueryLog(); DB::disableQueryLog();
            return ['total_queries' => count($queries), 'financial_queries' => collect($queries)
                ->filter(fn ($query) => str_contains($query['query'], 'SUM(payment_audit_trail.paid_amount)')
                    || (str_contains($query['query'], '"pricing_revision"') && str_contains($query['query'], '"lead_followups"')))->count()];
        };
        $this->booking(); $one = $measure(1);
        for ($i = 0; $i < 11; $i++) $this->booking();
        $twelve = $measure(12);
        $this->assertSame(2, $one['financial_queries']);
        $this->assertSame($one['financial_queries'], $twelve['financial_queries'], 'Cash and pricing summaries must not query once per booking.');
        $this->assertLessThanOrEqual($one['total_queries'], $twelve['total_queries'], 'Query count must not grow with the number of bookings.');
        fwrite(STDOUT, json_encode(['payment_review_queries' => ['one_booking' => $one, 'twelve_bookings' => $twelve]]).PHP_EOL);
    }

    public function test_roles_and_ineligible_payment_states(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        $url = '/admin/payments/'.$payments[1]->id.'/reverse';
        // Reversal authority = payment approval authority (Admin, Accounts, Operations, Owner groups).
        foreach (['sales-executive', 'sales-manager', 'hr'] as $role) {
            $this->actingAs(User::where('email', $role.'@wave1.invalid')->firstOrFail());
            $this->postJson($url, ['reason' => 'Synthetic authorization check', 'reference' => (string) Str::uuid()])->assertForbidden();
        }
        $this->actingAs(User::where('email', 'accounts@wave1.invalid')->firstOrFail());
        $this->postJson($url, ['reason' => 'Accounts corrects wrong approval', 'reference' => (string) Str::uuid()])->assertOk();
        // Every other approver passes authorization and hits the double-reversal guard.
        foreach (['operations', 'admin', 'owner'] as $role) {
            $this->actingAs(User::where('email', $role.'@wave1.invalid')->firstOrFail());
            $this->postJson($url, ['reason' => 'Repeated correction attempt', 'reference' => (string) Str::uuid()])->assertStatus(409);
        }
        $this->actingAs(User::where('email', 'owner@wave1.invalid')->firstOrFail());
        $this->assertSame(1, DB::table('customer_payment_reversals')->count());
        foreach ([2, 3, 4] as $status) {
            DB::table('payment_audit_trail')->where('id', $payments[0]->id)->update(['payment_status' => $status]);
            $this->postJson('/admin/payments/'.$payments[0]->id.'/reverse', [
                'reason' => 'Ineligible state must be rejected', 'reference' => (string) Str::uuid()])->assertStatus(422);
        }
        DB::table('payment_audit_trail')->where('id', $payments[0]->id)->update(['payment_status' => 1, 'paid_amount' => 0]);
        $this->postJson('/admin/payments/'.$payments[0]->id.'/reverse', [
            'reason' => 'Zero value cannot be reversed', 'reference' => (string) Str::uuid()])->assertStatus(422);
    }

    public function test_model_bulk_and_raw_deletes_cannot_remove_financial_history(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        foreach ([fn () => $lead->delete(), fn () => $followup->delete(), fn () => $payments[0]->delete(),
            fn () => DB::table('leads')->where('id', $lead->id)->delete(),
            fn () => DB::table('lead_followups')->where('id', $followup->id)->delete(),
            fn () => DB::delete('DELETE FROM payment_audit_trail WHERE id = ?', [$payments[0]->id])] as $attempt) {
            try { DB::transaction($attempt); $this->fail('Financial delete must be rejected.'); }
            catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException | \Illuminate\Database\QueryException $e) { $this->assertNotEmpty($e->getMessage()); }
            $this->assertSame(4, DB::table('payment_audit_trail')->whereIn('id', $payments->pluck('id'))->count());
            $this->assertTrue(DB::table('leads')->where('id', $lead->id)->exists());
        }
    }

    public function test_non_financial_lead_still_deletes_and_rejected_audits_are_retained(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        DB::table('payment_audit_trail')->whereIn('id', $payments->pluck('id'))->update(['payment_status' => 2]);
        $this->deleteJson(route('admin.leads.destroy', $lead))->assertStatus(409);
        $plain = $lead->replicate(); $plain->id = (string) Str::uuid(); $plain->saveQuietly();
        $this->deleteJson(route('admin.leads.destroy', $plain))->assertOk();
        $this->assertFalse(DB::table('leads')->where('id', $plain->id)->exists());
    }

    public function test_retained_proof_and_complete_history_use_effective_modal_totals(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        $path = 'followups/financial-qa-'.Str::uuid().'.txt';
        $disk->put($path, 'Synthetic receipt bytes');
        try {
            $followup->file = $path; $followup->saveQuietly();
            $this->postJson('/admin/payments/'.$payments[1]->id.'/reverse', [
                'reason' => 'Correct this receipt approval only', 'reference' => (string) Str::uuid()])->assertOk();
            $this->assertSame('Synthetic receipt bytes', $disk->get($path));
            $history = $this->getJson(route('admin.account.payment-review.show', $followup))->assertOk()
                ->assertJsonPath('current_approved_received', 11000)->assertJsonPath('current_balance', 17000);
            $this->assertCount(4, $history->json('paymentHistory'));
            $rows = collect($history->json('paymentHistory'));
            $this->assertCount(1, $rows->where('reversed', true));
            $this->assertSame($payments[1]->id, $rows->firstWhere('reversed', true)['payment_audit_id']);
            $this->assertFalse($rows->firstWhere('reversed', true)['can_reverse']);
        } finally { $disk->delete($path); }
    }

    public function test_reversal_is_atomic_immutable_and_dated_without_rewriting_old_cash(): void
    {
        // The scenario is an October payment reversed in November. Pin "now" to
        // November so the reversal is dated there on any run date (it previously
        // failed once the real clock passed 30 November). Reset in tearDown().
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-11-20 12:00:00'));
        [$lead, $followup, $payments] = $this->booking();
        DB::table('payment_audit_trail')->whereIn('id', $payments->pluck('id'))->update(['paid_date' => '2026-10-15 12:00:00']);
        $reference = (string) Str::uuid();
        $priceBefore = $followup->fresh()->getAttributes();
        $cash = app(\App\Services\EffectiveCustomerPayments::class);
        $october = $cash->cashForPeriod('2026-10-01', '2026-11-01');
        $november = $cash->cashForPeriod('2026-11-01', '2026-12-01');
        $accounts = app(\App\Services\Accounts\AccountsHomeService::class);
        $accountsOctober = $accounts->cashForMonth(\Carbon\Carbon::parse('2026-10-01'));
        $accountsNovember = $accounts->cashForMonth(\Carbon\Carbon::parse('2026-11-01'));
        $owner = app(\App\Services\Owner\OwnerDashboardService::class);
        $salesChart = new \ReflectionMethod($owner, 'salesChart');
        $salesChart->setAccessible(true);
        $day = now()->startOfDay();
        $period = ['start' => $day, 'last_day' => $day, 'months' => 1];
        $ownerBefore = $salesChart->invoke($owner, $period)['company'];
        try {
            DB::transaction(function () use ($payments, $reference) {
                app(\App\Services\CustomerPaymentReversalService::class)->reverse($payments[1]->id, auth()->user(), 'Forced transaction rollback check', $reference);
                throw new \RuntimeException('Synthetic failure');
            });
        } catch (\RuntimeException $e) { $this->assertSame('Synthetic failure', $e->getMessage()); }
        $this->assertSame(0, DB::table('customer_payment_reversals')->count());
        $this->assertEquals(14000, app(\App\Services\EffectiveCustomerPayments::class)->approvedForLead($lead->id));
        $reversal = app(\App\Services\CustomerPaymentReversalService::class)->reverse($payments[1]->id, auth()->user(), 'Dated November approval correction', $reference);
        $this->assertEquals(11000, app(\App\Services\EffectiveCustomerPayments::class)->approvedForLead($lead->id));
        $this->assertSame($priceBefore, $followup->fresh()->getAttributes());
        $this->assertSame($october, $cash->cashForPeriod('2026-10-01', '2026-11-01'));
        $this->assertSame($november - 3000, $cash->cashForPeriod('2026-11-01', '2026-12-01'));
        $this->assertSame($accountsOctober, $accounts->cashForMonth(\Carbon\Carbon::parse('2026-10-01')));
        $accountsAfter = $accounts->cashForMonth(\Carbon\Carbon::parse('2026-11-01'));
        $this->assertEquals($accountsNovember['collected'] - 3000, $accountsAfter['collected']);
        $this->assertEquals($accountsNovember['net'] - 3000, $accountsAfter['net']);
        // The receipt correction belongs to November cash. Sales remains in the October booking cohort.
        $this->assertEquals($ownerBefore, $salesChart->invoke($owner, $period)['company']);
        try {
            (require database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php'))->down();
            $this->fail('Rollback must not discard an existing reversal ledger.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Use forward recovery', $exception->getMessage());
        }
        $this->assertSame(1, DB::table('customer_payment_reversals')->where('id', $reversal->id)->count());
        foreach ([fn () => DB::table('customer_payment_reversals')->where('id', $reversal->id)->delete(),
            fn () => DB::table('customer_payment_reversals')->where('id', $reversal->id)->update(['amount' => 1]),
            fn () => DB::table('payment_audit_trail')->where('id', $payments[1]->id)->update(['paid_amount' => 1])] as $mutation) {
            try { DB::transaction($mutation); $this->fail('Immutable history was modified.'); }
            catch (\Illuminate\Database\QueryException $e) { $this->assertNotEmpty($e->getMessage()); }
        }
    }

    public function test_validation_and_empty_migration_roundtrip(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        $url = '/admin/payments/'.$payments[1]->id.'/reverse';
        $this->postJson($url, ['reason' => '', 'reference' => 'bad'])->assertStatus(422);
        foreach ([0, -1, 999999] as $amount) $this->postJson($url, ['amount' => $amount,
            'reason' => 'Client cannot select reversal amount', 'reference' => (string) Str::uuid()])->assertStatus(422);
        $this->assertSame(0, DB::table('customer_payment_reversals')->count());
        $migration = require database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        $migration->down(); $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('customer_payment_reversals'));
        $this->postJson($url, ['reason' => 'Migration availability safety check',
            'reference' => (string) Str::uuid()])->assertStatus(503);
        $this->assertEquals(14000, app(\App\Services\EffectiveCustomerPayments::class)->approvedForLead($lead->id));
        $migration->up(); $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('customer_payment_reversals'));
    }

    public function test_exports_profit_and_financial_snapshots_follow_one_reversal(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        $actor = User::where('email', 'operations@wave1.invalid')->firstOrFail();
        $voucher = \App\Models\Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'operation_team_user_id' => $actor->id, 'status' => 1]);
        $invoice = \App\Models\Invoice::create(['id' => (string) Str::uuid(), 'voucher_id' => $voucher->id,
            'invoice_id' => 'QA-'.Str::uuid(), 'status' => 2, 'finalized_date' => now()->toDateString()]);
        $vendor = \App\Models\Vendor::where('email', 'invoice-vendor@wave1.invalid')->firstOrFail();
        $payable = \App\Models\LeadVendorPayment::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'voucher_id' => $voucher->id, 'vendor_id' => $vendor->id, 'total_service_amount' => 28000,
            'total_vendor_service_amount' => 12000, 'payment_status' => 'unpaid']);
        \App\Models\LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'from_date' => now()->addDay(), 'to_date' => now()->addDay()->addHour()]);
        $protected = [$voucher, $invoice, $payable];
        $before = array_map(fn ($m) => $m->fresh()->getAttributes(), $protected);
        $refunds = DB::table('lead_refunds')->orderBy('id')->get()->toJson();
        $vendorRefunds = DB::table('vendor_refunds')->orderBy('id')->get()->toJson();
        $this->postJson('/admin/payments/'.$payments[1]->id.'/reverse', ['reason' => 'Only cash recognition changes',
            'reference' => (string) Str::uuid()])->assertOk()->assertJsonPath('booking_amount', 28000);
        foreach ([\App\Exports\PaymentReportExport::class, \App\Exports\RideStatusExport::class] as $class) {
            $row = (array) (new $class())->collection()->firstWhere('lead_id', $lead->id);
            $this->assertEquals(28000, $row['total_amount']); $this->assertEquals(11000, $row['received_amount']);
        }
        $financial = app(\App\Services\Reports\ProfitLossSummaryService::class)->forFollowup($followup->fresh());
        $this->assertEquals(16000, $financial['booking_profit']);
        $this->assertEquals(-1000, $financial['profit']);
        $this->assertSame($before, array_map(fn ($m) => $m->fresh()->getAttributes(), $protected));
        $this->assertSame($refunds, DB::table('lead_refunds')->orderBy('id')->get()->toJson());
        $this->assertSame($vendorRefunds, DB::table('vendor_refunds')->orderBy('id')->get()->toJson());
        $zero = $followup->replicate(); $zero->forceFill(['id' => (string) Str::uuid(), 'total_amount' => 0,
            'service_amount' => 0, 'received_amount' => 0, 'pricing_revision' => true, 'created_at' => now()->addMinute()])->saveQuietly();
        $this->assertEquals(0, LeadFollowup::latestPricingSnapshot($lead->id)->total_amount);
        $this->assertEquals(11000, app(\App\Services\EffectiveCustomerPayments::class)->approvedForLead($lead->id));
    }

    public function test_genuinely_concurrent_http_requests_create_one_reversal(): void
    {
        $original = DB::getDefaultConnection();
        $schema = 'financial_reversal_qa_'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
        config(['database.connections.financial_race' => config('database.connections.pgsql')]);
        $race = DB::connection('financial_race');
        $identity = $race->selectOne('select current_database() db, current_user as role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);
        $race->statement('CREATE SCHEMA '.$schema);
        $processes = [];
        try {
            foreach (['users','user_types','clients','leads','lead_followups','payment_audit_trail','lead_refunds',
                'vouchers','lead_vendor_payments','vendor_refunds','followup_deletion_audits'] as $table) {
                $race->statement('CREATE TABLE '.$schema.'.'.$table.' (LIKE public.'.$table.' INCLUDING ALL)');
            }
            config(['database.connections.financial_race.schema' => $schema]);
            DB::purge('financial_race');
            $race = DB::connection('financial_race');
            $this->assertSame($schema, $race->selectOne('select current_schema() as schema')->schema);
            DB::setDefaultConnection('financial_race');
            $migration = require database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
            $migration->up();
            $role = (string) Str::uuid(); $actor = (string) Str::uuid(); $client = (string) Str::uuid();
            $lead = (string) Str::uuid(); $followup = (string) Str::uuid();
            $race->table('user_types')->insert(['id' => $role, 'user_type' => 'Super Admin', 'status' => 1]);
            $race->table('users')->insert(['id' => $actor, 'user_type_id' => $role, 'name' => 'Synthetic race actor',
                'email' => Str::uuid().'@wave1.invalid', 'password' => bcrypt('synthetic-only'), 'status' => 1]);
            $race->table('clients')->insert(['id' => $client, 'name' => 'Synthetic race client']);
            $race->table('leads')->insert(['id' => $lead, 'client_id' => $client]);
            $race->table('lead_followups')->insert(['id' => $followup, 'lead_id' => $lead, 'status' => 4,
                'total_amount' => 28000, 'pricing_revision' => true, 'created_at' => now(), 'updated_at' => now()]);
            $ids = [];
            foreach ([5000,3000,2000,4000] as $amount) {
                $id = (string) Str::uuid(); $ids[] = $id;
                $race->table('payment_audit_trail')->insert(['id' => $id, 'lead_followup_id' => $followup,
                    'paid_amount' => $amount, 'payment_status' => 1, 'paid_date' => now(), 'created_by' => $actor]);
            }
            $auditsBefore = $race->table('payment_audit_trail')->orderBy('id')->get()->toJson();
            $race->beginTransaction();
            $race->table('leads')->where('id', $lead)->lockForUpdate()->first();
            foreach ([1,2] as $_) {
                $process = new \Symfony\Component\Process\Process([PHP_BINARY,
                    base_path('tests/Support/financial_reversal_worker.php'), $schema, $ids[1], $actor], base_path());
                $process->setTimeout(40); $process->start(); $processes[] = $process;
            }
            // Hold the lock until both workers are blocked on it. Booting two
            // Laravel workers can take longer than 15 s on a loaded machine, so
            // wait for the observed state instead of a fixed interval: up to
            // just under the workers' own 40 s timeout, or until one exits
            // (then it cannot be waiting and the assertion below reports it).
            $waiters = 0; $deadline = microtime(true) + 35;
            do {
                $race->select('SELECT pg_stat_clear_snapshot()');
                $waiters = (int) $race->selectOne("select count(*) as n from pg_stat_activity where application_name='financial-reversal-worker' and wait_event_type='Lock'")->n;
                if ($waiters >= 2) break;
                if (collect($processes)->contains(fn ($process) => !$process->isRunning())) break;
                usleep(50000);
            } while (microtime(true) < $deadline);
            $race->commit();
            $statuses = [];
            foreach ($processes as $process) {
                $process->wait(); $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $result = json_decode(trim($process->getOutput()), true);
                $this->assertIsArray($result, $process->getOutput()); $statuses[] = $result['http'];
            }
            sort($statuses); $this->assertSame([200,409], $statuses);
            $this->assertGreaterThanOrEqual(2, $waiters, 'Both HTTP workers must overlap at the database lock.');
            $this->assertSame(1, $race->table('customer_payment_reversals')->count());
            $winner = $race->table('customer_payment_reversals')->sole();
            $this->assertSame($ids[1], $winner->payment_audit_id);
            $this->assertEquals(3000, $winner->amount);
            $this->assertSame($auditsBefore, $race->table('payment_audit_trail')->orderBy('id')->get()->toJson());
            $this->assertEquals(11000, app(\App\Services\EffectiveCustomerPayments::class)->approvedForLead($lead));
            fwrite(STDOUT, json_encode(['reversal_concurrency' => $statuses, 'simultaneous_waiters' => $waiters]).PHP_EOL);
        } finally {
            foreach ($processes as $process) if ($process->isRunning()) $process->stop();
            while ($race->transactionLevel() > 0) $race->rollBack();
            DB::setDefaultConnection($original);
            // This newly created schema contains synthetic data only; never public or an existing schema.
            if (!preg_match('/^financial_reversal_qa_[a-f0-9]{12}$/', $schema)) throw new \RuntimeException('Unsafe cleanup.');
            $race->statement('DROP SCHEMA '.$schema.' CASCADE');
            DB::purge('financial_race');
        }
    }
}
