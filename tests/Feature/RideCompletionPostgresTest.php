<?php

namespace Tests\Feature;

use App\Exports\RideStatusExport;
use App\Exports\SalesReportExport;
use App\Models\{Client, Invoice, Lead, LeadFollowup, LeadRefund, LeadRide, PaymentAuditTrail, User, UserType, Voucher};
use App\Models\{CustomerRefundSettlement, CustomerRefundTransaction, LeadVendorPayment, Vendor, VendorPayment, VendorRefund};
use App\Services\AirpointsIntegrationService;
use App\Services\LeadStatusTransitionService;
use App\Services\LeadTransferService;
use App\Services\Reports\ProfitLossSummaryService;
use App\Services\SkyrackLeadPayloadBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

class RideCompletionPostgresTest extends IsolatedWave2PostgresTestCase
{
    private function actor(string $role): User
    {
        $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);

        return User::forceCreate([
            'id' => (string) Str::uuid(),
            'name' => 'QA Ride Completion',
            'email' => Str::uuid().'@wave1.invalid',
            'password' => bcrypt('synthetic-only'),
            'user_type_id' => $type->id,
            'status' => 1,
        ]);
    }

    private function lead(User $actor): Lead
    {
        $client = Client::where('email', 'browser@wave1.invalid')->sole();

        return Lead::forceCreate([
            'id' => (string) Str::uuid(),
            'client_id' => $client->id,
            'representative_user_id' => $actor->id,
        ]);
    }

    private function history(Lead $lead, User $actor, int $status, array $attributes = []): LeadFollowup
    {
        return LeadFollowup::forceCreate($attributes + [
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'followed_by' => $actor->id,
            'status' => $status,
            'created_at' => now()->subMinutes(5),
        ]);
    }

    private function ride(Lead $lead, array $attributes = []): LeadRide
    {
        return LeadRide::create($attributes + [
            'id' => (string) Str::uuid(),
            'lead_id' => $lead->id,
            'from_place' => 'QA origin',
            'to_place' => 'QA destination',
            'from_date' => now()->subDay(),
            'to_date' => now()->subDay()->addHour(),
        ]);
    }

    /** @dataProvider completionRequests */
    public function test_first_completion_preserves_zero_price_and_payment_history(string $role, bool $json): void
    {
        $actor = $this->actor($role);
        $lead = $this->lead($actor);
        $this->ride($lead);
        $price = $this->history($lead, $actor, LeadFollowup::STATUS_ACTIVE, [
            'received_amount' => 120,
            'total_amount' => 0,
            'service_amount' => 120,
            'discount_amount' => 120,
            'service_details' => ['synthetic' => ['amount' => 120]],
            'service_ids' => [(string) Str::uuid()],
            'extra_service_ids' => [],
            'pricing_revision' => true,
        ]);
        $payment = PaymentAuditTrail::create([
            'id' => (string) Str::uuid(),
            'lead_followup_id' => $price->id,
            'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
            'paid_amount' => 120,
            'paid_date' => now()->subDay(),
            'payment_method' => 'Bank Transfer',
            'created_by' => $actor->id,
        ]);
        $before = $payment->fresh()->getAttributes();
        $this->mock(AirpointsIntegrationService::class, function ($client) {
            $client->shouldReceive('checkRideSynced')->once()->andReturn(['success' => true, 'synced' => false]);
            $client->shouldReceive('processCompletedRide')->once()->withArgs(fn ($ride, $amount) => (float) $amount === 0.0)
                ->andReturn(['success' => true]);
        });
        $payload = ['status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Synthetic completion',
            'total_amount' => 99999, 'received_amount' => 99999, 'pricing_action' => 'revise'];
        $url = route('admin.leads.follow-up.store', $lead);
        $this->actingAs($actor);

        if ($json) {
            $this->postJson($url, $payload)->assertOk()->assertJson(['success' => true]);
        } else {
            $this->post($url, $payload)->assertRedirect(route('admin.leads.follow-up.create', $lead))->assertSessionHas('success');
        }

        $completed = $lead->leadFollowups()->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)->sole();
        foreach (['total_amount', 'service_amount', 'discount_amount', 'service_details', 'service_ids', 'extra_service_ids', 'pricing_revision'] as $field) {
            $this->assertSame($price->fresh()->getRawOriginal($field), $completed->getRawOriginal($field), $field);
        }
        $this->assertNull($completed->next_followup_date);
        $this->assertSame($before, $payment->fresh()->getAttributes());
        $this->assertSame(1, PaymentAuditTrail::whereIn('lead_followup_id', $lead->leadFollowups()->pluck('id'))->count());
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->assertSame(1, $lead->leadFollowups()->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)->count());
    }

    public static function completionRequests(): array
    {
        return [
            'Super Admin form' => [UserType::SUPER_ADMIN, false],
            'Owner JSON' => [UserType::OWNER, true],
        ];
    }

    /** @dataProvider restorationRequests */
    public function test_restoration_appends_history_without_repeating_completion(string $role, int $status): void
    {
        $actor = $this->actor($role);
        $lead = $this->lead($actor);
        $original = $this->history($lead, $actor, LeadFollowup::STATUS_RIDE_COMPLETED, [
            'total_amount' => 4200, 'created_at' => now()->subDays(5),
        ]);
        $incorrect = $this->history($lead, $actor, $status);
        $ride = $this->ride($lead, ['cancelled_at' => now()->subDay()]);
        $refund = LeadRefund::create([
            'id' => (string) Str::uuid(), 'lead_followup_id' => $incorrect->id,
            'original_amount' => 3000, 'refund_amount' => 2000, 'status' => 1,
            'refund_reason' => 'Synthetic existing refund', 'refund_date' => now()->subDay(),
        ]);
        $payment = PaymentAuditTrail::create([
            'id' => (string) Str::uuid(), 'lead_followup_id' => $original->id,
            'payment_status' => PaymentAuditTrail::STATUS_APPROVED, 'paid_amount' => 3000,
            'paid_date' => now()->subDays(10), 'payment_method' => 'Bank Transfer', 'created_by' => $actor->id,
        ]);
        $moneyBefore = [$ride->fresh()->getAttributes(), $refund->fresh()->getAttributes(), $payment->fresh()->getAttributes()];
        $profitLoss = app(ProfitLossSummaryService::class);
        $summary = $profitLoss->forFollowup($incorrect->fresh());
        $sales = fn () => (new SalesReportExport(['month' => $payment->paid_date->month, 'year' => $payment->paid_date->year]))
            ->collection()->firstWhere('lead_id', $lead->id);
        $salesBefore = $sales();
        $this->assertNotNull($salesBefore);
        $before = [$original->fresh()->getAttributes(), $incorrect->fresh()->getAttributes()];
        $this->mock(AirpointsIntegrationService::class, function ($client) {
            $client->shouldNotReceive('processCompletedRide');
            $client->shouldNotReceive('checkRideSynced');
        });

        $this->actingAs($actor)->postJson(route('admin.leads.follow-up.store', $lead), [
            'status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Correct historical mistake',
        ])->assertOk()->assertJson(['success' => true]);
        $this->assertSame(LeadFollowup::STATUS_RIDE_COMPLETED, app(LeadStatusTransitionService::class)->displayedBusinessStatus($lead));
        $this->assertSame($before, [$original->fresh()->getAttributes(), $incorrect->fresh()->getAttributes()]);
        $this->assertSame($moneyBefore, [$ride->fresh()->getAttributes(), $refund->fresh()->getAttributes(), $payment->fresh()->getAttributes()]);
        $this->assertSame(3, $lead->leadFollowups()->count());
        $this->assertSame($salesBefore->booking_date, $sales()->booking_date);
        $this->assertSame($salesBefore->paid_date, $sales()->paid_date);
        $salesCancelled = new SalesReportExport([
            'status' => LeadFollowup::STATUS_CANCELLED, 'month' => $payment->paid_date->month, 'year' => $payment->paid_date->year,
        ]);
        $this->assertNull($salesCancelled->collection()->firstWhere('lead_id', $lead->id));

        $completion = $lead->leadFollowups()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
        $financialKeys = array_flip(['cash_received', 'customer_refunded', 'earned_revenue', 'chargeable_revenue',
            'overpayment', 'profit', 'booking_profit', 'vendor_cost']);
        $this->assertSame(array_intersect_key($summary, $financialKeys),
            array_intersect_key($profitLoss->forFollowup($completion), $financialKeys));
        $this->getJson(route('admin.rides.ride-status.details', $ride))->assertOk()
            ->assertJsonPath('status', LeadFollowup::STATUS_RIDE_COMPLETED)
            ->assertJsonPath('has_customer_refund_history', true)
            ->assertJsonPath('refund.id', $refund->id);
        $this->getJson(route('admin.rides.customer-refund.two-step.show', $ride))->assertOk()
            ->assertJsonPath('read_only', true)->assertJsonPath('legacy_values.refund_due', '2000.00');
        $this->postJson(route('admin.rides.customer-refund.two-step.correct-payment', $ride), [
            'transaction_id' => (string) Str::uuid(), 'reason' => 'Synthetic refund correction',
        ])->assertUnprocessable()->assertJsonValidationErrors('refund');
        $this->postJson(route('admin.refunds.mark-done', $refund))->assertStatus(409);

        Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => 1, 'created_by' => $actor->id]);
        $this->history($lead, $actor, LeadFollowup::STATUS_CLOSE_FOLLOW_UP, ['created_at' => now()->addSecond()]);
        $this->assertSame('Ride Completed', app(SkyrackLeadPayloadBuilder::class)->build($lead->fresh())['lead_status']);
        $export = new RideStatusExport(['status' => LeadFollowup::STATUS_RIDE_COMPLETED]);
        $row = $export->collection()->firstWhere('lead_id', $lead->id);
        $this->assertNotNull($row);
        $this->assertSame('Ride Completed', $row->status_text);
        $this->assertEquals(4200, $row->total_amount);
        $this->assertEquals(3000, $row->received_amount);
        $this->assertEquals(1200, $row->balance_amount);
        $this->getJson(route('admin.rides.ride-status.details', $ride))->assertOk()
            ->assertJsonPath('status', LeadFollowup::STATUS_RIDE_COMPLETED);
        $cancelledExport = new RideStatusExport(['status' => LeadFollowup::STATUS_CANCELLED]);
        $this->assertNull($cancelledExport->collection()->firstWhere('lead_id', $lead->id));
    }

    public static function restorationRequests(): array
    {
        return [
            'Super Admin restores Active' => [UserType::SUPER_ADMIN, LeadFollowup::STATUS_ACTIVE],
            'Owner restores Cancelled' => [UserType::OWNER, LeadFollowup::STATUS_CANCELLED],
        ];
    }

    public function test_selection_and_pricing_are_validated_before_completion(): void
    {
        $actor = $this->actor(UserType::SUPER_ADMIN);
        $lead = $this->lead($actor);
        $this->history($lead, $actor, LeadFollowup::STATUS_ACTIVE);
        $ride = $this->ride($lead);
        $cancelled = $this->ride($lead, ['cancelled_at' => now()]);
        $deleted = $this->ride($lead);
        $deleted->delete();
        $other = $this->ride($this->lead($actor));
        $url = route('admin.leads.follow-up.store', $lead);
        $this->actingAs($actor);
        $payload = ['status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Synthetic completion'];

        foreach ([null, '', '   '] as $reason) {
            $this->postJson($url, array_replace($payload, ['notes' => $reason]))
                ->assertUnprocessable()->assertJsonValidationErrors('notes');
        }
        foreach (['bad-id', $cancelled->id, $other->id, $deleted->id] as $id) {
            $this->postJson($url, $payload + ['completion_ride_id' => $id])
                ->assertUnprocessable()->assertJsonValidationErrors('completion_ride_id');
        }
        $this->postJson($url, $payload + ['completion_ride_id' => $ride->id])->assertUnprocessable()
            ->assertJsonPath('message', 'Booking pricing history could not be verified.');
        $this->ride($lead);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('completion_ride_id');
        $this->assertSame(1, $lead->leadFollowups()->count());
    }

    public function test_other_crm_roles_cannot_submit_a_completion_through_follow_up(): void
    {
        $roles = array_merge([UserType::ADMIN, UserType::HR], UserType::SALES_ROLES, UserType::OPERATIONS_ROLES, UserType::ACCOUNTS_ROLES);
        foreach ($roles as $role) {
            $actor = $this->actor($role);
            $lead = $this->lead($actor);
            $this->history($lead, $actor, LeadFollowup::STATUS_ACTIVE, ['total_amount' => 500]);
            $ride = $this->ride($lead);
            $this->actingAs($actor)->postJson(route('admin.leads.follow-up.store', $lead), [
                'status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Forged completion',
                'completion_ride_id' => $ride->id, 'completion_from_followup' => true,
            ])->assertStatus(in_array($role, array_merge(UserType::ACCOUNTS_ROLES, [UserType::HR]), true) ? 403 : 422);
            $this->assertSame(1, $lead->leadFollowups()->count());
        }
    }

    /** @dataProvider airpointsStatus */
    public function test_ride_status_keeps_operations_access_and_avoids_duplicate_airpoints(array $lookup, bool $success): void
    {
        $actor = $this->actor(UserType::OPERATIONS_MANAGER);
        $lead = $this->lead($actor);
        $this->history($lead, $actor, LeadFollowup::STATUS_ACTIVE, ['total_amount' => 500]);
        $ride = $this->ride($lead);
        $this->mock(AirpointsIntegrationService::class, function ($client) use ($ride, $lookup) {
            $client->shouldReceive('checkRideSynced')->once()->with($ride->id)->andReturn($lookup);
            $client->shouldNotReceive('processCompletedRide');
        });

        $url = route('admin.rides.ride-status.update-status', $ride);
        $payload = ['status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'completion_from_followup' => true];
        $this->actingAs($actor)->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('total_amount');
        $response = $this->postJson($url, $payload + ['total_amount' => 500])->assertOk()
            ->assertJsonPath('data.airpoints_sync.success', $success);
        $this->assertSame(!$success, in_array('Airpoints', $response->json('data.completion_warnings'), true));
        $this->postJson($url, $payload + ['total_amount' => 500])->assertStatus(409);
    }

    public static function airpointsStatus(): array
    {
        return [
            'existing credit' => [['success' => true, 'synced' => true], true],
            'lookup unavailable' => [['success' => false, 'synced' => false], false],
        ];
    }

    public function test_completion_generates_an_invoice_once_and_preserves_existing_invoice(): void
    {
        $actor = $this->actor(UserType::SUPER_ADMIN);
        $this->actingAs($actor);
        $this->mock(AirpointsIntegrationService::class, function ($client) {
            $client->shouldReceive('checkRideSynced')->twice()->andReturn(['success' => true, 'synced' => true]);
        });
        foreach ([false, true] as $hasInvoice) {
            $lead = $this->lead($actor);
            $this->history($lead, $actor, LeadFollowup::STATUS_ACTIVE, ['total_amount' => 500]);
            $this->ride($lead);
            $voucher = Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => 1, 'created_by' => $actor->id]);
            $before = null;
            if ($hasInvoice) {
                $invoice = Invoice::create(['id' => (string) Str::uuid(), 'invoice_id' => Invoice::nextInvoiceNumber(),
                    'voucher_id' => $voucher->id, 'status' => 2]);
                $before = $invoice->fresh()->getAttributes();
            }
            $url = route('admin.leads.follow-up.store', $lead);
            $payload = ['status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Synthetic invoice completion'];
            $saved = $this->postJson($url, $payload)->assertOk();
            $invoice = Invoice::where('voucher_id', $voucher->id)->sole();
            $saved->assertJsonPath('data.invoice.invoice_id', $invoice->invoice_id);
            if ($before !== null) {
                $this->assertSame($before, $invoice->getAttributes());
            }
            $this->postJson($url, $payload)->assertUnprocessable();
            $this->assertSame(1, Invoice::where('voucher_id', $voucher->id)->count());
        }
    }

    public function test_restoration_appends_after_a_same_second_status_with_a_high_uuid(): void
    {
        $actor = $this->actor(UserType::SUPER_ADMIN);
        $lead = $this->lead($actor);
        $this->history($lead, $actor, LeadFollowup::STATUS_RIDE_COMPLETED, ['total_amount' => 500]);
        $this->travelTo(now()->startOfSecond());
        $this->history($lead, $actor, LeadFollowup::STATUS_CANCELLED, [
            'id' => 'ffffffff-ffff-4fff-bfff-ffffffffffff', 'created_at' => now(),
        ]);
        $request = ['status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Synthetic same-second correction'];
        $url = route('admin.leads.follow-up.store', $lead);
        $this->actingAs($actor)->postJson($url, $request)->assertOk();
        $this->assertSame(LeadFollowup::STATUS_RIDE_COMPLETED, app(LeadStatusTransitionService::class)->displayedBusinessStatus($lead));
        $this->postJson($url, $request)->assertUnprocessable();
        $this->assertSame(2, $lead->leadFollowups()->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)->count());
    }


public function test_super_admin_can_save_active_after_completed_without_changing_historical_completion(): void
{
    $admin = $this->actor(UserType::SUPER_ADMIN);
    $lead = $this->lead($admin);

    $completed = $this->history(
        $lead,
        $admin,
        LeadFollowup::STATUS_RIDE_COMPLETED,
        [
            'total_amount' => 4200,
            'created_at' => now()->subDay(),
        ]
    );

    $before = $completed->fresh()->getAttributes();

    $this->actingAs($admin);

    $url = route('admin.leads.follow-up.store', $lead);

    // Missing correction reason must be rejected.
    $this->postJson($url, [
        'status' => LeadFollowup::STATUS_ACTIVE,
        'notes' => '',
        'pricing_action' => 'preserve',
    ])->assertUnprocessable();

    $this->assertSame(
        1,
        $lead->leadFollowups()->count()
    );

    // Super Admin may correct the latest business status.
    $this->postJson($url, [
        'status' => LeadFollowup::STATUS_ACTIVE,
        'notes' => 'Super Admin corrected historical booking status',
        'pricing_action' => 'preserve',
    ])->assertOk();

    $this->assertSame(
        LeadFollowup::STATUS_ACTIVE,
        app(LeadStatusTransitionService::class)
            ->displayedBusinessStatus($lead)
    );

    // Existing completion history must be preserved.
    $this->assertSame(
        $before,
        $completed->fresh()->getAttributes()
    );

    $this->assertSame(
        1,
        $lead->leadFollowups()
            ->where(
                'status',
                LeadFollowup::STATUS_RIDE_COMPLETED
            )
            ->count()
    );

    // Status correction must not create a payment.
    $this->assertSame(
        0,
        PaymentAuditTrail::whereIn(
            'lead_followup_id',
            $lead->leadFollowups()->pluck('id')
        )->count()
    );

    // Automatic inbound reactivation remains blocked.
    $this->assertTrue(
        app(LeadStatusTransitionService::class)
            ->isTerminalForInbound($lead)
    );
}

    public function test_sales_claim_of_unassigned_completed_lead_preserves_business_status(): void
    {
        $sales = $this->actor(UserType::SALES_EXECUTIVE);
        $lead = $this->lead($sales);
        $lead->forceFill(['representative_user_id' => null])->saveQuietly();
        $this->history($lead, $sales, LeadFollowup::STATUS_RIDE_COMPLETED, ['total_amount' => 500]);
        $this->actingAs($sales);
        app(LeadTransferService::class)->claimUnassigned($lead, $sales);
        $status = app(LeadStatusTransitionService::class);
        $this->assertSame($sales->id, $lead->fresh()->representative_user_id);
        $this->assertSame(LeadFollowup::STATUS_SALES_FOLLOW_UP, $status->latestActivityStatus($lead));
        $this->assertSame(LeadFollowup::STATUS_RIDE_COMPLETED, $status->displayedBusinessStatus($lead));
        $this->assertTrue($status->isTerminalForInbound($lead));
    }

    public function test_restoration_preserves_cancelled_booking_settlement_and_vendor_records(): void
    {
        $actor = $this->actor(UserType::SUPER_ADMIN);
        $lead = $this->lead($actor);
        $this->history($lead, $actor, LeadFollowup::STATUS_RIDE_COMPLETED, [
            'total_amount' => 500, 'created_at' => now()->subDays(2),
        ]);
        $cancelled = $this->history($lead, $actor, LeadFollowup::STATUS_CANCELLED, ['total_amount' => 500]);
        $ride = $this->ride($lead, ['cancelled_at' => now()->subDay()]);
        $payment = PaymentAuditTrail::create([
            'id' => Str::uuid(), 'lead_followup_id' => $cancelled->id, 'payment_status' => PaymentAuditTrail::STATUS_APPROVED,
            'paid_amount' => 500, 'paid_date' => now()->subDays(5), 'payment_method' => 'Bank Transfer', 'created_by' => $actor->id,
        ]);
        $refund = LeadRefund::create([
            'id' => Str::uuid(), 'lead_followup_id' => $cancelled->id, 'original_amount' => 500, 'refund_amount' => 400,
            'refund_reason' => 'Synthetic cancellation', 'status' => 1,
        ]);
        $settlement = CustomerRefundSettlement::create([
            'id' => Str::uuid(), 'lead_id' => $lead->id, 'lead_followup_id' => $cancelled->id, 'lead_refund_id' => $refund->id,
            'approved_paid' => 500, 'cancellation_amount' => 100, 'refund_due' => 400, 'reason' => 'Synthetic cancellation',
            'assessed_by' => $actor->id, 'assessed_at' => now()->subDay(),
        ]);
        $transaction = CustomerRefundTransaction::create([
            'id' => Str::uuid(), 'request_id' => Str::uuid(), 'settlement_id' => $settlement->id, 'amount' => 100,
            'refund_type' => 'Bank Transfer', 'refund_date' => now()->subDay(), 'refund_proof' => 'synthetic-proof.pdf',
            'remarks' => 'Synthetic partial payment', 'created_by' => $actor->id,
        ]);
        $voucher = Voucher::create(['id' => Str::uuid(), 'lead_id' => $lead->id, 'status' => 1, 'created_by' => $actor->id]);
        $invoice = Invoice::create([
            'id' => Str::uuid(), 'voucher_id' => $voucher->id, 'invoice_id' => Invoice::nextInvoiceNumber(), 'status' => 2,
        ]);
        $vendor = Vendor::where('email', 'invoice-vendor@wave1.invalid')->sole();
        $vendorBooking = LeadVendorPayment::forceCreate([
            'id' => Str::uuid(), 'lead_id' => $lead->id, 'voucher_id' => $voucher->id, 'vendor_id' => $vendor->id,
            'total_service_amount' => 500, 'total_vendor_service_amount' => 200,
            'payment_status' => 1,
        ]);
        $vendorPayment = VendorPayment::create([
            'lead_vendor_payment_id' => $vendorBooking->id, 'payment_method' => 'Bank Transfer',
            'paid_amount' => 200, 'paid_date' => now()->subDays(4), 'status' => 1,
        ]);
        $vendorRefund = VendorRefund::create([
            'lead_id' => $lead->id, 'lead_vendor_payment_id' => $vendorBooking->id, 'vendor_id' => $vendor->id,
            'ride_id' => $ride->id, 'refund_amount' => 20, 'refund_type' => 'Bank Transfer',
            'refund_reason' => 'Synthetic partial vendor refund', 'status' => VendorRefund::STATUS_PENDING,
            'refund_date' => now()->subDay(), 'created_by' => $actor->id,
        ]);
        $records = [$ride, $payment, $refund, $settlement, $transaction, $voucher, $invoice, $vendorBooking, $vendorPayment, $vendorRefund];
        $snapshot = fn () => array_map(fn ($row) => $row->fresh()->getAttributes(), $records);
        $before = $snapshot();
        $this->actingAs($actor);
        $detailsUrl = route('admin.rides.ride-status.details', $ride);
        $beforeDetails = $this->getJson($detailsUrl)->assertOk()->json();

        $this->postJson(route('admin.leads.follow-up.store', $lead), [
            'status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Restore historical status',
        ])->assertOk();
        $this->assertSame($before, $snapshot());
        $details = $this->getJson($detailsUrl)->assertOk()->assertJsonPath('status', LeadFollowup::STATUS_RIDE_COMPLETED)->json();
        foreach (['total_amount', 'received_amount', 'balance_amount', 'vendor_refunds', 'refund'] as $key) {
            $this->assertSame($beforeDetails[$key], $details[$key], $key);
        }
        $this->getJson(route('admin.rides.customer-refund.two-step.show', $ride))->assertOk()
            ->assertJsonPath('read_only', true)->assertJsonPath('settlement.remaining', '300.00')
            ->assertJsonPath('settlement.transactions.0.id', (string) $transaction->id);
        $this->postJson(route('admin.rides.customer-refund.two-step.correct-payment', $ride), [
            'transaction_id' => (string) $transaction->id, 'reason' => 'Synthetic correction request',
        ])->assertUnprocessable();
        $this->assertSame($before, $snapshot());
    }

    public function test_segment_reassigned_after_selection_cannot_complete_another_lead(): void
    {
        $actor = $this->actor(UserType::SUPER_ADMIN);
        $requested = $this->lead($actor);
        $other = $this->lead($actor);
        $ride = $this->ride($requested);
        foreach ([$requested, $other] as $lead) {
            $this->history($lead, $actor, LeadFollowup::STATUS_ACTIVE, ['total_amount' => 500]);
        }
        $moved = false;
        DB::listen(function ($query) use ($ride, $other, &$moved) {
            if (!$moved && str_contains($query->sql, 'from "lead_rides" where "lead_id" =')) {
                $moved = true;
                DB::table('lead_rides')->where('id', $ride->id)->update(['lead_id' => $other->id]);
            }
        });

        $url = route('admin.leads.follow-up.store', $requested);
        $this->actingAs($actor)->postJson($url, [
            'status' => LeadFollowup::STATUS_RIDE_COMPLETED, 'notes' => 'Synthetic completion',
            'completion_ride_id' => $ride->id,
        ])->assertStatus(409);
        $this->assertTrue($moved);
        $this->assertSame(1, $requested->leadFollowups()->count());
        $this->assertSame(1, $other->leadFollowups()->count());
    }
}
