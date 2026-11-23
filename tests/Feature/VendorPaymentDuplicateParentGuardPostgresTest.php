<?php
namespace Tests\Feature;

use App\Models\{Lead, LeadFollowup, LeadRide, LeadVendorPayment, User, VendorPayment, VendorRefund, Voucher};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * A vendor that has more than one parent row on the same
 * voucher is an ambiguous liability: payments against it must be refused
 * until Accounts reconciles it. Isolated QA PostgreSQL; rolled back.
 */
class VendorPaymentDuplicateParentGuardPostgresTest extends IsolatedWave2PostgresTestCase
{
    private string $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->actingAs(User::where('email', 'super-admin@wave1.invalid')->firstOrFail());
        $this->lead = Lead::forceCreate([
            'id' => (string) Str::uuid(),
            'client_id' => DB::table('clients')->where('email', 'browser@wave1.invalid')->sole()->id,
        ])->id;
    }

    private function voucher(): Voucher
    {
        return Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $this->lead, 'operation_team_user_id' => auth()->id(), 'status' => 1]);
    }

    private function parent(Voucher $voucher, string $vendorId, float $vendorAmount = 434000): LeadVendorPayment
    {
        return LeadVendorPayment::forceCreate(['id' => (string) Str::uuid(), 'voucher_id' => $voucher->id, 'lead_id' => $this->lead,
            'vendor_id' => $vendorId, 'total_service_amount' => $vendorAmount + 42000, 'total_vendor_service_amount' => $vendorAmount, 'payment_status' => '1']);
    }

    private function pay(LeadVendorPayment $parent, float $amount)
    {
        return $this->postJson(route('admin.account.vendor-payments.store'), [
            'lead_vendor_payment_id' => $parent->id, 'payment_method' => 'Bank Transfer', 'paid_amount' => $amount,
            'paid_date' => now()->toDateString(), 'receipt' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
        ]);
    }

    private function vendors(int $n): array
    {
        $ids = DB::table('vendors')->limit($n)->pluck('id')->map(fn ($id) => (string) $id)->all();
        if (count($ids) < $n) $this->markTestSkipped('QA seed needs at least '.$n.' vendors.');
        return $ids;
    }

    public function test_payment_against_a_duplicated_vendor_liability_is_refused_and_writes_nothing(): void
    {
        [$vendor] = $this->vendors(1);
        $voucher = $this->voucher();
        $first = $this->parent($voucher, $vendor);
        $second = $this->parent($voucher, $vendor);
        $historyBefore = DB::table('vendor_payments')->count();

        foreach ([$first, $second] as $parent) {
            $this->pay($parent, 434000)->assertStatus(423)
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'DUPLICATE_VENDOR_LIABILITY');
        }

        $this->assertSame($historyBefore, DB::table('vendor_payments')->count());
        $this->assertSame(2, LeadVendorPayment::where('voucher_id', $voucher->id)->count(), 'Historical rows are never deleted or merged.');
    }

    public function test_existing_payment_history_on_a_duplicated_liability_is_preserved(): void
    {
        [$vendor] = $this->vendors(1);
        $voucher = $this->voucher();
        $paid = $this->parent($voucher, $vendor);
        DB::table('vendor_payments')->insert(['id' => (string) Str::uuid(), 'lead_vendor_payment_id' => $paid->id, 'payment_method' => 'Bank Transfer',
            'paid_amount' => 5000, 'paid_date' => now()->toDateString(), 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->parent($voucher, $vendor);

        $this->pay($paid, 1000)->assertStatus(423);

        $this->assertSame(1, DB::table('vendor_payments')->where('lead_vendor_payment_id', $paid->id)->count());
        $this->assertEquals(5000, DB::table('vendor_payments')->where('lead_vendor_payment_id', $paid->id)->value('paid_amount'));
    }

    public function test_normal_and_partial_payments_on_a_single_parent_still_work(): void
    {
        [$vendor] = $this->vendors(1);
        $parent = $this->parent($this->voucher(), $vendor, 10000);

        $this->pay($parent, 4000)->assertOk();
        $this->pay($parent, 6000)->assertOk();

        $this->assertEquals(10000, DB::table('vendor_payments')->where('lead_vendor_payment_id', $parent->id)->sum('paid_amount'));
    }

    public function test_legitimate_multi_vendor_voucher_is_not_blocked(): void
    {
        [$vendorA, $vendorB] = $this->vendors(2);
        $voucher = $this->voucher();
        $a = $this->parent($voucher, $vendorA, 20000);
        $b = $this->parent($voucher, $vendorB, 6000);

        $this->pay($a, 20000)->assertOk();
        $this->pay($b, 6000)->assertOk();
    }

    public function test_duplicate_on_one_vendor_does_not_block_another_vendor_on_the_same_voucher(): void
    {
        [$vendorA, $vendorB] = $this->vendors(2);
        $voucher = $this->voucher();
        $this->parent($voucher, $vendorA);
        $dupA = $this->parent($voucher, $vendorA);
        $b = $this->parent($voucher, $vendorB, 6000);

        $this->pay($dupA, 434000)->assertStatus(423);
        $this->pay($b, 6000)->assertOk();
    }

    public function test_accounts_can_record_payment_but_sales_cannot(): void
    {
        [$vendor] = $this->vendors(1);
        $parent = $this->parent($this->voucher(), $vendor, 10000);

        $this->actingAs(User::where('email', 'sales-executive@wave1.invalid')->sole());
        $this->pay($parent, 4000)->assertForbidden();
        $this->assertFalse($parent->vendorPayments()->exists());

        $this->actingAs(User::where('email', 'accounts@wave1.invalid')->sole());
        $this->pay($parent, 4000)->assertOk();
    }

    public function test_payment_cannot_exceed_the_remaining_adjusted_payable_by_one_paisa(): void
    {
        [$vendor] = $this->vendors(1);
        $parent = $this->parent($this->voucher(), $vendor, 10000);
        $this->pay($parent, 7000.01)->assertOk();
        $priorPayment = $parent->vendorPayments()->sole()->getAttributes();
        VendorRefund::create([
            'lead_id' => $this->lead, 'lead_vendor_payment_id' => $parent->id,
            'vendor_id' => $vendor, 'cancellation_amount' => 6000,
            'refund_amount' => 2000.02, 'refund_date' => now(), 'refund_reason' => 'Recorded refund',
        ]);
        VendorPayment::create([
            'lead_vendor_payment_id' => $parent->id, 'paid_amount' => 500, 'status' => 0,
        ]);

        $this->pay($parent, 1000.02)->assertStatus(422)
            ->assertJsonPath('code', 'VENDOR_PAYMENT_EXCEEDS_BALANCE');
        $this->assertCount(2, $parent->vendorPayments);
        $this->assertCount(1, Storage::disk('public')->allFiles('vendor-payment-receipts'));
        $this->pay($parent, 1000.01)->assertOk();
        $this->assertSame($priorPayment, VendorPayment::findOrFail($priorPayment['id'])->getAttributes());
        $this->assertSame('paid', $parent->fresh()->payment_status);
    }

    public function test_cancelled_ride_blocks_ambiguous_vendor_settlement_without_changes(): void
    {
        [$vendor, $other] = $this->vendors(2);
        $voucher = $this->voucher();
        $first = $this->parent($voucher, $vendor, 10000);
        $second = $this->parent($voucher, $vendor, 10000);
        $unrelated = $this->parent($voucher, $other, 10000);
        $ride = $this->cancelledRide();
        $history = VendorRefund::create([
            'lead_id' => $this->lead, 'lead_vendor_payment_id' => $first->id,
            'vendor_id' => $vendor, 'ride_id' => $ride->id, 'cancellation_amount' => 2500,
            'refund_amount' => 0, 'refund_date' => now(), 'refund_reason' => 'Historical assessment',
        ])->fresh();
        $before = $this->financialState();

        foreach ([$first, $second, $second] as $parent) {
            $this->settle($ride, $parent)->assertStatus(423)
                ->assertJsonPath('code', 'DUPLICATE_VENDOR_LIABILITY');
        }
        $this->assertSame($before, $this->financialState());
        $this->settle($ride, $unrelated)->assertOk()->assertJsonPath('success', true);
        $this->assertSame($history->getAttributes(), $history->fresh()->getAttributes());
    }

    public function test_distinct_vendor_settlements_are_independent_and_a_repeated_assessment_keeps_its_queue_row(): void
    {
        [$vendorA, $vendorB] = $this->vendors(2);
        $voucher = $this->voucher();
        $a = $this->parent($voucher, $vendorA, 10000);
        $b = $this->parent($voucher, $vendorB, 10000);
        $ride = $this->cancelledRide();
        $this->pay($a, 6000)->assertOk();
        $this->pay($b, 6000)->assertOk();

        $this->actingAs(User::where('email', 'sales-executive@wave1.invalid')->sole());
        $this->settle($ride, $a)->assertForbidden();
        $this->actingAs(User::where('email', 'operations@wave1.invalid')->sole());
        $this->settle($ride, $a)->assertOk();
        $saved = $a->vendorRefunds()->sole();
        $this->assertSame(VendorRefund::STATUS_PENDING, $saved->status);
        $this->get(route('admin.operations.vendor-refunds.index'))->assertOk()->assertSee($a->vendor->name);
        $this->settle($ride, $a)->assertOk();
        $this->assertSame($saved->id, $a->vendorRefunds()->sole()->id);
        $this->settle($ride, $b)->assertOk();
        $this->assertSame(2, VendorRefund::where('ride_id', $ride->id)->count());
    }

    private function cancelledRide(): LeadRide
    {
        $ride = LeadRide::create([
            'id' => (string) Str::uuid(), 'lead_id' => $this->lead,
            'from_date' => now(), 'to_date' => now()->addHour(),
            'from_place' => 'Delhi', 'to_place' => 'Mumbai',
        ]);
        LeadFollowup::create([
            'id' => (string) Str::uuid(), 'lead_id' => $this->lead,
            'followed_by' => auth()->id(), 'status' => LeadFollowup::STATUS_CANCELLED,
        ]);

        return $ride;
    }

    private function settle(LeadRide $ride, LeadVendorPayment $parent)
    {
        return $this->postJson(route('admin.rides.ride-status.save-vendor-refund', $ride->id), [
            'stage' => 'cancellation', 'lead_vendor_payment_id' => $parent->id,
            'cancellation_amount' => 3000, 'refund_amount' => 0, 'refund_reason' => 'QA assessment',
        ]);
    }

    private function financialState(): array
    {
        $followups = DB::table('lead_followups')->where('lead_id', $this->lead);
        $parents = DB::table('lead_vendor_payments')->where('lead_id', $this->lead);

        return json_decode(json_encode([
            $followups->orderBy('id')->get()->toArray(),
            $parents->orderBy('id')->get()->toArray(),
            DB::table('vendor_refunds')->where('lead_id', $this->lead)->orderBy('id')->get()->toArray(),
            DB::table('vendor_payments')->whereIn('lead_vendor_payment_id', (clone $parents)->select('id'))
                ->orderBy('id')->get()->toArray(),
            DB::table('lead_refunds')->whereIn('lead_followup_id', (clone $followups)->select('id'))
                ->orderBy('id')->get()->toArray(),
            DB::table('activity_audits')->where('lead_id', $this->lead)->orderBy('id')->get()->toArray(),
        ], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function concurrentRequests(): array
    {
        return [
            'legitimate installments competing for the balance' => ['pay', false, [200, 422], 1],
            'payments to duplicate parents' => ['pay', true, [423, 423], 0],
            'repeated settlement of one parent' => ['settle', false, [200, 200], 1],
            'settlements of duplicate parents' => ['settle', true, [423, 423], 0],
        ];
    }

    /** @dataProvider concurrentRequests */
    public function test_concurrent_requests_are_serialized(
        string $action,
        bool $duplicate,
        array $expectedStatuses,
        int $expectedRows
    ): void {
        // A separate schema makes committed synthetic fixtures visible to both
        // workers without exposing any fixture writes to the public QA schema.
        $schema = 'vendor_finance_qa_'.bin2hex(random_bytes(6));
        config(['database.connections.vendor_race' => array_merge(
            config('database.connections.pgsql'),
            ['schema' => $schema]
        )]);
        $db = DB::connection('vendor_race');
        $this->assertSame('accretion_wave1_qa', $db->selectOne('select current_database() as db')->db);
        $db->statement('CREATE SCHEMA '.$schema);
        $workers = [];

        try {
            foreach (['users', 'user_types', 'clients', 'leads', 'vouchers', 'lead_rides', 'lead_followups',
                'vendors', 'lead_vendor_payments', 'lead_vendor_payment_details', 'vendor_payments',
                'vendor_refunds', 'activity_audits'] as $table) {
                $db->statement("CREATE TABLE {$schema}.{$table} (LIKE public.{$table} INCLUDING ALL)");
            }
            $this->assertSame($schema, $db->selectOne('select current_schema() as schema')->schema);

            [$role, $actor, $client, $lead, $voucher, $vendor, $ride, $first, $second] =
                array_map(fn () => (string) Str::uuid(), range(1, 9));
            $db->table('user_types')->insert(['id' => $role, 'user_type' => 'Super Admin', 'status' => 1]);
            $db->table('users')->insert(['id' => $actor, 'user_type_id' => $role, 'name' => 'QA race actor',
                'email' => 'actor@wave1.invalid', 'password' => bcrypt('synthetic-only'), 'status' => 1]);
            $db->table('clients')->insert(['id' => $client, 'name' => 'QA race client']);
            $db->table('leads')->insert(['id' => $lead, 'client_id' => $client]);
            $db->table('vouchers')->insert(['id' => $voucher, 'lead_id' => $lead,
                'operation_team_user_id' => $actor, 'status' => 1]);
            $db->table('vendors')->insert(['id' => $vendor, 'name' => 'QA race vendor',
                'contact_number' => '9999990015', 'status' => 1]);
            $db->table('lead_rides')->insert(['id' => $ride, 'lead_id' => $lead, 'from_date' => now(),
                'to_date' => now()->addHour(), 'from_place' => 'Delhi', 'to_place' => 'Mumbai']);
            $db->table('lead_followups')->insert(['id' => (string) Str::uuid(), 'lead_id' => $lead,
                'followed_by' => $actor, 'status' => LeadFollowup::STATUS_CANCELLED, 'created_at' => now()]);
            $parents = ['lead_id' => $lead, 'voucher_id' => $voucher, 'vendor_id' => $vendor,
                'total_service_amount' => 10000, 'total_vendor_service_amount' => 10000, 'payment_status' => 'unpaid'];
            $db->table('lead_vendor_payments')->insert(['id' => $first] + $parents);
            if ($duplicate) {
                $db->table('lead_vendor_payments')->insert(['id' => $second] + $parents);
            }
            if ($action === 'settle') {
                $db->table('vendor_payments')->insert(['id' => (string) Str::uuid(),
                    'lead_vendor_payment_id' => $first, 'paid_amount' => 6000, 'status' => 1]);
            }

            $db->beginTransaction();
            $db->table('leads')->where('id', $lead)->lockForUpdate()->first();
            foreach ([$first, $duplicate ? $second : $first] as $parent) {
                $worker = new Process([PHP_BINARY, base_path('tests/Support/vendor_finance_worker.php'),
                    $schema, $actor, $action, $parent, $ride], base_path());
                $worker->setTimeout(45);
                $worker->start();
                $workers[] = $worker;
            }

            $deadline = microtime(true) + 15;
            do {
                $db->select('select pg_stat_clear_snapshot()');
                $waiters = (int) $db->selectOne(
                    "select count(*) as count from pg_stat_activity where application_name = ? and wait_event_type = 'Lock'",
                    [$schema]
                )->count;
                if ($waiters === 2 || !$workers[0]->isRunning() || !$workers[1]->isRunning()) {
                    break;
                }
                usleep(50000);
            } while (microtime(true) < $deadline);
            $db->commit();

            $statuses = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
                $result = json_decode(trim($worker->getOutput()), true, 512, JSON_THROW_ON_ERROR);
                $statuses[] = $result['status'];
            }
            sort($statuses);
            $this->assertSame($expectedStatuses, $statuses);
            $this->assertSame(2, $waiters, 'Both HTTP requests must be waiting at the database lock.');
            $this->assertSame($expectedRows, $db->table($action === 'pay' ? 'vendor_payments' : 'vendor_refunds')->count());
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            while ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            $db->statement('DROP SCHEMA '.$schema.' CASCADE');
            DB::purge('vendor_race');
        }
    }
}
