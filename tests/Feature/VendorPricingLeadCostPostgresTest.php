<?php

namespace Tests\Feature;

use App\Models\{Lead, LeadFollowup, LeadVendorPayment, LeadVendorPaymentDetail, PaymentAuditTrail, Service, User, UserType, Vendor, VendorPayment, Voucher};
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Vendor Master prices are defaults for NEW vendor selections; the booking's
 * vendor cost is the lead-level amount saved through the voucher
 * (lead_vendor_payment_details.vendor_service_amount + parent total).
 * Isolated QA PostgreSQL; every test is rolled back.
 */
class VendorPricingLeadCostPostgresTest extends IsolatedWave2PostgresTestCase
{
    private Service $service;
    private Vendor $vendor;
    private User $ops;

    protected function setUp(): void
    {
        parent::setUp();
        $path = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($path) && !Schema::hasTable('customer_payment_reversals')) {
            (require $path)->up();
        }
        if (!Schema::hasColumn('vendors', 'service_amounts')) {
            $this->markTestSkipped('QA database lacks the vendor pricing migration.');
        }
        $this->actingAs(User::where('email', 'super-admin@wave1.invalid')->firstOrFail());

        $ops = User::where('status', 1)->whereHas('userType', fn ($q) => $q->where('user_type', UserType::OPERATIONS_MANAGER))->first();
        $service = Service::where('service', 'Wave One Invoice QA')->first();
        $vendor = Vendor::where('email', 'invoice-vendor@wave1.invalid')->first();
        if (!$ops || !$service || !$vendor) $this->markTestSkipped('QA seed lacks Operations user, service or vendor.');
        [$this->ops, $this->service, $this->vendor] = [$ops, $service, $vendor];

        // Vendor Master: Helicopter-style service priced at 25,000 for this vendor.
        $this->vendor->update([
            'status' => 1,
            'service_ids' => array_values(array_unique(array_merge($this->vendor->service_ids ?? [], [$this->service->id]))),
            'service_amounts' => [$this->service->id => '25000.00'],
        ]);
    }

    private function lead(float $customer = 28000): Lead
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->id = (string) Str::uuid();
        $lead->saveQuietly();
        $followup = LeadFollowup::where('lead_id', $base->id)->firstOrFail()->replicate();
        $followup->forceFill(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => 4,
            'total_amount' => $customer, 'service_amount' => $customer, 'discount_amount' => 0,
            'pricing_revision' => true, 'received_amount' => 14000, 'file' => null,
            'created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->saveQuietly();
        $audit = new PaymentAuditTrail();
        $audit->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id, 'paid_amount' => 14000,
            'payment_status' => 1, 'paid_date' => now(), 'payment_method' => 'Bank Transfer', 'created_by' => auth()->id()])->saveQuietly();
        return $lead;
    }

    private function saveVoucher(Lead $lead, $vendorAmount, float $customer = 28000): LeadVendorPayment
    {
        $voucher = Voucher::where('lead_id', $lead->id)->first() ?? Voucher::create(['id' => (string) Str::uuid(),
            'lead_id' => $lead->id, 'operation_team_user_id' => $this->ops->id, 'status' => 1]);
        $this->post(route('admin.vouchers.store'), [
            'lead_id' => $lead->id, 'client_name' => $lead->client->name, 'client_email' => $lead->client->email,
            'client_phone' => '9999990011', 'operation_team_user_id' => $this->ops->id,
            'services' => [['service_id' => $this->service->id, 'vendor_id' => $this->vendor->id,
                'amount' => $customer, 'vendor_amount' => $vendorAmount]],
            'passengers' => [['name' => 'Vendor Pricing Passenger', 'age' => 30]],
        ])->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));

        return LeadVendorPayment::where('voucher_id', $voucher->id)->sole();
    }

    private function detailAmount(LeadVendorPayment $parent): float
    {
        return (float) LeadVendorPaymentDetail::where('lead_vendor_payment_id', $parent->id)->sole()->vendor_service_amount;
    }

    public function test_new_voucher_form_offers_configured_vendor_cost_for_autofill(): void
    {
        $lead = $this->lead();
        $response = $this->get(route('admin.vouchers.form', $lead->id))->assertOk()
            ->assertSee('vendor-cost-autofill.js', false)
            ->assertSee('window.CRM_VENDOR_PRICING', false);

        $matrix = $response->viewData('vendorPricingMatrix');
        $this->assertSame('25000.00', $matrix['services'][$this->service->id][$this->vendor->id]);
    }

    public function test_lead_specific_override_persists_and_is_isolated_from_master_and_other_leads(): void
    {
        // Lead A: the auto-filled 25,000 is overridden to 23,000 for this lead only.
        $leadA = $this->lead();
        $parentA = $this->saveVoucher($leadA, 23000);
        // Lead B: keeps the Vendor Master default.
        $leadB = $this->lead();
        $parentB = $this->saveVoucher($leadB, '25000.00');

        $this->assertEquals(23000, (float) $parentA->total_vendor_service_amount);
        $this->assertEquals(23000, $this->detailAmount($parentA));
        $this->assertEquals(25000, (float) $parentB->total_vendor_service_amount);
        $this->assertEquals(25000, $this->detailAmount($parentB));
        $this->assertSame('25000.00', $this->vendor->fresh()->configuredServiceCost($this->service->id), 'lead edit never writes Vendor Master');

        // Customer selling amount is untouched by vendor pricing.
        $this->assertEquals(28000, (float) LeadVendorPaymentDetail::where('lead_vendor_payment_id', $parentA->id)->sole()->service_amount);

        // A later Vendor Master change does not reprice either booking.
        $this->vendor->update(['service_amounts' => [$this->service->id => '40000.00']]);
        $this->assertEquals(23000, $this->detailAmount($parentA->fresh()));
        $this->assertEquals(23000, (float) $parentA->fresh()->total_vendor_service_amount);
        $this->assertEquals(25000, $this->detailAmount($parentB->fresh()));

        // Reopening Lead A shows its saved amount, not the new master price.
        $reopen = $this->get(route('admin.vouchers.form', $leadA->id))->assertOk();
        $row = collect($reopen->viewData('selectedServices'))->firstWhere('id', $this->service->id);
        $this->assertNotNull($row);
        $this->assertEquals(23000, (float) $row->vendor_amount);
        $this->assertSame('40000.00', $reopen->viewData('vendorPricingMatrix')['services'][$this->service->id][$this->vendor->id],
            'new master price is only offered for a new vendor selection');

        // Re-saving the reopened form with its saved amount keeps 23,000.
        $this->saveVoucher($leadA, $row->vendor_amount);
        $this->assertEquals(23000, (float) LeadVendorPayment::where('lead_id', $leadA->id)->sole()->total_vendor_service_amount);
    }

    public function test_configured_zero_is_a_valid_lead_cost(): void
    {
        $this->vendor->update(['service_amounts' => [$this->service->id => '0.00']]);
        $parent = $this->saveVoucher($this->lead(), '0.00');
        $this->assertEquals(0, (float) $parent->total_vendor_service_amount);
        $this->assertEquals(0, $this->detailAmount($parent));
    }

    public function test_parent_amount_edit_keeps_a_single_service_line_in_sync(): void
    {
        $parent = $this->saveVoucher($this->lead(), 23000);

        $this->putJson(route('admin.account.vendor-payments.update-amount', $parent->id), ['total_vendor_service_amount' => 21000])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertEquals(21000, (float) $parent->fresh()->total_vendor_service_amount);
        $this->assertEquals(21000, $this->detailAmount($parent), 'single line follows the parent payable');
        $this->assertSame('25000.00', $this->vendor->fresh()->configuredServiceCost($this->service->id));
    }

    public function test_aggregate_edit_of_a_multi_line_payment_is_blocked(): void
    {
        // Decision 1, Option B: several lines are edited service-wise on the voucher.
        $parent = $this->saveVoucher($this->lead(), 23000);
        $first = LeadVendorPaymentDetail::where('lead_vendor_payment_id', $parent->id)->sole();
        $second = $first->replicate();
        $second->id = (string) Str::uuid();
        $second->vendor_service_amount = 2000;
        $second->save();

        $this->putJson(route('admin.account.vendor-payments.update-amount', $parent->id), ['total_vendor_service_amount' => 30000])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'This vendor payment has several service lines. Edit each vendor amount from the Voucher page.');

        $this->assertEquals(23000, (float) $parent->fresh()->total_vendor_service_amount);
        $this->assertEquals(23000, (float) $first->fresh()->vendor_service_amount);
        $this->assertEquals(2000, (float) $second->fresh()->vendor_service_amount);
    }

    private function insertVendorRefund(Lead $lead, LeadVendorPayment $parent, array $extra = []): void
    {
        \Illuminate\Support\Facades\DB::table('vendor_refunds')->insert(array_merge(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'lead_vendor_payment_id' => $parent->id, 'vendor_id' => $parent->vendor_id, 'refund_amount' => 1000,
            'refund_date' => now()->toDateString(), 'refund_type' => 'partial', 'refund_reason' => 'Vendor pricing synthetic refund',
            'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()], $extra));
    }

    public function test_rejected_refund_alone_does_not_block_but_active_refunds_still_do(): void
    {
        if (!Schema::hasColumn('vendor_refunds', 'approval_status')) {
            $this->markTestSkipped('QA database lacks vendor refund approval columns.');
        }
        $url = fn ($parent) => route('admin.account.vendor-payments.update-amount', $parent->id);

        // Decision 2, Option B: a rejected, never-completed refund does not block.
        $lead = $this->lead();
        $parent = $this->saveVoucher($lead, 23000);
        $this->insertVendorRefund($lead, $parent, ['approval_status' => \App\Support\RefundApproval::REJECTED, 'status' => \App\Models\VendorRefund::STATUS_PENDING]);
        $this->putJson($url($parent), ['total_vendor_service_amount' => 22000])->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(22000, (float) $parent->fresh()->total_vendor_service_amount);
        $this->assertEquals(22000, $this->detailAmount($parent));

        // Pending approval, approved, and rejected-but-completed refunds still block.
        foreach ([
            ['approval_status' => \App\Support\RefundApproval::PENDING],
            ['approval_status' => \App\Support\RefundApproval::APPROVED],
            ['approval_status' => \App\Support\RefundApproval::REJECTED, 'status' => \App\Models\VendorRefund::STATUS_COMPLETED, 'completed_at' => now()],
        ] as $refund) {
            $blockedLead = $this->lead();
            $blocked = $this->saveVoucher($blockedLead, 23000);
            $this->insertVendorRefund($blockedLead, $blocked, $refund);
            $this->putJson($url($blocked), ['total_vendor_service_amount' => 1])->assertStatus(423);
            $this->assertEquals(23000, (float) $blocked->fresh()->total_vendor_service_amount, json_encode($refund));
            $this->assertEquals(23000, $this->detailAmount($blocked), json_encode($refund));
        }
    }

    public function test_parent_amount_edit_stays_locked_after_payment_or_refund(): void
    {
        $paid = $this->saveVoucher($this->lead(), 23000);
        VendorPayment::create(['id' => (string) Str::uuid(), 'lead_vendor_payment_id' => $paid->id,
            'payment_method' => 'Bank Transfer', 'paid_amount' => 5000, 'paid_date' => now()->toDateString(), 'status' => 1]);
        $this->putJson(route('admin.account.vendor-payments.update-amount', $paid->id), ['total_vendor_service_amount' => 1])
            ->assertStatus(423);
        $this->assertEquals(23000, (float) $paid->fresh()->total_vendor_service_amount);
        $this->assertEquals(23000, $this->detailAmount($paid));

        $refundLead = $this->lead();
        $refunding = $this->saveVoucher($refundLead, 23000);
        \Illuminate\Support\Facades\DB::table('vendor_refunds')->insert(['id' => (string) Str::uuid(), 'lead_id' => $refundLead->id,
            'lead_vendor_payment_id' => $refunding->id, 'vendor_id' => $refunding->vendor_id, 'refund_amount' => 1000,
            'refund_date' => now()->toDateString(), 'refund_type' => 'partial', 'refund_reason' => 'Vendor pricing synthetic refund',
            'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        $this->putJson(route('admin.account.vendor-payments.update-amount', $refunding->id), ['total_vendor_service_amount' => 1])
            ->assertStatus(423);
        $this->assertEquals(23000, $this->detailAmount($refunding));
    }

    /* ---------------- Mandatory acceptance scenario ---------------- */

    /** The Vendor Master default the voucher form offers for a NEW selection. */
    private function offeredDefault(Lead $lead, string $type, string $itemId, string $vendorId): ?string
    {
        return $this->get(route('admin.vouchers.form', $lead->id))->assertOk()
            ->viewData('vendorPricingMatrix')[$type][$itemId][$vendorId] ?? null;
    }

    private function postVoucher(Lead $lead, array $payload): void
    {
        Voucher::where('lead_id', $lead->id)->first() ?? Voucher::create(['id' => (string) Str::uuid(),
            'lead_id' => $lead->id, 'operation_team_user_id' => $this->ops->id, 'status' => 1]);
        $this->post(route('admin.vouchers.store'), array_merge([
            'lead_id' => $lead->id, 'client_name' => $lead->client->name, 'client_email' => $lead->client->email,
            'client_phone' => '9999990011', 'operation_team_user_id' => $this->ops->id,
            'passengers' => [['name' => 'Vendor Pricing Passenger', 'age' => 30]],
        ], $payload))->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));
    }

    private function savedCost(Lead $lead, string $itemId, string $vendorId): float
    {
        return (float) LeadVendorPaymentDetail::query()
            ->whereHas('payment', fn ($q) => $q->where('lead_id', $lead->id)->where('vendor_id', $vendorId))
            ->where('service_id', $itemId)->sole()->vendor_service_amount;
    }

    /** Every screen/export reading the booking's vendor cost, for one parent row. */
    private function screenCosts(LeadVendorPayment $parent): array
    {
        $show = $this->get(route('admin.account.vendor-payments.show', $parent->id))->assertOk();
        $export = new \App\Exports\VendorReportExport(['vendor_id' => $parent->vendor_id]);
        $build = new \ReflectionMethod($export, 'buildRow');
        $build->setAccessible(true);
        $row = $build->invoke($export, $export->query()->whereKey($parent->id)->sole());
        [$plCost] = app(\App\Services\Reports\ProfitLossSummaryService::class)->vendorFinancials([$parent->fresh()]);

        return [
            'vendor_payments_show_total' => (float) $show->json('vendor_payment.total_vendor_service_amount'),
            'vendor_payments_show_lines' => (float) collect($show->json('vendor_payment.payment_details'))->sum('vendor_service_amount'),
            'vendor_payments_payable' => (float) $parent->fresh()->adjusted_vendor_payable,
            'vendor_report_agreed' => (float) $row['original_vendor_amount'],
            'vendor_report_cost' => (float) $row['vendor_service_cost'],
            'profit_loss_vendor_cost' => (float) $plCost,
        ];
    }

    public function test_acceptance_master_default_lead_override_and_later_master_change(): void
    {
        $sid = $this->service->id;
        $vid = $this->vendor->id;
        $serviceRow = fn ($vendorAmount) => ['services' => [['service_id' => $sid, 'vendor_id' => $vid, 'amount' => 28000, 'vendor_amount' => $vendorAmount]]];

        // Lead A: new selection offers the Vendor Master 25,000, then is edited to 23,000 on its voucher.
        $leadA = $this->lead();
        $this->assertSame('25000.00', $this->offeredDefault($leadA, 'services', $sid, $vid));
        $this->postVoucher($leadA, $serviceRow('25000.00'));
        $this->assertEquals(25000, $this->savedCost($leadA, $sid, $vid));
        $this->postVoucher($leadA, $serviceRow('23000'));
        $parentA = LeadVendorPayment::where('lead_id', $leadA->id)->sole();
        $this->assertEquals(23000, $this->savedCost($leadA, $sid, $vid), 'voucher detail');
        $this->assertEquals(23000, (float) $parentA->total_vendor_service_amount, 'parent recalculated');
        foreach ($this->screenCosts($parentA) as $screen => $cost) {
            $this->assertEquals(23000, $cost, $screen);
        }
        $this->assertEquals(28000, (float) LeadVendorPaymentDetail::where('lead_vendor_payment_id', $parentA->id)->sole()->service_amount, 'customer amount unchanged');
        $this->assertSame('25000.00', $this->vendor->fresh()->configuredServiceCost($sid), 'Vendor Master unchanged');

        // Lead B: default 25,000.
        $leadB = $this->lead();
        $this->assertSame('25000.00', $this->offeredDefault($leadB, 'services', $sid, $vid));
        $this->postVoucher($leadB, $serviceRow('25000.00'));
        $this->assertEquals(23000, $this->savedCost($leadA, $sid, $vid), 'Lead B save leaves Lead A alone');

        // Vendor Master changes to 27,000 (through the real Vendor Master update).
        $this->vendor->update(['service_amounts' => [$sid => '27000.00']]);
        $this->assertSame('27000.00', $this->vendor->fresh()->configuredServiceCost($sid));

        // Lead C gets the latest default; A and B keep their saved costs everywhere.
        $leadC = $this->lead();
        $this->assertSame('27000.00', $this->offeredDefault($leadC, 'services', $sid, $vid));
        $this->postVoucher($leadC, $serviceRow('27000.00'));
        $this->assertEquals(27000, $this->savedCost($leadC, $sid, $vid));
        $this->assertEquals(23000, $this->savedCost($leadA, $sid, $vid));
        $this->assertEquals(25000, $this->savedCost($leadB, $sid, $vid));
        foreach ($this->screenCosts(LeadVendorPayment::where('lead_id', $leadB->id)->sole()) as $screen => $cost) {
            $this->assertEquals(25000, $cost, 'Lead B '.$screen);
        }

        // Reopening and re-saving existing vouchers keeps their saved costs.
        foreach ([[$leadA, 23000], [$leadB, 25000]] as [$lead, $expected]) {
            $row = collect($this->get(route('admin.vouchers.form', $lead->id))->assertOk()->viewData('selectedServices'))->firstWhere('id', $sid);
            $this->assertEquals($expected, (float) $row->vendor_amount, 'reopen shows saved cost');
            $this->postVoucher($lead, $serviceRow($row->vendor_amount));
            $this->assertEquals($expected, $this->savedCost($lead, $sid, $vid), 'resave keeps saved cost');
        }
    }

    public function test_acceptance_multiple_services_extras_vendors_zero_and_unconfigured(): void
    {
        $base = $this->service;
        $mkService = function (string $name) use ($base) {
            $s = $base->replicate(); $s->id = (string) Str::uuid(); $s->service = $name; $s->save();
            return $s;
        };
        $service2 = $mkService('Vendor Pricing QA Second Service');
        $service3 = $mkService('Vendor Pricing QA Unconfigured Service');
        $customerExtra = \App\Models\ExtraService::create(['id' => (string) Str::uuid(), 'extra_service' => 'Vendor Pricing QA Customer Extra',
            'extra_service_amount' => 3000, 'status' => 1, 'usage_scope' => \App\Models\ExtraService::SCOPE_CUSTOMER]);
        $vendorExtra = \App\Models\ExtraService::create(['id' => (string) Str::uuid(), 'extra_service' => 'Vendor Pricing QA Vendor Extra',
            'extra_service_amount' => 0, 'status' => 1, 'usage_scope' => \App\Models\ExtraService::SCOPE_VENDOR]);
        $mkVendor = function (string $tag, array $services, array $extras, array $serviceIds) {
            $v = $this->vendor->replicate(); $v->id = (string) Str::uuid();
            $v->name = 'Vendor Pricing QA '.$tag; $v->email = 'vendor-pricing-'.strtolower($tag).'@wave1.invalid';
            $v->contact_number = '+91-90000'.random_int(10000, 99999);
            $v->service_ids = $serviceIds; $v->extra_service_ids = array_keys($extras);
            $v->service_amounts = $services; $v->extra_service_amounts = $extras; $v->save();
            return $v;
        };
        $v1 = $this->vendor;
        $v1->update(['service_ids' => [$base->id], 'extra_service_ids' => [$vendorExtra->id],
            'service_amounts' => [$base->id => '25000.00'], 'extra_service_amounts' => [$vendorExtra->id => '1500.00']]);
        $v2 = $mkVendor('Two', [$service2->id => '7000.00'], [$customerExtra->id => '0.00'], [$service2->id]);
        $v3 = $mkVendor('Three', [], [], [$service3->id]); // offers service 3, no amount configured

        $lead = $this->lead();
        $matrix = $this->get(route('admin.vouchers.form', $lead->id))->assertOk()->viewData('vendorPricingMatrix');
        $this->assertSame('25000.00', $matrix['services'][$base->id][$v1->id]);
        $this->assertSame('7000.00', $matrix['services'][$service2->id][$v2->id]);
        $this->assertSame('0.00', $matrix['extra_services'][$customerExtra->id][$v2->id], 'configured zero is offered');
        $this->assertSame('1500.00', $matrix['extra_services'][$vendorExtra->id][$v1->id]);
        $this->assertArrayNotHasKey($v3->id, $matrix['services'][$service3->id] ?? [], 'unconfigured vendor offers nothing');

        $payload = fn (array $c) => [
            'services' => [
                ['service_id' => $base->id, 'vendor_id' => $v1->id, 'amount' => 28000, 'vendor_amount' => $c['s1']],
                ['service_id' => $service2->id, 'vendor_id' => $v2->id, 'amount' => 9000, 'vendor_amount' => $c['s2']],
                ['service_id' => $service3->id, 'vendor_id' => $v3->id, 'amount' => 5000, 'vendor_amount' => $c['s3']],
            ],
            'extra_services' => [
                ['extra_service_id' => $customerExtra->id, 'vendor_id' => $v2->id, 'amount' => 3000, 'vendor_amount' => $c['ce']],
            ],
            'vendor_extra_services' => [
                ['vendor_id' => $v1->id, 'items' => [['extra_service_id' => $vendorExtra->id, 'selected' => 1, 'amount' => $c['ve']]]],
            ],
        ];
        // Defaults as auto-filled; the unconfigured line carries a manually typed 4,000.
        $this->postVoucher($lead, $payload(['s1' => '25000.00', 's2' => '7000.00', 's3' => '4000', 'ce' => '0.00', 've' => '1500.00']));
        // Lead-specific edits on the voucher: two lines changed, others kept.
        $edited = ['s1' => '23000', 's2' => '7000.00', 's3' => '4000', 'ce' => '250', 've' => '1500.00'];
        $this->postVoucher($lead, $payload($edited));

        $expect = fn () => [
            [$base->id, $v1->id, 23000], [$service2->id, $v2->id, 7000], [$service3->id, $v3->id, 4000],
            [$customerExtra->id, $v2->id, 250], [$vendorExtra->id, $v1->id, 1500],
        ];
        $assertSaved = function (string $when) use ($lead, $expect) {
            foreach ($expect() as [$item, $vendor, $amount]) {
                $this->assertEquals($amount, $this->savedCost($lead, $item, $vendor), "$when: $item/$vendor");
            }
            $totals = LeadVendorPayment::where('lead_id', $lead->id)->pluck('total_vendor_service_amount', 'vendor_id')->map(fn ($v) => (float) $v);
            $this->assertEquals(24500, $totals[$this->vendor->id], "$when: vendor 1 parent = 23,000 + 1,500");
        };
        $assertSaved('after edit');
        $totals = LeadVendorPayment::where('lead_id', $lead->id)->pluck('total_vendor_service_amount', 'vendor_id')->map(fn ($v) => (float) $v);
        $this->assertEquals(7250, $totals[$v2->id], 'vendor 2 parent = 7,000 + 250');
        $this->assertEquals(4000, $totals[$v3->id]);

        // Change every Vendor Master price; the saved booking does not move.
        $v1->update(['service_amounts' => [$base->id => '27000.00'], 'extra_service_amounts' => [$vendorExtra->id => '2000.00']]);
        $v2->update(['service_amounts' => [$service2->id => '9999.00'], 'extra_service_amounts' => [$customerExtra->id => '500.00']]);
        $v3->update(['service_amounts' => [$service3->id => '6000.00']]);
        $assertSaved('after master change');

        // Reopen shows saved costs (not the new defaults) and re-saving them changes nothing.
        $reopen = $this->get(route('admin.vouchers.form', $lead->id))->assertOk();
        $services = collect($reopen->viewData('selectedServices'));
        $this->assertEquals(23000, (float) $services->firstWhere('id', $base->id)->vendor_amount);
        $this->assertEquals(7000, (float) $services->firstWhere('id', $service2->id)->vendor_amount);
        $this->assertEquals(4000, (float) $services->firstWhere('id', $service3->id)->vendor_amount);
        $this->assertEquals(250, (float) collect($reopen->viewData('selectedExtraServices'))->firstWhere('id', $customerExtra->id)->vendor_amount);
        $this->assertEquals(1500, (float) $reopen->viewData('selectedVendorExtraGroups')[(string) $v1->id]['items'][$vendorExtra->id]['amount']);
        $this->postVoucher($lead, $payload($edited));
        $assertSaved('after reopen and re-save');
    }

    public function test_sales_user_cannot_edit_lead_vendor_cost(): void
    {
        $parent = $this->saveVoucher($this->lead(), 23000);
        $sales = User::where('status', 1)->whereHas('userType', fn ($q) => $q->where('user_type', UserType::SALES_EXECUTIVE))->first();
        if (!$sales) $this->markTestSkipped('QA seed lacks a Sales Executive.');
        $this->actingAs($sales);

        $this->putJson(route('admin.account.vendor-payments.update-amount', $parent->id), ['total_vendor_service_amount' => 1])
            ->assertForbidden();
        $this->assertEquals(23000, $this->detailAmount($parent));
    }
}
