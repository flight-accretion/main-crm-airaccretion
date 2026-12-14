<?php

namespace Tests\Feature\Kpi;

use App\Models\UserType;
use App\Models\VendorRefund;
use App\Services\Accounts\AccountsHomeService;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;

class AccountsHomeTest extends KpiFeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Mirrors 2026_11_12_162509_add_pricing_revision_to_lead_followups_table.
        if (!Schema::hasColumn('lead_followups', 'pricing_revision')) {
            Schema::table('lead_followups', fn ($t) => $t->boolean('pricing_revision')->nullable());
        }
        Schema::create('vouchers', function ($t) { $t->uuid('id')->primary(); $t->uuid('lead_id'); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->uuid('id')->primary(); $t->uuid('voucher_id'); $t->integer('status'); $t->timestamps(); });
        Schema::create('lead_rides', function ($t) { $t->uuid('id')->primary(); $t->uuid('lead_id'); $t->timestamp('from_date')->nullable(); });
        Schema::create('lead_vendor_payments', function ($t) { $t->uuid('id')->primary(); $t->uuid('lead_id'); $t->decimal('total_vendor_service_amount')->default(0); $t->timestamps(); });
        Schema::create('vendor_payments', function ($t) { $t->uuid('id')->primary(); $t->uuid('lead_vendor_payment_id'); $t->decimal('paid_amount'); $t->date('paid_date')->nullable(); $t->integer('status')->default(1); });
        Schema::create('vendor_refunds', function ($t) { $t->uuid('id')->primary(); $t->uuid('lead_vendor_payment_id'); $t->decimal('cancellation_amount'); $t->decimal('refund_amount'); $t->timestamp('refund_date')->nullable(); $t->integer('status')->nullable(); $t->timestamps(); });
    }

    public function test_empty_dashboard_has_no_sample_values_or_removed_sections(): void
    {
        $actor = $this->createUserWithRole('Accounts viewer', UserType::ACCOUNTS_EXECUTIVE);
        $this->actingAs($actor);
        view()->getFinder()->prependLocation(base_path('tests/Fixtures/kpi-tools/views'));
        $data = app(AccountsHomeService::class)->forMonth(now()->startOfMonth());
        $this->assertSame(0, $data['pending']['payments']);
        $this->assertNull($data['approval']['percent']);
        $this->assertCount(14, $data['chart']);
        $response = $this->get(route('admin.account.dashboard'))->assertOk();
        $html = $response->getContent();
        foreach (['Invoice pending', 'Invoices generated / finalized', 'Approvals within 10 minutes'] as $label) $response->assertSee($label);
        foreach (['GST info missing', 'Invoices blocked', 'Pending transfers to sales', 'QUICK LINKS', 'COMPLIANCE', 'Preview only', '91%'] as $label) $response->assertDontSee($label);
        $this->assertSame(8, substr_count($html, 'class="ah-tile '));
        if ($dir = getenv('CRM_ACCOUNTS_HOME_PREVIEW_DIR')) file_put_contents($dir.'/empty.html', $html);
    }

    public function test_real_money_sums_use_approved_receipts_and_actual_refunds(): void
    {
        $actor = $this->createUserWithRole('Finance', UserType::ACCOUNTS_MANAGER);
        $lead = $this->createLeadFor($actor);
        $this->receipt($lead, 1000, 1, now()->subMinutes(10));
        $this->receipt($lead, 900, 2, now()->subMinutes(30));
        $pending = $this->receipt($lead, 200, null, now()->subDays(4));
        DB::table('lead_refunds')->insert(['id' => Str::uuid(), 'lead_followup_id' => $pending, 'refund_amount' => 120, 'status' => 1, 'created_at' => now()]);
        DB::table('lead_refunds')->insert(['id' => Str::uuid(), 'lead_followup_id' => $pending, 'refund_amount' => 50, 'status' => 2, 'refund_date' => now()]);
        $payment = (string) Str::uuid();
        DB::table('lead_vendor_payments')->insert(['id' => $payment, 'lead_id' => $lead, 'total_vendor_service_amount' => 1000]);
        DB::table('vendor_payments')->insert(['id' => Str::uuid(), 'lead_vendor_payment_id' => $payment, 'paid_amount' => 300, 'paid_date' => now()->toDateString(), 'status' => 1]);
        $vendorRefundId = (string) Str::uuid();
        DB::table('vendor_refunds')->insert([
            'id' => $vendorRefundId, 'lead_vendor_payment_id' => $payment,
            'cancellation_amount' => 100, 'refund_amount' => 20,
            'refund_date' => now(), 'status' => VendorRefund::STATUS_PENDING,
        ]);
        $data = app(AccountsHomeService::class)->forMonth(now()->startOfMonth());
        $this->assertEquals(1000, $data['money']['collected']);
        $this->assertEquals(300, $data['money']['vendor_paid']);
        $this->assertEquals(300, $data['money']['exposure']);
        $this->assertEquals(50, $data['money']['customer_refunded']);
        $this->assertEquals(0, $data['money']['vendor_received']);
        $this->assertEquals(650, $data['money']['net']);
        $this->assertSame(1, $data['pending']['payments']);
        $this->assertEquals(200, $data['pending']['payment_amount']);
        $this->assertSame(1, $data['pending']['vendor_refunds']);
        $this->assertEquals(1000, array_sum(array_column($data['chart'], 'amount')));

        DB::table('vendor_refunds')->where('id', $vendorRefundId)->update(['status' => VendorRefund::STATUS_COMPLETED]);
        $completed = app(AccountsHomeService::class)->forMonth(now()->startOfMonth());
        $this->assertEquals(20, $completed['money']['vendor_received']);
        $this->assertEquals(670, $completed['money']['net']);
        $this->assertSame(0, $completed['pending']['vendor_refunds']);

        $previous = app(AccountsHomeService::class)->forMonth(now()->subMonth()->startOfMonth());
        $this->assertEquals(0, $previous['money']['collected']);
        $this->assertEquals(0, $previous['money']['net']);
        $this->assertSame(1, $previous['pending']['payments'], 'Current queue backlog must not disappear when changing month');
        $this->actingAs($actor);
        view()->getFinder()->prependLocation(base_path('tests/Fixtures/kpi-tools/views'));
        $rendered = $this->get(route('admin.account.dashboard'))->assertOk();
        if ($dir = getenv('CRM_ACCOUNTS_HOME_PREVIEW_DIR')) {
            file_put_contents($dir.'/index.html', $rendered->getContent());
            file_put_contents($dir.'/previous.html', $this->get(route('admin.account.dashboard', ['month' => now()->subMonth()->format('Y-m')]))->getContent());
        }
    }

    public function test_ten_minute_approval_measures_from_submission_not_audit_creation(): void
    {
        $actor = $this->createUserWithRole('SLA', UserType::ACCOUNTS_EXECUTIVE);
        $lead = $this->createLeadFor($actor);
        $this->receipt($lead, 100, 1, now()->subMinutes(10));
        $this->receipt($lead, 100, 1, now()->subMinutes(10)->subSecond());
        $data = app(AccountsHomeService::class)->forMonth(now()->startOfMonth());
        $this->assertSame(50.0, $data['approval']['percent']);
        $this->assertSame(2, $data['approval']['count']);
    }

    public function test_invoice_pending_excludes_existing_drafts_and_gst_is_not_a_blocker(): void
    {
        $actor = $this->createUserWithRole('Invoices', UserType::ACCOUNTS_MANAGER);
        foreach ([null, 1, 2] as $status) {
            $lead = $this->createLeadFor($actor);
            DB::table('lead_followups')->insert(['id' => Str::uuid(), 'lead_id' => $lead, 'status' => 5, 'received_amount' => 100, 'created_at' => now()]);
            $voucher = (string) Str::uuid();
            DB::table('vouchers')->insert(['id' => $voucher, 'lead_id' => $lead]);
            if ($status) DB::table('invoices')->insert(['id' => Str::uuid(), 'voucher_id' => $voucher, 'status' => $status, 'created_at' => now()]);
        }
        $data = app(AccountsHomeService::class)->forMonth(now()->startOfMonth());
        $this->assertSame(1, $data['pending']['invoices']);
        $this->assertSame(2, $data['invoices']['generated']);
        $this->assertSame(1, $data['invoices']['finalized']);
    }

    public function test_dashboard_is_read_only_and_role_gated_and_month_validated(): void
    {
        view()->getFinder()->prependLocation(base_path('tests/Fixtures/kpi-tools/views'));
        foreach (array_merge(UserType::ACCOUNTS_ROLES, UserType::ADMIN_ROLES, UserType::OPERATIONS_ROLES, [UserType::HR, UserType::SALES_EXECUTIVE]) as $role) {
            $actor = $this->createUserWithRole($role, $role);
            $allowed = in_array($role, array_merge(UserType::ACCOUNTS_ROLES, UserType::ADMIN_ROLES), true);
            $this->actingAs($actor)->get(route('admin.account.dashboard'))->assertStatus($allowed ? 200 : 403);
        }
        $this->actingAs($this->createUserWithRole('Validate', UserType::ACCOUNTS_EXECUTIVE));
        $this->getJson(route('admin.account.dashboard', ['month' => '2026-99']))->assertStatus(422);
        DB::enableQueryLog(); DB::flushQueryLog();
        app(AccountsHomeService::class)->forMonth(now());
        $writes = array_filter(DB::getQueryLog(), fn ($q) => preg_match('/^\s*(insert|update|delete|alter|create|drop)\b/i', $q['query']));
        DB::disableQueryLog();
        $this->assertSame([], array_values($writes));
    }

    public function test_vendor_overdue_balance_uses_final_cancellation_liability(): void
    {
        $actor = $this->createUserWithRole('Vendor accounts', UserType::ACCOUNTS_EXECUTIVE);
        $lead = $this->createLeadFor($actor);
        DB::table('lead_rides')->insert(['id' => Str::uuid(), 'lead_id' => $lead, 'from_date' => now()->subDay()]);
        $id = (string) Str::uuid();
        DB::table('lead_vendor_payments')->insert(['id' => $id, 'lead_id' => $lead, 'total_vendor_service_amount' => 1000]);
        DB::table('vendor_payments')->insert(['id' => Str::uuid(), 'lead_vendor_payment_id' => $id, 'paid_amount' => 200]);
        $data = app(AccountsHomeService::class)->forMonth(now());
        $this->assertSame(1, $data['pending']['vendor_overdue']);
        $this->assertEquals(800, $data['pending']['vendor_overdue_amount']);
        DB::table('vendor_refunds')->insert(['id' => Str::uuid(), 'lead_vendor_payment_id' => $id, 'cancellation_amount' => 200, 'refund_amount' => 0, 'status' => 1]);
        $data = app(AccountsHomeService::class)->forMonth(now());
        $this->assertSame(0, $data['pending']['vendor_overdue']);
        $this->assertEquals(0, $data['pending']['vendor_overdue_amount']);
        $this->assertSame(1, $data['pending']['vendor_refunds'], 'Zero-due manual settlement remains in its queue');
    }

    public function test_pending_payments_are_grouped_and_exceptional_matches_approved_money(): void
    {
        $actor = $this->createUserWithRole('Queues', UserType::ACCOUNTS_EXECUTIVE);
        $lead = $this->createLeadFor($actor);
        $this->receipt($lead, 10, null, now()->subDays(2));
        $this->receipt($lead, 20, null, now()->subDay());
        $data = app(AccountsHomeService::class)->forMonth(now());
        $this->assertSame(1, $data['pending']['payments']);
        $this->assertEquals(30, $data['pending']['payment_amount']);
        $this->receipt($lead, 5500, 1, now()->subMinute());
        $data = app(AccountsHomeService::class)->forMonth(now());
        $this->assertSame(1, $data['pending']['exceptional']);
        $this->assertEquals(500, $data['pending']['exceptional_amount']);
    }

    /* ---------- Phantom overpayment after reversal (Exceptional parity) ---------- */

    private function reversalsTable(): void
    {
        if (!Schema::hasTable('customer_payment_reversals')) {
            Schema::create('customer_payment_reversals', function ($t) { $t->uuid('id')->primary(); $t->uuid('payment_audit_id'); $t->timestamps(); });
        }
    }

    public function test_fully_reversed_audited_overpayment_is_not_counted(): void
    {
        $this->reversalsTable();
        $lead = $this->createLeadFor($this->createUserWithRole('Rev', UserType::ACCOUNTS_EXECUTIVE));
        $followup = $this->receipt($lead, 10000, 1, now()->subMinute());
        $audit = DB::table('payment_audit_trail')->where('lead_followup_id', $followup)->value('id');
        DB::table('customer_payment_reversals')->insert(['id' => Str::uuid(), 'payment_audit_id' => $audit]);
        $data = app(AccountsHomeService::class)->forMonth(now());
        $this->assertSame(0, $data['pending']['exceptional']);
        $this->assertEquals(0, $data['pending']['exceptional_amount']);
    }

    public function test_unaudited_legacy_overpayment_keeps_submitted_fallback(): void
    {
        $this->reversalsTable();
        $lead = $this->createLeadFor($this->createUserWithRole('Legacy', UserType::ACCOUNTS_EXECUTIVE));
        $this->receipt($lead, 10000, null, now()->subMinute());
        $data = app(AccountsHomeService::class)->forMonth(now());
        $this->assertSame(1, $data['pending']['exceptional']);
        $this->assertEquals(5000, $data['pending']['exceptional_amount']);
    }

    public function test_rejected_only_audit_history_is_not_a_legacy_overpayment(): void
    {
        $this->reversalsTable();
        $lead = $this->createLeadFor($this->createUserWithRole('Rejected', UserType::ACCOUNTS_EXECUTIVE));
        $this->receipt($lead, 10000, 2, now()->subMinute());
        $data = app(AccountsHomeService::class)->forMonth(now());
        $this->assertSame(0, $data['pending']['exceptional']);
    }

    public function test_surviving_effective_overpayment_still_counts_after_partial_reversal(): void
    {
        $this->reversalsTable();
        $lead = $this->createLeadFor($this->createUserWithRole('Partial', UserType::ACCOUNTS_EXECUTIVE));
        $first = $this->receipt($lead, 1000, 1, now()->subMinutes(2));
        $this->receipt($lead, 5500, 1, now()->subMinute());
        DB::table('customer_payment_reversals')->insert(['id' => Str::uuid(),
            'payment_audit_id' => DB::table('payment_audit_trail')->where('lead_followup_id', $first)->value('id')]);
        $data = app(AccountsHomeService::class)->forMonth(now());
        $this->assertSame(1, $data['pending']['exceptional']);
        $this->assertEquals(500, $data['pending']['exceptional_amount']);
    }

    /* ---------- Authoritative zero price: Accounts = Exceptional ---------- */

    private function exceptionalRows(): \Illuminate\Support\Collection
    {
        foreach (['added_to_sales' => fn ($t) => $t->boolean('added_to_sales')->default(false), 'service_ids' => fn ($t) => $t->text('service_ids')->nullable()] as $column => $define) {
            if (!Schema::hasColumn('lead_followups', $column)) Schema::table('lead_followups', $define);
        }
        if (!Schema::hasTable('services')) Schema::create('services', function ($t) { $t->uuid('id')->primary(); $t->string('service'); $t->timestamps(); });
        auth()->setUser($this->createUserWithRole('Exceptional Viewer', UserType::ACCOUNTS_EXECUTIVE));
        $view = app(\App\Http\Controllers\ExceptionalController::class)->index(\Illuminate\Http\Request::create('/admin/account/exceptional', 'GET'));
        return collect($view->getData()['payments'])->keyBy('lead_id');
    }

    /** Price 30,000 then a later price row; 25,000 approved effective cash. */
    private function repricedLead(string $name, $laterTotal, ?bool $revision): string
    {
        $lead = $this->createLeadFor($this->createUserWithRole($name, UserType::ACCOUNTS_EXECUTIVE));
        $priced = (string) Str::uuid();
        DB::table('lead_followups')->insert(['id' => $priced, 'lead_id' => $lead, 'status' => 3, 'received_amount' => 25000, 'total_amount' => 30000, 'created_at' => now()->subDays(3)]);
        DB::table('payment_audit_trail')->insert(['id' => Str::uuid(), 'lead_followup_id' => $priced, 'paid_amount' => 25000, 'payment_status' => 1, 'paid_date' => now()->subDays(3), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lead_followups')->insert(['id' => Str::uuid(), 'lead_id' => $lead, 'status' => 3, 'received_amount' => 0, 'total_amount' => $laterTotal, 'pricing_revision' => $revision, 'created_at' => now()->subDay()]);
        return $lead;
    }

    public function test_explicit_zero_price_does_not_fall_back_and_matches_exceptional(): void
    {
        $this->reversalsTable();
        $zero = $this->repricedLead('Zero', 0, true);           // intentional ₹0 revision
        $note = $this->repricedLead('Note', 0, null);           // legacy zero note, not authoritative
        $missing = $this->createLeadFor($this->createUserWithRole('Missing', UserType::ACCOUNTS_EXECUTIVE));
        DB::table('lead_followups')->insert(['id' => Str::uuid(), 'lead_id' => $missing, 'status' => 3, 'received_amount' => 1000, 'total_amount' => null, 'created_at' => now()]);

        $data = app(AccountsHomeService::class)->forMonth(now());
        $this->assertSame(1, $data['pending']['exceptional'], 'only the explicit zero lead is an overpayment');
        $this->assertEquals(25000, $data['pending']['exceptional_amount'], '25,000 cash - authoritative 0');

        $rows = $this->exceptionalRows();
        $this->assertTrue($rows->has($zero), 'Exceptional lists the explicit zero lead');
        $this->assertFalse($rows->has($note), 'zero note falls back to 30,000: no excess');
        $this->assertFalse($rows->has($missing), 'missing pricing is not an overpayment');
        $this->assertEquals(0, $rows[$zero]->total_amount);
        $this->assertTrue($rows[$zero]->explicit_zero_price);
        // Same scope, same count and same excess.
        $this->assertSame($data['pending']['exceptional'], $rows->count());
        $this->assertEquals($data['pending']['exceptional_amount'], $rows->sum(fn ($row) => $row->received_amount - $row->total_amount));
    }

    public function test_later_positive_price_still_wins_and_unaudited_fallback_is_unchanged(): void
    {
        $this->reversalsTable();
        $lower = $this->repricedLead('Lower', 20000, true);     // 25,000 cash vs ₹20,000 → 5,000
        $legacy = $this->createLeadFor($this->createUserWithRole('Legacy Zero', UserType::ACCOUNTS_EXECUTIVE));
        // Unaudited legacy lead: submitted receipts 7,000 vs explicit zero.
        DB::table('lead_followups')->insert(['id' => Str::uuid(), 'lead_id' => $legacy, 'status' => 3, 'received_amount' => 7000, 'total_amount' => 0, 'pricing_revision' => true, 'created_at' => now()]);

        $data = app(AccountsHomeService::class)->forMonth(now());
        $rows = $this->exceptionalRows();
        $this->assertSame(2, $data['pending']['exceptional']);
        $this->assertEquals(12000, $data['pending']['exceptional_amount']);
        $this->assertEqualsCanonicalizing([$lower, $legacy], $rows->keys()->all());
        $this->assertEquals($data['pending']['exceptional_amount'], $rows->sum(fn ($row) => $row->received_amount - $row->total_amount));
    }

    public function test_discounted_cancelled_and_normal_pricing_match_exceptional(): void
    {
        $this->reversalsTable();
        foreach (['service_amount', 'discount_amount'] as $column) {
            if (!Schema::hasColumn('lead_followups', $column)) Schema::table('lead_followups', fn ($t) => $t->decimal($column, 15, 2)->nullable());
        }
        // Discounted booking: 35,000 list - 5,000 discount = saved total 30,000; 25,000 cash → no excess.
        $discounted = $this->repricedLead('Discounted', 30000, true);
        DB::table('lead_followups')->where('lead_id', $discounted)->update(['service_amount' => 35000, 'discount_amount' => 5000]);
        // Discount raised later: revised total 22,000 → 3,000 excess.
        $deeper = $this->repricedLead('Deeper Discount', 22000, true);
        // Cancelled later with a zero-value note (no revision flag): price stays 30,000 → no excess.
        $cancelled = $this->repricedLead('Cancelled', 0, null);
        DB::table('lead_followups')->where('lead_id', $cancelled)->where('total_amount', 0)->update(['status' => 2]);
        // Normal positive pricing, no later row: 20,000 price, 21,500 cash → 1,500 excess.
        $normal = $this->createLeadFor($this->createUserWithRole('Normal', UserType::ACCOUNTS_EXECUTIVE));
        $f = (string) Str::uuid();
        DB::table('lead_followups')->insert(['id' => $f, 'lead_id' => $normal, 'status' => 3, 'received_amount' => 21500, 'total_amount' => 20000, 'created_at' => now()->subDay()]);
        DB::table('payment_audit_trail')->insert(['id' => Str::uuid(), 'lead_followup_id' => $f, 'paid_amount' => 21500, 'payment_status' => 1, 'paid_date' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $data = app(AccountsHomeService::class)->forMonth(now());
        $rows = $this->exceptionalRows();
        $this->assertEqualsCanonicalizing([$deeper, $normal], $rows->keys()->all());
        $this->assertSame(2, $data['pending']['exceptional']);
        $this->assertEquals(4500, $data['pending']['exceptional_amount']);
        $this->assertEquals($data['pending']['exceptional_amount'], $rows->sum(fn ($row) => $row->received_amount - $row->total_amount));
        $this->assertEquals(22000, $rows[$deeper]->total_amount);
    }

    public function test_shared_authoritative_price_rule(): void
    {
        $rule = fn (array $attributes) => (new \App\Models\LeadFollowup($attributes))->hasAuthoritativeOverpaymentTotal();
        $this->assertTrue($rule(['total_amount' => 30000]));
        $this->assertTrue($rule(['total_amount' => 0, 'pricing_revision' => true]), 'explicit zero');
        $this->assertFalse($rule(['total_amount' => 0, 'pricing_revision' => null]), 'zero note');
        $this->assertFalse($rule(['total_amount' => 0, 'pricing_revision' => false]), 'preserved-copy zero is not an Exceptional revision');
        $this->assertFalse($rule(['total_amount' => null]), 'missing amount');
        $this->assertFalse($rule([]), 'missing amount');
        $this->expectException(\InvalidArgumentException::class);
        \App\Models\LeadFollowup::authoritativeOverpaymentTotalSql('x; drop');
    }

    /** 30,000 price with 25,000 approved cash; returns [lead, priced follow-up id]. */
    private function pricedLeadOnly(string $name): array
    {
        $lead = $this->createLeadFor($this->createUserWithRole($name, UserType::ACCOUNTS_EXECUTIVE));
        $priced = (string) Str::uuid();
        DB::table('lead_followups')->insert(['id' => $priced, 'lead_id' => $lead, 'status' => 3, 'received_amount' => 25000, 'total_amount' => 30000, 'created_at' => now()->subDays(3)]);
        DB::table('payment_audit_trail')->insert(['id' => Str::uuid(), 'lead_followup_id' => $priced, 'paid_amount' => 25000, 'payment_status' => 1, 'paid_date' => now()->subDays(3), 'created_at' => now(), 'updated_at' => now()]);
        return [$lead, $priced];
    }

    private function updateTotal(string $followupId, $total)
    {
        auth()->setUser($this->createUserWithRole('Exceptional Editor ' . Str::random(4), UserType::ACCOUNTS_EXECUTIVE));
        $request = \Illuminate\Http\Request::create('/admin/account/exceptional/' . $followupId . '/update-total', 'POST', ['total_amount' => $total], [], [], ['HTTP_ACCEPT' => 'application/json']);
        app()->instance('request', $request);
        return app(\App\Http\Controllers\ExceptionalController::class)->updateTotal($request, $followupId);
    }

    public function test_exceptional_update_total_to_zero_saves_authoritative_revision(): void
    {
        $this->reversalsTable();
        $this->exceptionalRows(); // ensures Exceptional columns exist
        [$zeroLead, $zeroFollowup] = $this->pricedLeadOnly('Zero Edit');
        [$positiveLead, $positiveFollowup] = $this->pricedLeadOnly('Positive Edit');

        $this->assertSame(200, $this->updateTotal($zeroFollowup, '0')->getStatusCode());
        $this->assertSame(200, $this->updateTotal($positiveFollowup, '20000')->getStatusCode());

        // Reload from the database.
        $zero = \App\Models\LeadFollowup::findOrFail($zeroFollowup);
        $this->assertSame(0.0, (float) $zero->total_amount);
        $this->assertTrue($zero->pricing_revision, 'explicit ₹0 saved with the revision marker');
        $this->assertTrue($zero->hasAuthoritativeOverpaymentTotal());
        $positive = \App\Models\LeadFollowup::findOrFail($positiveFollowup);
        $this->assertNull($positive->pricing_revision, 'positive price needs no marker and is left unchanged');

        // Accounts and Exceptional: 25,000 (zero) + 5,000 (20,000 price) excess.
        $data = app(AccountsHomeService::class)->forMonth(now());
        $rows = $this->exceptionalRows();
        $this->assertEqualsCanonicalizing([$zeroLead, $positiveLead], $rows->keys()->all());
        $this->assertSame(2, $data['pending']['exceptional']);
        $this->assertEquals(30000, $data['pending']['exceptional_amount']);
        $this->assertEquals($data['pending']['exceptional_amount'], $rows->sum(fn ($row) => $row->received_amount - $row->total_amount));
        // No other row of these bookings was touched or backfilled.
        $this->assertSame(1, DB::table('lead_followups')->where('lead_id', $zeroLead)->count());
    }

    public function test_rejected_follow_up_price_is_not_authoritative(): void
    {
        $this->reversalsTable();
        $this->exceptionalRows();
        // Explicit ₹0 revision on a REJECTED follow-up must not replace the 30,000 price.
        $rejected = $this->repricedLead('Rejected Revision', 0, true);
        DB::table('lead_followups')->where('lead_id', $rejected)->where('total_amount', 0)->update(['status' => \App\Models\LeadFollowup::STATUS_REJECTED]);
        // Same revision on a non-rejected follow-up is honoured.
        $accepted = $this->repricedLead('Accepted Revision', 0, true);

        $data = app(AccountsHomeService::class)->forMonth(now());
        $rows = $this->exceptionalRows();
        $this->assertSame([$accepted], $rows->keys()->all());
        $this->assertSame(1, $data['pending']['exceptional']);
        $this->assertEquals(25000, $data['pending']['exceptional_amount']);
        $this->assertFalse((new \App\Models\LeadFollowup(['total_amount' => 0, 'pricing_revision' => true, 'status' => 9]))->hasAuthoritativeOverpaymentTotal());
        $this->assertTrue((new \App\Models\LeadFollowup(['total_amount' => 0, 'pricing_revision' => true, 'status' => null]))->hasAuthoritativeOverpaymentTotal());
    }

    private function receipt(string $lead, int $amount, ?int $status, $created): string
    {
        $id = (string) Str::uuid();
        DB::table('lead_followups')->insert(['id' => $id, 'lead_id' => $lead, 'status' => 3, 'received_amount' => $amount, 'total_amount' => 5000, 'created_at' => $created]);
        if ($status) DB::table('payment_audit_trail')->insert(['id' => Str::uuid(), 'lead_followup_id' => $id, 'paid_amount' => $amount, 'payment_status' => $status, 'paid_date' => now(), 'created_at' => now(), 'updated_at' => now()]);
        return $id;
    }
}
