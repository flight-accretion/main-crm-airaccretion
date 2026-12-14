<?php
namespace Tests\Feature;

use App\Models\{CustomerPaymentReversal, Lead, LeadFollowup, PaymentAuditTrail, User};
use App\Services\EffectiveCustomerPayments;
use App\Services\LeadStatusTransitionService;
use App\Services\Payments\EffectivePaymentStatusResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * T-064 Delete Payment on PostgreSQL: real triggers, unique constraints, row
 * locks and HTTP stack in the isolated QA database (identity asserted by the
 * base class; every test runs in a rolled-back transaction).
 */
class CustomerPaymentDeletionPostgresTest extends IsolatedWave2PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $path = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($path)) (require $path)->up();
        $this->actingAs($this->user('super-admin'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $slug): User
    {
        return User::where('email', $slug.'@wave1.invalid')->firstOrFail();
    }

    /** ₹40,000 booking with four approved ₹10,000 installments. */
    private function booking(array $installments = [10000, 10000, 10000, 10000], int $price = 40000, string $paidDate = null): array
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->id = (string) Str::uuid();
        $lead->saveQuietly();
        $followup = LeadFollowup::where('lead_id', $base->id)->firstOrFail()->replicate();
        $followup->forceFill(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'status' => LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 'total_amount' => $price, 'service_amount' => $price,
            'discount_amount' => 0, 'pricing_revision' => true, 'received_amount' => array_sum($installments), 'file' => null,
            'created_at' => now(), 'updated_at' => now()])->saveQuietly();
        $payments = collect($installments)->values()->map(function ($amount, $i) use ($followup, $paidDate) {
            $payment = new PaymentAuditTrail();
            $payment->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id,
                'paid_amount' => $amount, 'payment_status' => 1, 'paid_date' => $paidDate ?? now(),
                'payment_method' => 'Bank Transfer', 'payment_reference' => 'QA-T064-'.($i + 1).'-'.Str::random(6),
                'created_by' => auth()->id()])->saveQuietly();
            return $payment;
        });
        return [$lead, $followup, $payments];
    }

    private function deleteUrl(PaymentAuditTrail $payment): string
    {
        return '/admin/payments/'.$payment->id.'/delete';
    }

    private function body(string $reason = 'Wrongly approved payment deleted'): array
    {
        return ['reason' => $reason, 'reference' => (string) Str::uuid()];
    }

    public function test_only_super_admin_can_delete_over_http_and_owner_is_denied(): void
    {
        [$lead, , $payments] = $this->booking();
        foreach (['owner', 'admin', 'accounts', 'operations', 'sales-manager', 'sales-executive', 'hr'] as $role) {
            $this->actingAs($this->user($role));
            $this->postJson($this->deleteUrl($payments[0]), $this->body("$role attempts deletion"))->assertForbidden();
        }
        $this->assertSame(0, DB::table('customer_payment_reversals')->where('lead_id', $lead->id)->count());

        $this->actingAs($this->user('super-admin'));
        $before = DB::table('payment_audit_trail')->where('id', $payments[0]->id)->first();
        $this->postJson($this->deleteUrl($payments[0]), $this->body())->assertOk()
            ->assertJsonPath('effective_approved', 30000)->assertJsonPath('pending', 10000)->assertJsonPath('booking_amount', 40000);
        $this->assertEquals($before, DB::table('payment_audit_trail')->where('id', $payments[0]->id)->first(), 'original approval untouched');
        $row = CustomerPaymentReversal::where('payment_audit_id', $payments[0]->id)->sole();
        $this->assertTrue($row->isDeletion());
        $this->assertSame('Super Admin', $row->context['actor_role']);
        foreach ([1, 2, 3] as $i) {
            $this->assertFalse(DB::table('customer_payment_reversals')->where('payment_audit_id', $payments[$i]->id)->exists());
        }

        // Existing Reverse Payment still works for approvers on the remaining installments.
        $this->actingAs($this->user('accounts'));
        $this->postJson('/admin/payments/'.$payments[1]->id.'/reverse', $this->body('Accounts reverses one installment'))->assertOk();
        $this->assertFalse(CustomerPaymentReversal::where('payment_audit_id', $payments[1]->id)->sole()->isDeletion());
        $this->assertEquals(20000, app(EffectiveCustomerPayments::class)->approvedForLead($lead->id));
    }

    public function test_view_lead_shows_delete_payment_only_to_super_admin_and_only_with_the_ledger(): void
    {
        [$lead, , $payments] = $this->booking([10000, 10000], 20000);
        $url = '/admin/leads/'.$lead->id;
        $this->get($url)->assertOk()->assertSee('Payment History')->assertSee('<th data-priority="8">Action</th>', false)
            ->assertSee('data-payment-id="'.$payments[0]->id.'"', false)
            ->assertSee('data-payment-id="'.$payments[1]->id.'"', false);

        foreach (['owner', 'admin'] as $role) {
            $this->actingAs($this->user($role));
            $this->get($url)->assertOk()->assertDontSee('<th data-priority="8">Action</th>', false)
                ->assertDontSee('data-payment-id=', false);
        }

        // Ledger unavailable (migration pending): no Delete column, same availability rule as Reverse.
        $this->actingAs($this->user('super-admin'));
        $this->app->instance(EffectiveCustomerPayments::class, new class extends EffectiveCustomerPayments {
            public function available(): bool
            {
                return false;
            }
        });
        $this->get($url)->assertOk()->assertDontSee('data-payment-id=', false);
    }

    public function test_duplicates_and_mutual_exclusion_with_reverse_are_conflicts(): void
    {
        [$lead, , $payments] = $this->booking();
        $this->postJson($this->deleteUrl($payments[0]), $this->body())->assertOk();
        $this->postJson($this->deleteUrl($payments[0]), $this->body())->assertStatus(409);
        $this->actingAs($this->user('owner'));
        $this->postJson('/admin/payments/'.$payments[0]->id.'/reverse', $this->body('Owner reverse after delete'))->assertStatus(409);
        $this->postJson('/admin/payments/'.$payments[1]->id.'/reverse', $this->body('Owner reverses second'))->assertOk();
        $this->actingAs($this->user('super-admin'));
        $this->postJson($this->deleteUrl($payments[1]), $this->body())->assertStatus(409);
        $reference = (string) Str::uuid();
        $this->postJson($this->deleteUrl($payments[2]), ['reason' => 'Reference first use', 'reference' => $reference])->assertOk();
        $this->postJson($this->deleteUrl($payments[3]), ['reason' => 'Reference reused here', 'reference' => $reference])->assertStatus(409);
        $this->postJson($this->deleteUrl($payments[3]), ['reason' => 'Client amount', 'reference' => (string) Str::uuid(), 'amount' => 1])->assertStatus(422);
        $this->assertSame(3, DB::table('customer_payment_reversals')->where('lead_id', $lead->id)->count());
        $this->assertEquals(10000, app(EffectiveCustomerPayments::class)->approvedForLead($lead->id), 'no double deduction');

        // The ledger stays immutable for deletions too.
        $deletion = CustomerPaymentReversal::where('payment_audit_id', $payments[0]->id)->sole();
        foreach ([fn () => DB::table('customer_payment_reversals')->where('id', $deletion->id)->delete(),
            fn () => DB::table('customer_payment_reversals')->where('id', $deletion->id)->update(['context' => '{}']),
            fn () => DB::table('payment_audit_trail')->where('id', $payments[0]->id)->delete()] as $mutation) {
            try { DB::transaction($mutation); $this->fail('Immutable history was modified.'); }
            catch (\Illuminate\Database\QueryException $e) { $this->assertNotEmpty($e->getMessage()); }
        }
    }

    public function test_deletion_is_booked_in_its_own_month_and_financial_year(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00'));
        [$lead, , $payments] = $this->booking([10000, 10000, 10000, 10000], 40000, '2026-10-15 12:00:00');
        $cash = app(EffectiveCustomerPayments::class);
        $accounts = app(\App\Services\Accounts\AccountsHomeService::class);
        $october = $cash->cashForPeriod('2026-10-01', '2026-11-01');
        $december = $cash->cashForPeriod('2026-12-01', '2027-01-01');
        $accountsOctober = $accounts->cashForMonth(Carbon::parse('2026-10-01'));
        $accountsDecember = $accounts->cashForMonth(Carbon::parse('2026-12-01'));

        $this->postJson($this->deleteUrl($payments[0]), $this->body('December deletion of October receipt'))->assertOk();
        $this->assertSame($october, $cash->cashForPeriod('2026-10-01', '2026-11-01'), 'October collections not rewritten');
        $this->assertSame($december - 10000, $cash->cashForPeriod('2026-12-01', '2027-01-01'), 'correction booked in December');
        $this->assertSame($accountsOctober, $accounts->cashForMonth(Carbon::parse('2026-10-01')));
        $this->assertEquals($accountsDecember['collected'] - 10000, $accounts->cashForMonth(Carbon::parse('2026-12-01'))['collected']);
        $this->assertEquals(30000, $cash->approvedForLead($lead->id));

        // Financial year boundary: paid 20 March 2027 (FY 2026-27), deleted 2 April 2027 (FY 2027-28).
        Carbon::setTestNow(Carbon::parse('2027-03-20 10:00:00'));
        [$lead2, , $marchPayments] = $this->booking([7000], 7000, '2027-03-20 10:00:00');
        $fy2627 = $cash->cashForPeriod('2026-04-01', '2027-04-01');
        $april = $cash->cashForPeriod('2027-04-01', '2027-05-01');
        Carbon::setTestNow(Carbon::parse('2027-04-02 09:00:00'));
        $this->postJson($this->deleteUrl($marchPayments[0]), $this->body('April deletion of March receipt'))->assertOk();
        $this->assertSame($fy2627, $cash->cashForPeriod('2026-04-01', '2027-04-01'), 'closed FY unchanged');
        $this->assertSame($april - 7000, $cash->cashForPeriod('2027-04-01', '2027-05-01'), 'correction in the new FY');
        $this->assertEquals(0, $cash->approvedForLead($lead2->id));
    }

    public function test_exports_profit_and_documents_follow_one_deletion_without_rewriting_them(): void
    {
        [$lead, $followup, $payments] = $this->booking([5000, 3000, 2000, 4000], 28000);
        $actor = $this->user('operations');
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

        // Voucher-generated booking: deletion allowed, voucher/invoice/vendor payable untouched.
        $this->postJson($this->deleteUrl($payments[1]), $this->body('Only cash recognition changes'))->assertOk()
            ->assertJsonPath('booking_amount', 28000)->assertJsonPath('effective_approved', 11000);
        foreach ([\App\Exports\PaymentReportExport::class, \App\Exports\RideStatusExport::class] as $class) {
            $row = (array) (new $class())->collection()->firstWhere('lead_id', $lead->id);
            $this->assertEquals(28000, $row['total_amount'], $class); $this->assertEquals(11000, $row['received_amount'], $class);
        }
        $financial = app(\App\Services\Reports\ProfitLossSummaryService::class)->forFollowup($followup->fresh());
        $this->assertEquals(16000, $financial['booking_profit']);
        $this->assertEquals(-1000, $financial['profit']);
        $this->assertSame($before, array_map(fn ($m) => $m->fresh()->getAttributes(), $protected), 'issued documents not rewritten');
        $this->assertSame($refunds, DB::table('lead_refunds')->orderBy('id')->get()->toJson(), 'refunds untouched');
        $this->assertSame(1, \App\Models\Voucher::where('lead_id', $lead->id)->count());
    }

    public function test_effective_status_resolver_on_postgres(): void
    {
        [$lead, $followup, $payments] = $this->booking();
        DB::table('lead_followups')->where('id', $followup->id)->update(['status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED]);
        $statusService = app(LeadStatusTransitionService::class);
        $resolver = app(EffectivePaymentStatusResolver::class);
        $filtered = function (int $status) use ($lead): bool {
            $query = Lead::query()->whereKey($lead->id);
            app(LeadStatusTransitionService::class)->filterLatestActivity($query, (string) $status);
            return $query->exists();
        };
        $this->assertSame('Full Payment Received', $statusService->displayedBusinessStatusLabel($lead));
        $this->assertTrue($filtered(3));

        $this->postJson($this->deleteUrl($payments[0]), $this->body())->assertOk();
        $this->assertSame('Partial Payment Received', $statusService->displayedBusinessStatusLabel($lead->fresh()));
        $this->assertFalse($filtered(3));
        $this->assertTrue($filtered(4));

        foreach ([1, 2, 3] as $i) {
            $this->postJson($this->deleteUrl($payments[$i]), $this->body())->assertOk();
        }
        $this->assertSame(EffectivePaymentStatusResolver::PAYMENT_VOIDED_LABEL, $statusService->displayedBusinessStatusLabel($lead->fresh()));
        $this->assertFalse($filtered(3));
        $this->assertFalse($filtered(4));
        $this->assertSame(LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, (int) DB::table('lead_followups')->where('id', $followup->id)->value('status'), 'stored status kept');
        $counts = $resolver->adjustBusinessStatusCounts(collect([3 => 1]), Lead::query()->whereKey($lead->id)->select('id'));
        $this->assertSame(0, (int) $counts->get(3, 0));
        $this->assertSame(0, (int) $counts->get(4, 0));

        // Payment Review export (Status column) shows the effective status, not the stored one.
        $export = new \App\Exports\PaymentReportExport(['status' => 'all'], true);
        $mapped = null;
        foreach ($export->generator() as $exportRow) {
            if ((string) $exportRow['lead_id'] === (string) $lead->id) {
                $mapped = $export->map($exportRow);
            }
        }
        $this->assertNotNull($mapped, 'lead present in Payment Review export');
        $this->assertSame('₹0.00', $mapped[6]);
        $this->assertSame(EffectivePaymentStatusResolver::PAYMENT_VOIDED_LABEL, $mapped[8]);

        // Sales permissions: unpaid restored (no voucher, no completed ride yet).
        $this->assertFalse($statusService->salesPaymentRestrictionApplies($lead->fresh()));

        // Ride Status (voucher-generated bookings only) shows the effective status for the affected lead.
        \App\Models\Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'operation_team_user_id' => $this->user('operations')->id, 'status' => 1]);
        \App\Models\LeadRide::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'from_date' => now()->addDay(), 'to_date' => now()->addDay()->addHour()]);
        $row = (array) (new \App\Exports\RideStatusExport())->collection()->firstWhere('lead_id', $lead->id);
        $this->assertSame(EffectivePaymentStatusResolver::PAYMENT_VOIDED_LABEL, $row['status_text']);
        $this->assertEquals(0, $row['received_amount']);
        $this->assertTrue($statusService->salesPaymentRestrictionApplies($lead->fresh()), 'voucher keeps Sales restrictions');
    }

    /** @dataProvider raceActions */
    public function test_concurrent_http_requests_create_exactly_one_ledger_row(string $first, string $second): void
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
            (require database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php'))->up();
            $role = (string) Str::uuid(); $actor = (string) Str::uuid(); $client = (string) Str::uuid();
            $lead = (string) Str::uuid(); $followup = (string) Str::uuid();
            $race->table('user_types')->insert(['id' => $role, 'user_type' => 'Super Admin', 'status' => 1]);
            $race->table('users')->insert(['id' => $actor, 'user_type_id' => $role, 'name' => 'Synthetic race actor',
                'email' => Str::uuid().'@wave1.invalid', 'password' => bcrypt('synthetic-only'), 'status' => 1]);
            $race->table('clients')->insert(['id' => $client, 'name' => 'Synthetic race client']);
            $race->table('leads')->insert(['id' => $lead, 'client_id' => $client]);
            $race->table('lead_followups')->insert(['id' => $followup, 'lead_id' => $lead, 'status' => 4,
                'total_amount' => 40000, 'pricing_revision' => true, 'created_at' => now(), 'updated_at' => now()]);
            $ids = [];
            foreach ([10000, 10000, 10000, 10000] as $amount) {
                $id = (string) Str::uuid(); $ids[] = $id;
                $race->table('payment_audit_trail')->insert(['id' => $id, 'lead_followup_id' => $followup,
                    'paid_amount' => $amount, 'payment_status' => 1, 'paid_date' => now(), 'created_by' => $actor]);
            }
            $auditsBefore = $race->table('payment_audit_trail')->orderBy('id')->get()->toJson();
            $race->beginTransaction();
            $race->table('leads')->where('id', $lead)->lockForUpdate()->first();
            foreach ([$first, $second] as $action) {
                $process = new \Symfony\Component\Process\Process([PHP_BINARY,
                    base_path('tests/Support/financial_deletion_worker.php'), $schema, $ids[1], $actor, $action], base_path());
                $process->setTimeout(40); $process->start(); $processes[] = $process;
            }
            $waiters = 0; $deadline = microtime(true) + 15;
            do {
                $race->select('SELECT pg_stat_clear_snapshot()');
                $waiters = (int) $race->selectOne("select count(*) as n from pg_stat_activity where application_name='financial-deletion-worker' and wait_event_type='Lock'")->n;
                if ($waiters >= 2) break;
                usleep(50000);
            } while (microtime(true) < $deadline);
            $race->commit();
            $statuses = [];
            foreach ($processes as $process) {
                $process->wait(); $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $result = json_decode(trim($process->getOutput()), true);
                $this->assertIsArray($result, $process->getOutput()); $statuses[] = $result['http'];
            }
            sort($statuses); $this->assertSame([200, 409], $statuses);
            $this->assertGreaterThanOrEqual(2, $waiters, 'Both HTTP workers must overlap at the database lock.');
            $winner = $race->table('customer_payment_reversals')->sole();
            $this->assertSame($ids[1], $winner->payment_audit_id);
            $this->assertEquals(10000, $winner->amount);
            $this->assertSame($auditsBefore, $race->table('payment_audit_trail')->orderBy('id')->get()->toJson());
            $this->assertEquals(30000, app(EffectiveCustomerPayments::class)->approvedForLead($lead), 'exactly one deduction');
            fwrite(STDOUT, json_encode(['t064_concurrency' => "$first+$second", 'statuses' => $statuses, 'simultaneous_waiters' => $waiters]).PHP_EOL);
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

    public static function raceActions(): array
    {
        return ['two deletions' => ['delete', 'delete'], 'deletion and reversal' => ['delete', 'reverse']];
    }
}
