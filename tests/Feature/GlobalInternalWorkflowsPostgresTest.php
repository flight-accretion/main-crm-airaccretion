<?php

namespace Tests\Feature;

use App\Models\{Lead, LeadFollowup, LeadRefund, LeadVendorPayment, PaymentAuditTrail, User, UserType, Voucher};
use App\Services\AirpointsIntegrationService;
use App\Services\ExceptionalOpenCases;
use App\Services\SidebarPendingCounts;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Http, Mail, Notification, Storage};
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Functional end-to-end checks of internal workflows on the isolated PostgreSQL QA database:
 * each record is created through the real routes, found on its queue page, moved through its
 * status transition, and the sidebar badge, stored amounts and record IDs are checked before and after.
 * External integrations are faked; every test rolls back.
 */
class GlobalInternalWorkflowsPostgresTest extends IsolatedWave2PostgresTestCase
{
    private User $admin;
    private User $rep;
    private \App\Models\Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        Http::fake();
        Storage::fake('public');
        Storage::fake('local');
        $this->mock(AirpointsIntegrationService::class, fn ($mock) => $mock->shouldReceive('checkRideSynced')
            ->andReturn(['success' => true, 'synced' => true, 'point_claim_id' => 91]));
        $this->admin = User::where('email', 'super-admin@wave1.invalid')->firstOrFail();
        $type = UserType::firstOrCreate(['user_type' => UserType::SALES_EXECUTIVE], ['id' => (string) Str::uuid(), 'status' => 1]);
        $this->rep = User::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Workflow QA Rep',
            'email' => 'workflow-'.Str::random(10).'@wave1.invalid', 'password' => bcrypt('synthetic-only'),
            'status' => 1, 'user_type_id' => $type->id]);
        $this->service = \App\Models\Service::where('service', 'Wave One Invoice QA')->first()
            ?? $this->markTestSkipped('QA seed lacks the invoice QA service.');
        Carbon::setTestNow(Carbon::parse('2026-12-09 11:00:00', config('app.timezone')));
    }

    /** A new lead and client owned by the workflow rep, with a unique identity. */
    private function lead(string $prefix): Lead
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $name = $prefix.'-'.Str::upper(Str::random(6));
        $client = $base->client->replicate();
        $client->forceFill(['id' => (string) Str::uuid(), 'name' => $name, 'email' => strtolower($name).'@workflow-qa.invalid'])->saveQuietly();
        $lead = $base->replicate();
        $lead->forceFill(['id' => (string) Str::uuid(), 'client_id' => $client->id, 'representative_user_id' => $this->rep->id,
            'extra_service_quote' => null])->saveQuietly();
        // Lead creation records the initial status, as Add Lead does.
        LeadFollowup::forceCreate(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => LeadFollowup::STATUS_INITIATED,
            'followed_by' => $this->rep->id, 'followup_note' => 'Workflow QA lead created',
            'created_at' => now()->subDays(5), 'updated_at' => now()->subDays(5)]);
        return $lead->fresh();
    }

    private function priced(Lead $lead, int $status, array $extra = []): LeadFollowup
    {
        return LeadFollowup::forceCreate($extra + ['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => $status,
            'followed_by' => $this->rep->id, 'followup_note' => 'Workflow QA booking', 'total_amount' => 30000,
            'service_amount' => 30000, 'discount_amount' => 0, 'pricing_revision' => true,
            'service_ids' => json_encode([(string) $this->service->id]), 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);
    }

    private function approved(LeadFollowup $followup, float $amount): void
    {
        (new PaymentAuditTrail())->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id,
            'paid_amount' => $amount, 'payment_status' => PaymentAuditTrail::STATUS_APPROVED, 'paid_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer', 'created_by' => $this->admin->id])->saveQuietly();
    }

    private function badge(User $user, string $queue): ?int
    {
        return (new SidebarPendingCounts())->countFor($user, $queue);
    }

    private function approvedReceipts(Lead $lead): float
    {
        return round((float) PaymentAuditTrail::whereIn('lead_followup_id', $lead->leadFollowups()->pluck('id'))
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)->sum('paid_amount'), 2);
    }

    private function addFollowupBalance(Lead $lead): string
    {
        $html = $this->actingAs($this->admin)->get(route('admin.leads.follow-up.create', $lead))->assertOk()->getContent();
        preg_match('/id="pending_amount_value"\s+value="([^"]*)"/', $html, $match);
        return $match[1] ?? 'missing';
    }

    public function test_payment_review_approval_moves_badge_receipts_and_customer_balance(): void
    {
        $lead = $this->lead('WF-PAYREVIEW');
        $this->approved($this->priced($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, ['received_amount' => 10000]), 10000);
        $before = $this->badge($this->admin, 'payment_approval');
        $this->assertSame('20000.00', $this->addFollowupBalance($lead));

        // Sales submits the balance payment through Add Follow-up; stored pricing is preserved.
        $this->actingAs($this->rep)->postJson(route('admin.leads.follow-up.store', $lead), [
            'status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 'notes' => 'Workflow QA balance payment', 'pricing_action' => 'preserve',
            'received_amount' => 20000, 'payment_method' => 'Bank Transfer', 'paid_date' => now()->toDateString(),
            'image' => UploadedFile::fake()->image('workflow-receipt.png'),
        ])->assertOk();
        $submitted = $lead->leadFollowups()->where('status', LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED)->sole();
        $this->assertEquals(20000, $submitted->received_amount);
        $this->assertEquals(30000, $submitted->total_amount, 'pricing preserved');
        $this->assertSame(10000.0, $this->approvedReceipts($lead), 'not approved yet');
        $this->assertSame($before + 1, $this->badge($this->admin, 'payment_approval'), 'badge counts the submitted payment');
        $this->assertSame($before + 1, $this->badge(User::where('email', 'owner@wave1.invalid')->firstOrFail(), 'payment_approval'));
        $this->assertNull($this->badge($this->rep, 'payment_approval'), 'Sales has no payment approval badge');
        $this->actingAs($this->admin)->get(route('admin.account.payment-review'))->assertOk()->assertSee($lead->client->name);
        $this->assertSame('20000.00', $this->addFollowupBalance($lead), 'unapproved receipts do not reduce the balance');

        // Accounts approves it in Payment Review.
        $this->actingAs($this->admin)->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('admin.account.payment-review.approve', $submitted->id), [
                'payment_method' => 'Bank Transfer', 'received_date' => now()->toDateString(), 'payment_reference' => 'WFQA-'.Str::random(8),
            ])->assertOk();
        $audit = PaymentAuditTrail::where('lead_followup_id', $submitted->id)->sole();
        $this->assertSame(PaymentAuditTrail::STATUS_APPROVED, (int) $audit->payment_status);
        $this->assertEquals(20000, $audit->paid_amount);
        $this->assertSame(30000.0, $this->approvedReceipts($lead));
        $this->assertSame($before, $this->badge($this->admin, 'payment_approval'), 'approval removes it from the badge');
        $this->assertSame('0.00', $this->addFollowupBalance($lead));
        $this->assertSame(1, $lead->leadFollowups()->where('status', LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED)->count(), 'no duplicate follow-up');
    }

    public function test_exceptional_overpayment_badge_and_refund_note_flow_into_customer_refund_queue(): void
    {
        $exceptionalBefore = $this->badge($this->admin, 'exceptional');
        $refundBefore = $this->badge($this->admin, 'customer_refund');
        $lead = $this->lead('WF-EXCEPTIONAL');
        $booking = $this->priced($lead, LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, ['received_amount' => 35000]);
        $this->approved($booking, 35000);

        $row = app(ExceptionalOpenCases::class)->rows()->firstWhere('lead_id', $lead->id);
        $this->assertNotNull($row, 'overpaid booking is an open exceptional case');
        $this->assertSame([$booking->id, 30000.0, 35000.0, -5000.0], [$row->followup_id, $row->total_amount, $row->received_amount, $row->balance]);
        $this->assertSame($exceptionalBefore + 1, $this->badge($this->admin, 'exceptional'));
        $this->actingAs($this->admin)->get(route('admin.account.exceptional'))->assertOk()
            ->assertSee($lead->client->name)->assertSee('₹35,000.00 / ₹30,000.00', false)->assertSee('₹-5,000.00', false);
        $this->assertSame('0.00', $this->addFollowupBalance($lead), 'Pending Amount never goes below zero');

        // Accounts raises the refund note for the excess; repeating it must not create a second note.
        foreach ([1, 2] as $attempt) {
            $this->actingAs($this->admin)->postJson(route('admin.account.exceptional.create-refund-note'), [
                'followup_id' => $booking->id, 'refund_amount' => 5000, 'refund_reason' => 'Workflow QA excess payment',
            ])->assertOk()->assertJsonPath('success', true);
        }
        $notes = LeadRefund::where('lead_followup_id', $booking->id)->get();
        $this->assertCount(1, $notes, 'one refund note');
        $this->assertEquals(5000, $notes->first()->refund_amount);
        $row = app(ExceptionalOpenCases::class)->rows()->firstWhere('lead_id', $lead->id);
        $this->assertTrue($row->has_refund_note);
        $this->assertSame($exceptionalBefore + 1, $this->badge($this->admin, 'exceptional'), 'badge equals the page rows, noted cases stay listed');
        $this->assertSame($refundBefore + 1, $this->badge($this->admin, 'customer_refund'), 'the note enters the Customer Refund queue');
        $this->actingAs($this->admin)->get(route('admin.refunds.index'))->assertOk()->assertSee($lead->client->name);
        $this->assertSame(35000.0, $this->approvedReceipts($lead), 'receipts untouched');
    }

    public function test_vendor_payment_reduces_payable_balance_once(): void
    {
        $lead = $this->lead('WF-VENDORPAY');
        $this->approved($this->priced($lead, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, ['received_amount' => 10000]), 10000);
        $vendor = \App\Models\Vendor::where('email', 'invoice-vendor@wave1.invalid')->first()
            ?? $this->markTestSkipped('QA seed lacks the invoice vendor.');
        $ops = User::where('status', 1)->whereHas('userType', fn ($q) => $q->where('user_type', UserType::OPERATIONS_MANAGER))->firstOrFail();
        $this->actingAs($this->admin)->post(route('admin.vouchers.store'), [
            'lead_id' => $lead->id, 'client_name' => $lead->client->name, 'client_email' => $lead->client->email,
            'client_phone' => '9999990004', 'operation_team_user_id' => $ops->id,
            'services' => [['service_id' => $this->service->id, 'vendor_id' => $vendor->id, 'amount' => 30000, 'vendor_amount' => 20000]],
            'passengers' => [['name' => 'Workflow Passenger', 'age' => 30]],
        ])->assertRedirect();
        $this->assertNull(session('error'), (string) session('error'));
        $payable = LeadVendorPayment::where('lead_id', $lead->id)->sole();
        $this->assertEquals(20000, $payable->total_vendor_service_amount);
        $this->actingAs($this->admin)->get(route('admin.account.vendor-payments'))->assertOk()->assertSee($lead->client->name);

        $pay = fn () => $this->actingAs($this->admin)->postJson(route('admin.account.vendor-payments.store'), [
            'lead_vendor_payment_id' => $payable->id, 'payment_method' => 'Bank Transfer', 'paid_amount' => 5000,
            'paid_date' => now()->toDateString(), 'receipt' => UploadedFile::fake()->create('vendor-receipt.pdf', 10, 'application/pdf'),
        ]);
        $pay()->assertOk();
        $rows = DB::table('vendor_payments')->where('lead_vendor_payment_id', $payable->id)->get();
        $this->assertCount(1, $rows);
        $this->assertEquals(5000, $rows->first()->paid_amount);
        $show = $this->actingAs($this->admin)->getJson(route('admin.account.vendor-payments.show', $payable->id))->assertOk();
        $history = $show->json('per_vendor_histories.'.$payable->id);
        $this->assertEquals(5000, $history['paid_total']);
        $this->assertEquals(15000, (float) $show->json('vendor_payment.total_vendor_service_amount') - $history['paid_total'], 'vendor balance');
        $this->assertSame('partial', $show->json('vendor_payment.payment_status'));
        $this->assertCount(1, $show->json('payment_history'));
        $this->assertSame(10000.0, $this->approvedReceipts($lead), 'vendor payment does not touch customer receipts');
        $this->assertSame('20000.00', $this->addFollowupBalance($lead), 'vendor payment does not touch the customer balance');
    }

    public function test_daily_work_done_counts_the_rep_actions_by_lead(): void
    {
        config(['kpi.activity_event_cutover_at' => null]);
        $active = $this->lead('WF-WORK-ACTIVE');
        $paid = $this->lead('WF-WORK-PAID');
        $cancelled = $this->lead('WF-WORK-CANCEL');
        $store = function (Lead $lead, array $data) { $r = $this->actingAs($this->rep)->postJson(route('admin.leads.follow-up.store', $lead), $data); $this->assertSame(200, $r->getStatusCode(), $r->getContent()); };

        $store($active, ['status' => LeadFollowup::STATUS_ACTIVE, 'notes' => 'Workflow QA call, customer interested',
            'next_followup_date' => now()->addDay()->format('Y-m-d H:i')]);
        $store($paid, ['status' => LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 'notes' => 'Workflow QA advance', 'pricing_action' => 'revise',
            'services' => [$this->service->id], 'service_details' => json_encode([['type' => 'service', 'id' => $this->service->id,
                'original_amount' => 30000, 'discount_amount' => 0, 'final_amount' => 30000]]),
            'service_amount' => 30000, 'total_amount' => 30000, 'received_amount' => 10000, 'paid_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer', 'image' => UploadedFile::fake()->image('workflow-advance.png'),
            'next_followup_date' => now()->addDay()->format('Y-m-d H:i')]);
        $store($cancelled, ['status' => LeadFollowup::STATUS_CANCELLED, 'notes' => 'Workflow QA customer cancelled plans']);

        $details = function (string $type) {
            $response = $this->actingAs($this->rep)->getJson(route('admin.kpi.work-done.details', ['type' => $type, 'date_type' => 'today']))
                ->assertOk()->assertJsonPath('success', true);
            return $response->json('html');
        };
        $expect = ['completed' => $paid, 'active' => $active, 'cancelled' => $cancelled];
        foreach ($expect as $type => $lead) {
            $html = $details($type);
            $this->assertStringContainsString($lead->client->name, $html, $type.' lists its lead');
            foreach ($expect as $other => $otherLead) {
                if ($other !== $type) $this->assertStringNotContainsString($otherLead->client->name, $html, $type.' excludes '.$other);
            }
        }
        $total = $details('total');
        foreach ($expect as $lead) $this->assertStringContainsString($lead->client->name, $total);

        $summary = app(\App\Services\Kpi\KpiWorkDoneService::class)->dashboard($this->rep, [
            'date_type' => 'today', 'from' => now()->startOfDay(), 'to' => now()->endOfDay(),
            'from_date' => now()->toDateString(), 'to_date' => now()->toDateString(), 'user_id' => null,
        ], true)['summary'];
        $this->assertSame(['completed' => 1, 'active' => 1, 'cancelled' => 1, 'total' => 3],
            array_intersect_key($summary, array_flip(['completed', 'active', 'cancelled', 'total'])));
        $this->actingAs($this->rep)->get(route('admin.kpi.work-done.index'))->assertOk();

        // Yesterday's window does not include today's work.
        $this->actingAs($this->rep)->getJson(route('admin.kpi.work-done.details', ['type' => 'total', 'date_type' => 'yesterday']))
            ->assertOk()->assertDontSee($paid->client->name);
    }
}
