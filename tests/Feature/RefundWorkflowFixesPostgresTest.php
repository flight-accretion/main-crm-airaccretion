<?php

namespace Tests\Feature;

use App\Models\{CustomerRefundTransaction, Lead, LeadFollowup, LeadRefund, LeadRide, LeadVendorPayment, OperationCase, PaymentAuditTrail, User, UserType, Vendor, VendorPayment, VendorRefund, Voucher};
use App\Services\Accounts\AccountsHomeService;
use App\Services\AirpointsIntegrationService;
use App\Services\Operations\RefundSummaryService;
use App\Services\Reports\ProfitLossSummaryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Http, Mail, Notification, Queue, Storage};
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Customer and vendor refund workflow: approval gates, proof rules, shared
 * case closing, deep links and edit access. Every test rolls back.
 */
class RefundWorkflowFixesPostgresTest extends IsolatedWave2PostgresTestCase
{
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::fake();
        Storage::fake('public');
        $this->mock(AirpointsIntegrationService::class);
        // Rolled back with the test; the persistent QA database keeps it pending.
        $path = database_path('migrations/2026_11_21_120000_create_customer_payment_reversals.php');
        if (is_file($path)) {
            (require $path)->up();
        }
        $this->as(UserType::ACCOUNTS_MANAGER);
    }

    private function as(string $role): self
    {
        if (!isset($this->users[$role])) {
            $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);
            $this->users[$role] = User::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Refund '.$role,
                'email' => 'refund-'.Str::random(10).'@wave1.invalid', 'password' => bcrypt('synthetic-only'),
                'status' => 1, 'user_type_id' => $type->id]);
        }

        return $this->actingAs($this->users[$role]);
    }

    /** Cancelled booking with approved cash, one dated ride and a voucher. */
    private function booking(float $total = 50000, float $approved = 50000, int $status = LeadFollowup::STATUS_CANCELLED): object
    {
        $base = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $lead = $base->replicate();
        $lead->forceFill(['id' => (string) Str::uuid(), 'extra_service_quote' => null])->saveQuietly();
        $followup = LeadFollowup::where('lead_id', $base->id)->firstOrFail()->replicate();
        $followup->forceFill(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => $status,
            'total_amount' => $total, 'service_amount' => $total, 'discount_amount' => 0, 'pricing_revision' => true,
            'received_amount' => $approved, 'file' => null,
            'created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->saveQuietly();
        (new PaymentAuditTrail())->forceFill(['id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id,
            'paid_amount' => $approved, 'payment_status' => PaymentAuditTrail::STATUS_APPROVED, 'paid_date' => now(),
            'payment_method' => 'Bank Transfer', 'created_by' => auth()->id()])->saveQuietly();
        $ride = LeadRide::withoutEvents(fn () => LeadRide::forceCreate(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'from_place' => 'Mumbai', 'to_place' => 'Pune', 'from_date' => now()->addDays(20), 'to_date' => now()->addDays(20)->addHours(2),
            'is_tba' => false]));
        $voucher = Voucher::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'operation_team_user_id' => auth()->id(), 'status' => 1]);

        return (object) ['lead' => $lead, 'followup' => $followup, 'ride' => $ride, 'voucher' => $voucher];
    }

    private function legacyRefund(object $booking, array $attributes = []): LeadRefund
    {
        return LeadRefund::forceCreate($attributes + ['id' => (string) Str::uuid(), 'lead_followup_id' => $booking->followup->id,
            'original_amount' => 50000, 'refund_amount' => 40000, 'refund_reason' => 'Weather', 'refund_type' => 'Bank Transfer',
            'refund_date' => now()->toDateString(), 'refund_proof' => 'refunds/legacy.pdf', 'status' => 1, 'approval_status' => 'pending']);
    }

    private function vendorPayment(object $booking, float $cost = 30000, float $paid = 30000): LeadVendorPayment
    {
        $vendor = Vendor::firstOrFail();
        $payment = LeadVendorPayment::forceCreate(['id' => (string) Str::uuid(), 'lead_id' => $booking->lead->id,
            'voucher_id' => $booking->voucher->id, 'vendor_id' => $vendor->id, 'total_service_amount' => $cost,
            'total_vendor_service_amount' => $cost, 'payment_status' => 1]);
        VendorPayment::forceCreate(['id' => (string) Str::uuid(), 'lead_vendor_payment_id' => $payment->id,
            'payment_method' => 'Bank Transfer', 'paid_amount' => $paid, 'paid_date' => now()->toDateString(), 'status' => 1]);

        return $payment;
    }

    private function proof(string $name = 'proof.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 10, 'application/pdf');
    }

    private function assess(object $booking, float $charge = 10000, string $reason = 'Customer cancelled')
    {
        return $this->postJson(route('admin.rides.customer-refund.two-step.assessment', $booking->ride->id),
            ['cancellation_amount' => $charge, 'reason' => $reason]);
    }

    private function pay(object $booking, float $amount, ?string $requestId = null)
    {
        return $this->post(route('admin.rides.customer-refund.two-step.payment', $booking->ride->id),
            ['amount' => $amount, 'refund_type' => 'Bank Transfer', 'refund_date' => now()->toDateString(),
                'refund_proof' => $this->proof(), 'request_id' => $requestId ?: (string) Str::uuid()], ['Accept' => 'application/json']);
    }

    private function saveVendor(object $booking, LeadVendorPayment $payment, string $stage, array $data = [])
    {
        return $this->post(route('admin.rides.ride-status.save-vendor-refund', $booking->ride->id), $data + [
            'stage' => $stage, 'lead_vendor_payment_id' => $payment->id, 'cancellation_amount' => 10000,
            'refund_amount' => 0, 'refund_reason' => 'Vendor cancelled'], ['Accept' => 'application/json']);
    }

    private function receipt(object $booking, LeadVendorPayment $payment, float $amount)
    {
        return $this->saveVendor($booking, $payment, 'refund', ['refund_amount' => $amount, 'refund_type' => 'Bank Transfer',
            'refund_date' => now()->toDateString(), 'refund_proof' => $this->proof()]);
    }

    private function decide(LeadRefund $refund, string $decision = 'approve')
    {
        return $this->postJson(route('admin.refunds.approval', $refund->id), ['decision' => $decision, 'note' => 'Reviewed']);
    }

    private function decideVendor(LeadVendorPayment $payment, string $decision = 'approve')
    {
        return $this->postJson(route('admin.refunds.vendor-approval', $payment->id), ['decision' => $decision, 'note' => 'Reviewed']);
    }

    private function vendorDetails(object $booking, LeadVendorPayment $payment): array
    {
        $response = $this->getJson(route('admin.rides.ride-status.details', $booking->ride->id))->assertOk();
        $rows = $response->json('vendor_refunds') ?? $response->json('data.vendor_refunds');

        return collect($rows)->firstWhere('id', $payment->id);
    }

    /** One queue row's HTML, or null when the refund is not listed. */
    private function queueRow(string $url, string $needle): ?string
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$this->get($url)->assertOk()->getContent());
        foreach ((new \DOMXPath($dom))->query('//table[contains(@class,"refund-list-table")]//tbody/tr') as $row) {
            $html = $dom->saveHTML($row);
            if (str_contains($html, $needle)) {
                return html_entity_decode($html);
            }
        }

        return null;
    }

    public function test_two_step_refund_needs_approval_and_is_paid_once_from_the_exact_ride(): void
    {
        $booking = $this->booking();
        $this->assess($booking)->assertOk()->assertJsonPath('approval.status', 'pending');
        $refund = LeadRefund::where('lead_followup_id', $booking->followup->id)->sole();

        // Queue: no legacy tick, a link to this booking's customer refund step.
        $row = $this->queueRow(route('admin.refunds.index'), $refund->id);
        $this->assertNotNull($row);
        $this->assertStringContainsString('Review in Ride Status', $row);
        $this->assertStringNotContainsString('mark-done-btn', $row);
        $this->assertStringNotContainsString('Process in Ride Status', $row);
        preg_match('/href="([^"]*refund_panel=customer[^"]*)"/', $row, $link);
        $this->assertStringContainsString('lead_id='.$booking->lead->id, $link[1]);
        $page = $this->get($link[1])->assertOk()->getContent();
        preg_match_all('/data-ride-card="([^"]+)"/', $page, $cards);
        $this->assertSame([$booking->ride->id], $cards[1]);

        $this->pay($booking, 40000)->assertStatus(422)->assertJsonValidationErrors('refund');
        $this->decide($refund, 'reject')->assertOk();
        $this->pay($booking, 40000)->assertStatus(422)->assertJsonValidationErrors('refund');
        $this->assertSame(0, CustomerRefundTransaction::count());

        // A changed assessment is a new decision; an unchanged save is not.
        $this->assess($booking, 12000)->assertOk()->assertJsonPath('approval.status', 'pending');
        $this->decide($refund)->assertOk();
        $this->assess($booking, 12000)->assertOk()->assertJsonPath('approval.status', 'approved');
        $this->assertStringContainsString('Record Refund Payment', $this->queueRow(route('admin.refunds.index'), $refund->id));

        $id = (string) Str::uuid();
        $this->pay($booking, 20000)->assertStatus(422);
        $this->pay($booking, 38000, $id)->assertOk();
        $this->pay($booking, 38000, $id)->assertOk()->assertJsonPath('duplicate', true);
        $this->pay($booking, 38000)->assertStatus(422);
        $this->assertSame(1, CustomerRefundTransaction::count());
        $this->assertSame(2, (int) $refund->fresh()->status);

        // The legacy form and tick stay closed for a two-step refund.
        $this->postJson(route('admin.refunds.mark-done', $refund->id))->assertStatus(409);
        $this->getJson(route('admin.refunds.show', $booking->followup->id).'?refund_id='.$refund->id)->assertOk()
            ->assertJsonPath('is_two_step', true)->assertJson(fn ($json) => $json->whereType('edit_lock', 'string')->etc());
    }

    public function test_legacy_refund_needs_decision_and_proof_and_a_material_change_resets_approval(): void
    {
        $booking = $this->booking();
        $refund = $this->legacyRefund($booking, ['refund_proof' => null]);
        $done = fn () => $this->postJson(route('admin.refunds.mark-done', $refund->id));
        $save = fn (array $data) => $this->postJson(route('admin.refunds.store'), $data + ['followup_id' => $booking->followup->id,
            'refund_id' => $refund->id, 'original_amount' => 50000, 'refund_amount' => 40000, 'refund_reason' => 'Weather',
            'refund_type' => 'UPI Payment', 'refund_date' => now()->toDateString()]);

        $done()->assertStatus(422);
        $this->decide($refund, 'reject')->assertOk();
        $done()->assertStatus(422);
        $this->decide($refund)->assertOk();

        // Approved but no proof: the row says so and offers no active tick.
        $row = $this->queueRow(route('admin.refunds.index'), $refund->id);
        $this->assertStringContainsString('proof required before marking done', $row);
        $this->assertStringNotContainsString('mark-done-btn', $row);
        $done()->assertStatus(422)->assertJsonPath('message', 'Refund proof required before marking done.');

        $save([])->assertOk();
        $this->assertSame('approved', $refund->fresh()->approval_status, 'payment details only');
        $save(['refund_amount' => 35000])->assertOk();
        $this->assertSame('pending', $refund->fresh()->approval_status);
        $this->decide($refund)->assertOk();
        $refund->fresh()->update(['refund_proof' => 'refunds/legacy.pdf']);
        $this->assertStringContainsString('mark-done-btn', $this->queueRow(route('admin.refunds.index'), $refund->id));

        // A later Sales follow-up is activity only.
        $later = $booking->followup->replicate();
        $later->forceFill(['id' => (string) Str::uuid(), 'status' => 10, 'received_amount' => null, 'pricing_revision' => null, 'total_amount' => 0,
            'created_at' => now(), 'updated_at' => now()])->saveQuietly();
        $done()->assertOk();
        $this->assertSame(2, (int) $refund->fresh()->status);
        $save(['refund_amount' => 1])->assertStatus(409);
        $this->deleteJson(route('admin.refunds.delete-proof', $refund->id), ['remarks' => 'x'])->assertStatus(409);
        $this->assertSame('refunds/legacy.pdf', $refund->fresh()->refund_proof);
    }

    public function test_zero_refund_needs_no_proof_and_completed_ride_needs_an_explicit_approval(): void
    {
        $zero = $this->booking();
        $refund = $this->legacyRefund($zero, ['refund_amount' => 0, 'refund_proof' => null, 'approval_status' => 'approved']);
        $this->postJson(route('admin.refunds.mark-done', $refund->id))->assertOk();

        $ridden = $this->booking();
        $open = $this->legacyRefund($ridden, ['approval_status' => null]);
        $completed = $ridden->followup->replicate();
        $completed->forceFill(['id' => (string) Str::uuid(), 'status' => LeadFollowup::STATUS_RIDE_COMPLETED,
            'received_amount' => null, 'created_at' => now(), 'updated_at' => now()])->saveQuietly();
        $this->postJson(route('admin.refunds.mark-done', $open->id))->assertStatus(409);
        $this->decide($open)->assertOk();
        $this->postJson(route('admin.refunds.mark-done', $open->id))->assertOk();
    }

    public function test_exceptional_excess_refund_is_saved_and_completed_within_the_approved_excess(): void
    {
        $booking = $this->booking(50000, 56000, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED);
        $refund = $this->legacyRefund($booking, ['original_amount' => 56000, 'refund_amount' => 6000,
            'refund_type' => null, 'refund_date' => null, 'refund_proof' => null]);
        $save = fn (float $amount) => $this->post(route('admin.refunds.store'), ['followup_id' => $booking->followup->id,
            'refund_id' => $refund->id, 'original_amount' => 56000, 'refund_amount' => $amount, 'refund_reason' => 'Weather',
            'refund_type' => 'Bank Transfer', 'refund_date' => now()->toDateString(), 'refund_proof' => $this->proof()],
            ['Accept' => 'application/json']);

        $this->getJson(route('admin.refunds.show', $booking->followup->id).'?refund_id='.$refund->id)->assertOk()
            ->assertJsonPath('is_exceptional', true)->assertJsonPath('edit_lock', null);
        $save(6000.01)->assertStatus(422);
        $save(6000)->assertOk();
        $this->postJson(route('admin.refunds.mark-done', $refund->id))->assertStatus(422);
        $this->decide($refund)->assertOk();
        $this->postJson(route('admin.refunds.mark-done', $refund->id))->assertOk();
        $this->assertSame(2, (int) $refund->fresh()->status);
        $this->assertSame(LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, (int) $booking->followup->fresh()->status, 'not cancelled');
    }

    public function test_vendor_cancellation_reopens_with_saved_state_and_receipts_complete_only_by_mark_done(): void
    {
        $booking = $this->booking();
        $payment = $this->vendorPayment($booking);
        $this->as(UserType::OPERATIONS_EXECUTIVE);
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();

        $saved = $this->vendorDetails($booking, $payment);
        $this->assertTrue($saved['assessment_exists']);
        $this->assertTrue($saved['can_edit_cancellation']);
        $this->assertSame('Vendor cancelled', $saved['assessment_reason']);
        $this->assertSame('pending', $saved['approval_status']);
        $this->assertEquals(10000, $saved['cancellation_amount']);

        $queue = route('admin.operations.vendor-refunds.index', ['vendor_payment' => $payment->id]);
        $row = $this->queueRow($queue, $payment->id);
        $this->assertStringContainsString('Record Vendor Refund Receipt', $row);
        $this->assertStringContainsString('vendor_payment='.$payment->id, $row);
        $this->assertStringNotContainsString('mark-vendor-refund-done-btn', $row);

        $this->as(UserType::ACCOUNTS_EXECUTIVE);
        $this->receipt($booking, $payment, 5000)->assertOk();
        $this->receipt($booking, $payment, 15000.01)->assertStatus(422);
        $locked = $this->vendorDetails($booking, $payment);
        $this->assertFalse($locked['can_edit_cancellation']);
        $this->assertNotEmpty($locked['cancellation_lock_reason']);
        $this->assertTrue($locked['has_open_receipt']);
        $this->saveVendor($booking, $payment, 'cancellation', ['cancellation_amount' => 9000])->assertStatus(422);

        $this->receipt($booking, $payment, 15000)->assertOk();
        $done = fn () => $this->postJson(route('admin.operations.vendor-refunds.mark-done', $payment->id));
        $this->as(UserType::ACCOUNTS_MANAGER);
        $done()->assertStatus(422);
        $this->decideVendor($payment, 'reject')->assertOk();
        $done()->assertStatus(422);
        $this->assertSame(0, VendorRefund::where('lead_vendor_payment_id', $payment->id)->where('status', 2)->count(), 'no auto completion');
        $this->decideVendor($payment)->assertOk();
        $this->assertStringContainsString('mark-vendor-refund-done-btn', $this->queueRow($queue, $payment->id));
        $done()->assertOk();
        $done()->assertStatus(404);

        // Completed receipts and their proof files are immutable.
        $before = VendorRefund::where('lead_vendor_payment_id', $payment->id)->orderBy('id')->get()->map->getAttributes()->all();
        $this->post(route('admin.operations.vendor-refunds.update', $payment->id), ['refund_type' => 'Cash', 'refund_date' => now()->toDateString(),
            'refund_reason' => 'Changed', 'refund_proof' => $this->proof('new.pdf')], ['Accept' => 'application/json'])->assertStatus(409);
        $this->receipt($booking, $payment, 1)->assertStatus(422);
        $this->saveVendor($booking, $payment, 'legacy')->assertStatus(422);
        $this->assertEquals($before, VendorRefund::where('lead_vendor_payment_id', $payment->id)->orderBy('id')->get()->map->getAttributes()->all());
        foreach (array_filter(array_column($before, 'refund_proof')) as $file) {
            Storage::disk('public')->assertExists($file);
        }
        $this->getJson(route('admin.operations.vendor-refunds.show', $payment->id))->assertOk()
            ->assertJson(fn ($json) => $json->whereType('data.edit_lock', 'string')->etc());
    }

    public function test_vendor_reassessment_resets_approval_and_open_receipt_edit_keeps_the_old_proof(): void
    {
        $booking = $this->booking();
        $payment = $this->vendorPayment($booking);
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
        $this->decideVendor($payment)->assertOk();
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
        $this->assertSame('approved', $this->vendorDetails($booking, $payment)['approval_status']);

        // A later Close follow-up does not un-cancel the booking.
        $later = $booking->followup->replicate();
        $later->forceFill(['id' => (string) Str::uuid(), 'status' => 11, 'received_amount' => null, 'pricing_revision' => null,
            'total_amount' => 0, 'created_at' => now(), 'updated_at' => now()])->saveQuietly();
        $this->saveVendor($booking, $payment, 'cancellation', ['cancellation_amount' => 12000])->assertOk();
        $this->assertSame('pending', $this->vendorDetails($booking, $payment)['approval_status']);

        $this->receipt($booking, $payment, 18000)->assertOk();
        $receipt = VendorRefund::where('lead_vendor_payment_id', $payment->id)->where('refund_amount', '>', 0)->sole();
        $old = $receipt->refund_proof;
        $this->post(route('admin.operations.vendor-refunds.update', $payment->id), ['refund_type' => 'Cash', 'refund_date' => now()->toDateString(),
            'refund_reason' => 'Corrected method', 'refund_proof' => $this->proof('clear.pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotSame($old, $receipt->fresh()->refund_proof);
        $this->assertEquals(18000, $receipt->fresh()->refund_amount);
        Storage::disk('public')->assertExists($old);
        Storage::disk('public')->assertExists($receipt->fresh()->refund_proof);
    }

    public function test_vendor_approval_covers_the_assessment_and_every_receipt_against_it(): void
    {
        $booking = $this->booking();
        $payment = $this->vendorPayment($booking);
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
        $this->decideVendor($payment)->assertOk();
        $decided = VendorRefund::where('lead_vendor_payment_id', $payment->id)->sole();

        $done = fn (LeadVendorPayment $payment) => $this->postJson(route('admin.operations.vendor-refunds.mark-done', $payment->id));
        $this->as(UserType::OPERATIONS_EXECUTIVE);
        $this->receipt($booking, $payment, 5000)->assertOk();
        $this->assertSame('approved', $this->vendorDetails($booking, $payment)['approval_status']);
        $done($payment)->assertStatus(422);
        $this->receipt($booking, $payment, 15000)->assertOk();
        $receipts = VendorRefund::where('lead_vendor_payment_id', $payment->id)->where('refund_amount', '>', 0)->get();
        $this->assertCount(2, $receipts);
        foreach ($receipts as $receipt) {
            $this->assertSame('approved', $receipt->approval_status);
            $this->assertSame((string) $decided->approval_decided_by, (string) $receipt->approval_decided_by);
            $this->assertNotSame(VendorRefund::STATUS_COMPLETED, (int) $receipt->status, 'Mark Done stays manual');
        }
        $done($payment)->assertOk();

        // A rejected assessment stays rejected after a receipt.
        $booking = $this->booking();
        $payment = $this->vendorPayment($booking);
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
        $this->decideVendor($payment, 'reject')->assertOk();
        $this->receipt($booking, $payment, 20000)->assertOk();
        $this->assertSame('rejected', $this->vendorDetails($booking, $payment)['approval_status']);
        $done($payment)->assertStatus(422);
    }

    public function test_vendor_queue_reason_change_on_the_assessment_needs_a_new_decision(): void
    {
        $booking = $this->booking();
        $payment = $this->vendorPayment($booking);
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
        $this->decideVendor($payment)->assertOk();
        $save = fn (string $reason) => $this->postJson(route('admin.operations.vendor-refunds.update', $payment->id), ['refund_reason' => $reason])->assertOk();
        $save('Vendor cancelled');
        $this->assertSame('approved', $this->vendorDetails($booking, $payment)['approval_status']);
        $save('Different reason');
        $this->assertSame('pending', $this->vendorDetails($booking, $payment)['approval_status']);
    }

    private function completeRide(object $booking): void
    {
        $completed = $booking->followup->replicate();
        $completed->forceFill(['id' => (string) Str::uuid(), 'status' => LeadFollowup::STATUS_RIDE_COMPLETED,
            'received_amount' => null, 'created_at' => now(), 'updated_at' => now()])->saveQuietly();
    }

    public function test_approved_two_step_refund_is_payable_after_ride_completion_and_notifies_once(): void
    {
        $sent = [];
        $sender = $this->partialMock(\App\Http\Controllers\RideController::class);
        $sender->shouldReceive('sendRefundEmail')->andReturnUsing(function ($request, $rideId, $transactionId) use (&$sent) {
            // The test application replays terminating callbacks on each later request.
            $sent[$transactionId] = $rideId;

            return response()->json(['success' => true]);
        });
        $booking = $this->booking();
        $this->assess($booking)->assertOk();
        $refund = LeadRefund::where('lead_followup_id', $booking->followup->id)->sole();
        $this->completeRide($booking);
        $show = fn () => $this->getJson(route('admin.rides.customer-refund.two-step.show', $booking->ride->id))->assertOk()
            ->assertJsonPath('read_only', true);
        $row = fn () => $this->queueRow(route('admin.refunds.index'), $refund->id);

        foreach (['pending', 'rejected', null] as $undecided) {
            DB::table('lead_refunds')->where('id', $refund->id)->update(['approval_status' => $undecided]);
            $this->assertNotEmpty($show()->json('approval.payment_block'));
            $this->pay($booking, 40000)->assertStatus(422)->assertJsonValidationErrors('refund');
        }
        $this->assertStringContainsString('View in Ride Status', $row());
        $this->assertStringContainsString('refund-approval-btn', $row());
        $this->decide($refund)->assertOk();
        $this->assertNull($show()->json('approval.payment_block'));
        $this->assertStringContainsString('Record Refund Payment', $row());

        // Assessment, amount and permission rules are unchanged.
        $this->assess($booking, 9000)->assertStatus(422);
        $this->pay($booking, 39999)->assertStatus(422);
        $this->as(UserType::SALES_MANAGER)->pay($booking, 40000)->assertForbidden();
        $this->as(UserType::ACCOUNTS_EXECUTIVE);
        $followups = LeadFollowup::where('lead_id', $booking->lead->id)->orderBy('id')->pluck('status', 'id')->all();
        $id = (string) Str::uuid();
        $this->pay($booking, 40000, $id)->assertOk()->assertJsonPath('settlement.remaining', '0.00');
        $this->pay($booking, 40000, $id)->assertOk()->assertJsonPath('duplicate', true);
        $this->pay($booking, 40000)->assertStatus(422);
        $this->assertSame([CustomerRefundTransaction::sole()->id => $booking->ride->id], $sent, 'one customer notification, for the paid transaction');
        $this->assertSame($followups, LeadFollowup::where('lead_id', $booking->lead->id)->orderBy('id')->pluck('status', 'id')->all());
        $this->assertSame(0, OperationCase::where('lead_id', $booking->lead->id)->where('type', OperationCase::TYPE_REFUND)->whereNull('completed_at')->count());
    }

    public function test_approved_legacy_refund_can_receive_proof_and_complete_after_ride_completion(): void
    {
        $booking = $this->booking();
        $refund = $this->legacyRefund($booking, ['refund_type' => null, 'refund_date' => null, 'refund_proof' => null]);
        $this->completeRide($booking);
        $save = fn (array $data = []) => $this->post(route('admin.refunds.store'), $data + ['followup_id' => $booking->followup->id,
            'refund_id' => $refund->id, 'original_amount' => 50000, 'refund_amount' => 40000, 'refund_reason' => 'Weather',
            'refund_type' => 'Bank Transfer', 'refund_date' => now()->toDateString(), 'refund_proof' => $this->proof()], ['Accept' => 'application/json']);
        $show = fn () => $this->getJson(route('admin.refunds.show', $booking->followup->id).'?refund_id='.$refund->id)->assertOk();
        $done = fn () => $this->postJson(route('admin.refunds.mark-done', $refund->id));

        $save()->assertStatus(409);
        $this->assertNotEmpty($show()->json('edit_lock'));
        $this->decide($refund, 'reject')->assertOk();
        $save()->assertStatus(409);
        $this->decide($refund)->assertOk();
        $done()->assertStatus(422);
        $this->assertNull($show()->json('edit_lock'));
        $this->assertNotEmpty($show()->json('amount_lock'));
        $save(['refund_amount' => 30000])->assertStatus(409);
        $save(['refund_reason' => 'Other'])->assertStatus(409);
        $save()->assertOk();
        $this->assertSame('approved', $refund->fresh()->approval_status);
        $done()->assertOk();
        $save()->assertStatus(409);
        $this->assertSame(2, (int) $refund->fresh()->status);
    }

    public function test_cancelled_booking_without_a_voucher_is_refunded_and_other_voucherless_rides_stay_hidden(): void
    {
        $page = fn (object $booking, array $filters = []) => $this->get(route('admin.rides.ride-status', $filters + ['lead_id' => $booking->lead->id]))
            ->assertOk()->getContent();
        $booking = $this->booking();
        $booking->voucher->delete();
        $this->assertStringContainsString('data-ride-card="'.$booking->ride->id.'"', $page($booking));
        $this->assertStringContainsString('data-ride-card="'.$booking->ride->id.'"', $page($booking, ['status' => [2]]));
        $this->getJson(route('admin.rides.ride-status.details', $booking->ride->id))->assertOk();

        $this->assess($booking)->assertOk();
        $refund = LeadRefund::where('lead_followup_id', $booking->followup->id)->sole();
        $this->decide($refund)->assertOk();
        $row = $this->queueRow(route('admin.refunds.index'), $refund->id);
        $this->assertStringContainsString('Record Refund Payment', $row);
        $this->assertStringContainsString('lead_id='.$booking->lead->id, $row);
        $this->completeRide($booking);
        $this->assertStringContainsString('data-ride-card="'.$booking->ride->id.'"', $page($booking));
        $this->pay($booking, 40000)->assertOk();
        $this->assertSame(0, Voucher::where('lead_id', $booking->lead->id)->count(), 'no voucher is created');

        // Not cancelled, or no approved cash: still not listed without a voucher.
        $active = $this->booking(50000, 50000, LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED);
        $active->voucher->delete();
        $unpaid = $this->booking();
        $unpaid->voucher->delete();
        PaymentAuditTrail::where('lead_followup_id', $unpaid->followup->id)->update(['payment_status' => 0]);
        foreach ([$active, $unpaid] as $hidden) {
            $this->assertStringNotContainsString('data-ride-card="'.$hidden->ride->id.'"', $page($hidden));
        }
    }

    public function test_assessments_with_no_refund_due_are_locked_until_customer_cash_changes(): void
    {
        $booking = $this->booking();
        $this->assess($booking, 50000)->assertOk()->assertJsonPath('approval.label', 'No Refund Required');
        $this->assertNotEmpty($this->getJson(route('admin.rides.customer-refund.two-step.show', $booking->ride->id))->json('assessment_lock'));
        $this->assess($booking, 50000)->assertOk();
        $this->assess($booking, 40000)->assertStatus(422);
        $extra = PaymentAuditTrail::where('lead_followup_id', $booking->followup->id)->firstOrFail()->replicate();
        $extra->forceFill(['id' => (string) Str::uuid(), 'paid_amount' => 1000])->saveQuietly();
        $this->assess($booking, 50000)->assertOk()->assertJsonPath('settlement.refund_due', '1000.00')->assertJsonPath('approval.status', 'pending');

        $payment = $this->vendorPayment($booking, 30000, 10000);
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
        $details = $this->vendorDetails($booking, $payment);
        $this->assertFalse($details['can_edit_cancellation']);
        $this->assertNotEmpty($details['cancellation_lock_reason']);
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
        $this->saveVendor($booking, $payment, 'cancellation', ['cancellation_amount' => 9000])->assertStatus(422);
    }

    public function test_shared_case_closes_only_when_customer_and_vendor_are_both_settled(): void
    {
        foreach (['customer first', 'vendor first'] as $order) {
            $booking = $this->booking();
            $payment = $this->vendorPayment($booking);
            $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
            $this->assess($booking)->assertOk();
            $refund = LeadRefund::where('lead_followup_id', $booking->followup->id)->sole();
            $this->decide($refund)->assertOk();
            $open = fn () => OperationCase::where('lead_id', $booking->lead->id)->where('type', OperationCase::TYPE_REFUND)->whereNull('completed_at')->count();
            $customer = fn () => $this->pay($booking, 40000)->assertOk();
            $vendor = function () use ($booking, $payment) {
                $this->receipt($booking, $payment, 20000)->assertOk();
                $this->decideVendor($payment)->assertOk();
                $this->postJson(route('admin.operations.vendor-refunds.mark-done', $payment->id))->assertOk();
            };
            $this->assertSame(1, $open(), $order);
            $order === 'customer first' ? $customer() : $vendor();
            $this->assertSame(1, $open(), $order.': other side outstanding');
            $order === 'customer first' ? $vendor() : $customer();
            $this->assertSame(0, $open(), $order.': settled');
        }
    }

    public function test_every_accounts_operations_and_owner_role_can_edit_and_others_cannot(): void
    {
        $allowed = array_merge(UserType::ACCOUNTS_ROLES, UserType::OPERATIONS_ROLES, [UserType::SUPER_ADMIN, UserType::OWNER]);
        $booking = $this->booking();
        $payment = $this->vendorPayment($booking);
        $charge = 10000;
        foreach ($allowed as $role) {
            $charge += 100;
            $this->as($role);
            $this->assess($booking, $charge)->assertOk();
            $this->saveVendor($booking, $payment, 'cancellation', ['cancellation_amount' => $charge])->assertOk();
            $details = $this->vendorDetails($booking, $payment);
            $this->assertTrue($details['can_edit_cancellation'], $role);
            $this->assertEquals($charge, $details['cancellation_amount'], $role);
            $this->getJson(route('admin.rides.customer-refund.two-step.show', $booking->ride->id))->assertOk()
                ->assertJsonPath('read_only', false)->assertJsonPath('settlement.cancellation_amount', number_format($charge, 2, '.', ''));
            $this->get(route('admin.rides.ride-status', ['lead_id' => $booking->lead->id]))->assertOk();
            $this->get(route('admin.refunds.index'))->assertOk();
            $this->get(route('admin.operations.vendor-refunds.index'))->assertOk();
        }
        foreach (array_merge(UserType::SALES_ROLES, [UserType::HR]) as $role) {
            $this->as($role);
            $this->assess($booking, 1)->assertForbidden();
            $this->saveVendor($booking, $payment, 'cancellation', ['cancellation_amount' => 1])->assertForbidden();
            $this->get(route('admin.refunds.index'))->assertForbidden();
            $this->get(route('admin.operations.vendor-refunds.index'))->assertForbidden();
        }
        // Admin still cannot decide approvals.
        $refund = LeadRefund::where('lead_followup_id', $booking->followup->id)->sole();
        $this->as(UserType::ADMIN);
        $this->decide($refund)->assertForbidden();
        $this->decideVendor($payment)->assertForbidden();
        $this->assertSame('pending', $refund->fresh()->approval_status);
    }

    public function test_rejected_refunds_are_listed_separately_and_all_counts_agree(): void
    {
        $pending = $this->legacyRefund($this->booking());
        $rejected = $this->legacyRefund($this->booking());
        $service = app(RefundSummaryService::class);
        $before = $service->pendingCustomerRefundTotals();
        $this->decide($rejected, 'reject')->assertOk();
        $after = $service->pendingCustomerRefundTotals();
        $this->assertSame($before['count'] - 1, $after['count']);
        $this->assertEqualsWithDelta($before['amount'] - 40000, $after['amount'], 0.001);

        $index = route('admin.refunds.index');
        $tab = route('admin.refunds.index', ['refund_status' => 'rejected']);
        $this->assertNotNull($this->queueRow($index, $pending->id));
        $this->assertNull($this->queueRow($index, $rejected->id));
        $this->assertNull($this->queueRow($tab, $pending->id));
        $row = $this->queueRow($tab, $rejected->id);
        $this->assertStringContainsString('data-completion-block', $row);
        $this->assertStringNotContainsString('mark-done-btn', $row);
        $this->get($index)->assertSee('refund-rejected-link', false);

        $home = app(AccountsHomeService::class)->forMonth(now()->startOfMonth());
        $this->assertSame($after['count'], data_get($home, 'pending.customer_refunds'));
        $this->assertEqualsWithDelta($after['amount'], data_get($home, 'pending.customer_amount'), 0.001);
    }

    public function test_tba_ride_date_is_never_shown_as_a_real_date(): void
    {
        $booking = $this->booking();
        $date = $booking->ride->from_date->format('d M Y');
        $refund = $this->legacyRefund($booking);
        $payment = $this->vendorPayment($booking);
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
        $urls = [[route('admin.refunds.index'), $refund->id], [route('admin.operations.vendor-refunds.index', ['vendor_payment' => $payment->id]), $payment->id]];
        foreach ($urls as [$url, $id]) {
            $this->assertStringContainsString($date, $this->queueRow($url, $id));
        }
        DB::table('lead_rides')->where('id', $booking->ride->id)->update(['is_tba' => true]);
        foreach ($urls as [$url, $id]) {
            $row = $this->queueRow($url, $id);
            $this->assertStringContainsString('TBA', $row);
            $this->assertStringNotContainsString($date, $row);
        }
    }

    public function test_preview_is_read_only_and_booking_profit_comes_from_the_shared_service(): void
    {
        $booking = $this->booking();
        $this->vendorPayment($booking, 30000, 10000);
        $refund = $this->legacyRefund($booking, ['approval_status' => 'approved']);
        $before = $refund->fresh()->getAttributes();
        $this->get(route('admin.refunds.invoice.preview', $refund->id))->assertOk()->assertSee('Assigned on download');
        $this->assertEquals($before, $refund->fresh()->getAttributes());

        $profit = app(ProfitLossSummaryService::class)->forFollowup($booking->followup->fresh())['booking_profit'];
        $response = $this->getJson(route('admin.refunds.show', $booking->followup->id).'?refund_id='.$refund->id)->assertOk();
        $this->assertEqualsWithDelta($profit, $response->json('booking_profit_loss'), 0.001);
    }

    public function test_approved_vendor_refund_receipts_are_accepted_after_ride_completion(): void
    {
        $booking = $this->booking();
        $payment = $this->vendorPayment($booking);
        $this->saveVendor($booking, $payment, 'cancellation')->assertOk();
        $this->completeRide($booking);
        $statuses = fn () => LeadFollowup::where('lead_id', $booking->lead->id)->orderBy('id')->pluck('status', 'id')->all();
        $followups = $statuses();
        $received = fn () => (float) VendorRefund::where('lead_vendor_payment_id', $payment->id)->sum('refund_amount');
        $done = fn () => $this->postJson(route('admin.operations.vendor-refunds.mark-done', $payment->id));

        foreach (['pending', 'rejected', null] as $undecided) {
            DB::table('vendor_refunds')->where('lead_vendor_payment_id', $payment->id)->update(['approval_status' => $undecided]);
            $this->receipt($booking, $payment, 5000)->assertStatus(422)->assertJsonValidationErrors('stage');
        }
        $this->decideVendor($payment)->assertOk();

        // The assessment and every receipt check stay in force.
        foreach (['cancellation', null] as $stage) {
            $this->saveVendor($booking, $payment, 'cancellation', ['stage' => $stage, 'cancellation_amount' => 9000])->assertStatus(422)->assertJsonValidationErrors('ride');
        }
        $this->receipt($booking, $payment, 20000.01)->assertStatus(422)->assertJsonValidationErrors('refund_amount');
        $this->receipt($booking, $payment, 0)->assertStatus(422);
        $this->saveVendor($booking, $payment, 'refund', ['refund_amount' => 5000, 'refund_type' => 'Cash',
            'refund_date' => now()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('refund_proof');
        $this->as(UserType::SALES_MANAGER)->receipt($booking, $payment, 5000)->assertForbidden();
        $this->assertSame(0.0, $received());

        $this->as(UserType::OPERATIONS_EXECUTIVE)->receipt($booking, $payment, 5000)->assertOk();
        $done()->assertStatus(422);
        $this->as(UserType::ACCOUNTS_EXECUTIVE)->receipt($booking, $payment, 15000)->assertOk();
        $this->receipt($booking, $payment, 1)->assertStatus(422);
        $this->assertSame(20000.0, $received());
        $this->assertEquals(10000, $payment->fresh()->load('vendorRefunds')->cancellation_amount);
        $this->assertSame(0, VendorRefund::where('lead_vendor_payment_id', $payment->id)->where('status', VendorRefund::STATUS_COMPLETED)->count(), 'never completed automatically');
        $done()->assertOk();
        $this->receipt($booking, $payment, 1)->assertStatus(422);
        $this->assertSame($followups, $statuses(), 'ride status is unchanged');
    }

    /** Cancelled booking with approved cash whose ride record does not exist. */
    private function noRideBooking(int $status = LeadFollowup::STATUS_CANCELLED): object
    {
        $booking = $this->booking(50000, 50000, $status);
        LeadRide::withoutEvents(fn () => $booking->ride->delete());

        return $booking;
    }

    public function test_cancelled_paid_booking_without_a_ride_is_refunded_without_creating_one(): void
    {
        $sent = [];
        $sender = $this->partialMock(\App\Http\Controllers\RideController::class);
        $sender->shouldReceive('sendRefundEmail')->andReturnUsing(function ($request, $rideId, $transactionId, $leadId = null) use (&$sent) {
            $sent[$transactionId] = [$rideId, $leadId];

            return response()->json(['success' => true]);
        });
        $booking = $this->noRideBooking();
        $leadId = (string) $booking->lead->id;
        $url = fn (string $action) => route('admin.refunds.booking.'.$action, $leadId);
        $assess = fn (float $charge) => $this->postJson($url('assessment'), ['cancellation_amount' => $charge, 'reason' => 'Customer cancelled']);
        $pay = fn (float $amount, ?string $id = null, bool $proof = true) => $this->post($url('payment'), array_filter(['amount' => $amount,
            'refund_type' => 'Bank Transfer', 'refund_date' => now()->toDateString(), 'refund_proof' => $proof ? $this->proof() : null,
            'request_id' => $id ?: (string) Str::uuid()]), ['Accept' => 'application/json']);

        $this->get(route('admin.refunds.without-ride'))->assertOk()->assertSee($leadId)->assertSee('Start Refund');
        $this->get($url('page'))->assertOk()->assertSee('data-autoload="1"', false);
        $this->getJson($url('show'))->assertOk()->assertJsonPath('read_only', false);
        $assess(10000)->assertOk()->assertJsonPath('settlement.refund_due', '40000.00')->assertJsonPath('approval.status', 'pending');
        $refund = LeadRefund::where('lead_followup_id', $booking->followup->id)->sole();
        $row = fn () => $this->queueRow(route('admin.refunds.index'), $refund->id);
        $this->assertStringContainsString($url('page'), $row());
        $this->assertStringContainsString('Review Refund', $row());

        $pay(40000)->assertStatus(422);
        $this->decide($refund, 'reject')->assertOk();
        $pay(40000)->assertStatus(422);
        $this->decide($refund)->assertOk();
        $this->assertStringContainsString('Record Refund Payment', $row());
        $pay(40000, null, false)->assertStatus(422);
        $pay(39999)->assertStatus(422);
        $id = (string) Str::uuid();
        $pay(40000, $id)->assertOk()->assertJsonPath('settlement.remaining', '0.00');
        $pay(40000, $id)->assertOk()->assertJsonPath('duplicate', true);
        $pay(40000)->assertStatus(422);

        $this->assertSame([CustomerRefundTransaction::sole()->id => [null, $leadId]], $sent, 'one customer notification');
        $this->assertSame(0, LeadRide::where('lead_id', $leadId)->count(), 'no ride is created');
        $this->assertSame(0, OperationCase::where('lead_id', $leadId)->where('type', OperationCase::TYPE_REFUND)->whereNull('completed_at')->count());
        $this->assertSame(LeadFollowup::STATUS_CANCELLED, (int) $booking->followup->fresh()->status);
    }

    public function test_vendor_refund_of_a_booking_without_a_ride_uses_the_same_rules(): void
    {
        $booking = $this->noRideBooking();
        $payment = $this->vendorPayment($booking);
        $save = fn (string $stage, array $data = []) => $this->post(route('admin.refunds.booking.vendor', $booking->lead->id), $data + [
            'stage' => $stage, 'lead_vendor_payment_id' => $payment->id, 'cancellation_amount' => 10000,
            'refund_amount' => 0, 'refund_reason' => 'Vendor cancelled'], ['Accept' => 'application/json']);
        $receipt = fn (float $amount) => $save('refund', ['refund_amount' => $amount, 'refund_type' => 'Cash',
            'refund_date' => now()->toDateString(), 'refund_proof' => $this->proof()]);

        $receipt(20000)->assertStatus(422);
        $save('cancellation')->assertOk();
        $this->decideVendor($payment)->assertOk();
        $this->get(route('admin.refunds.booking.page', $booking->lead->id))->assertOk()->assertSee('vendor-'.$payment->id);
        $this->assertStringContainsString('#vendor-'.$payment->id,
            $this->queueRow(route('admin.operations.vendor-refunds.index', ['vendor_payment' => $payment->id]), $payment->id));
        $receipt(20001)->assertStatus(422);
        $receipt(20000)->assertOk();
        $receipt(1)->assertStatus(422);
        $this->assertSame([null], VendorRefund::where('lead_vendor_payment_id', $payment->id)->distinct()->pluck('ride_id')->all());
        $this->postJson(route('admin.operations.vendor-refunds.mark-done', $payment->id))->assertOk();

        // A vendor payment of another booking is refused.
        $other = $this->vendorPayment($this->noRideBooking());
        $save('cancellation', ['lead_vendor_payment_id' => $other->id])->assertStatus(422);
        $this->assertSame(0, LeadRide::where('lead_id', $booking->lead->id)->count());
    }

    public function test_only_eligible_bookings_without_a_ride_open_the_refund_page(): void
    {
        $active = $this->noRideBooking(LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED);
        $unpaid = $this->noRideBooking();
        PaymentAuditTrail::where('lead_followup_id', $unpaid->followup->id)->update(['payment_status' => 0]);
        $list = fn () => $this->get(route('admin.refunds.without-ride'))->assertOk();
        foreach ([$active, $unpaid] as $refused) {
            $list()->assertDontSee($refused->lead->id);
            $this->get(route('admin.refunds.booking.page', $refused->lead->id))->assertStatus(422);
            $this->postJson(route('admin.refunds.booking.assessment', $refused->lead->id), ['cancellation_amount' => 0, 'reason' => 'x'])->assertStatus(422);
        }
        // A booking with a ride keeps using Ride Status.
        $ride = $this->booking();
        $list()->assertDontSee($ride->lead->id);
        $this->postJson(route('admin.refunds.booking.assessment', $ride->lead->id), ['cancellation_amount' => 0, 'reason' => 'x'])->assertStatus(409);

        $booking = $this->noRideBooking();
        foreach (array_merge(UserType::ACCOUNTS_ROLES, UserType::OPERATIONS_ROLES, [UserType::SUPER_ADMIN, UserType::OWNER]) as $role) {
            $this->as($role)->get(route('admin.refunds.booking.page', $booking->lead->id))->assertOk();
            $list()->assertSee($booking->lead->id);
        }
        foreach (array_merge(UserType::SALES_ROLES, [UserType::HR]) as $role) {
            $this->as($role)->get(route('admin.refunds.booking.page', $booking->lead->id))->assertForbidden();
            $this->get(route('admin.refunds.without-ride'))->assertForbidden();
            $this->postJson(route('admin.refunds.booking.assessment', $booking->lead->id), ['cancellation_amount' => 0, 'reason' => 'x'])->assertForbidden();
            $this->postJson(route('admin.refunds.booking.vendor', $booking->lead->id), [])->assertForbidden();
        }
    }

    public function test_refund_notification_resolves_a_booking_without_a_ride_and_is_otherwise_the_same(): void
    {
        // The WhatsApp sender uses cURL directly: without a URL nothing can be sent.
        config(['services.whatscrm.api_url' => null, 'services.whatscrm.api_token' => null]);
        $messages = [];
        \Illuminate\Support\Facades\Log::listen(function ($log) use (&$messages) {
            if ($log->message === 'WHATSCRM TEMPLATE ► SENDING') {
                $messages[] = $log->context;
            }
        });
        $results = [];
        $undated = $this->booking();
        DB::table('lead_rides')->where('id', $undated->ride->id)->update(['from_date' => null]);
        foreach ([$undated, $this->noRideBooking()] as $index => $booking) {
            $noRide = $index === 1;
            Mail::fake();
            $messages = [];
            $action = $noRide ? route('admin.refunds.booking.assessment', $booking->lead->id)
                : route('admin.rides.customer-refund.two-step.assessment', $booking->ride->id);
            $this->postJson($action, ['cancellation_amount' => 10000, 'reason' => 'Customer cancelled'])->assertOk();
            $this->decide(LeadRefund::where('lead_followup_id', $booking->followup->id)->sole())->assertOk();
            $transaction = CustomerRefundTransaction::forceCreate(['id' => (string) Str::uuid(),
                'settlement_id' => \App\Models\CustomerRefundSettlement::where('lead_id', $booking->lead->id)->value('id'),
                'request_id' => (string) Str::uuid(), 'amount' => 40000, 'refund_type' => 'Bank Transfer', 'refund_date' => now()->toDateString(),
                'refund_proof' => 'refunds/x.pdf', 'created_by' => auth()->id()]);
            $response = app(\App\Http\Controllers\RideController::class)->sendRefundEmail(request(),
                $noRide ? null : (string) $booking->ride->id, (string) $transaction->id, $noRide ? (string) $booking->lead->id : null);
            $mails = Mail::sent(\App\Mail\RefundMail::class)->map(fn ($mail) => [$mail->to, $mail->cc, $mail->template, $mail->emailSubject, $mail->data])->all();
            $results[] = [$response->getStatusCode(), $response->getData(true), $mails, $messages];
        }
        $this->assertSame('accepted', $results[0][1]['channels']['customer_email']);
        $this->assertCount(1, $results[0][2]);
        $this->assertNotEmpty($results[0][3]);
        $this->assertSame($results[0], $results[1]);
    }
}
