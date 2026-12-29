<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\LeadRide;
use App\Models\User;
use App\Models\UserType;
use App\Services\Rides\RideRefundStatusService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerRefundTwoStepFlowTest extends TestCase
{
    private string $connection;
    private User $operationsUser;
    private LeadRide $ride;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = DB::getDefaultConnection();
        config()->set('database.default', 'customer_refund_two_step_testing');
        config()->set('database.connections.customer_refund_two_step_testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        DB::purge('customer_refund_two_step_testing');
        DB::reconnect('customer_refund_two_step_testing');
        DB::setDefaultConnection('customer_refund_two_step_testing');

        $this->schema();
        [$this->operationsUser, $this->ride] = $this->fixture(UserType::OPERATIONS_EXECUTIVE);
    }

    protected function tearDown(): void
    {
        DB::disconnect('customer_refund_two_step_testing');
        DB::setDefaultConnection($this->connection);
        DB::purge('customer_refund_two_step_testing');
        parent::tearDown();
    }

    public function test_assessment_rejects_a_cancellation_charge_greater_than_approved_customer_payments(): void
    {
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '35000.00',
                'reason' => 'Supplier cancellation charge',
                'refund_due' => '999999.99',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cancellation_amount');

        $this->assertDatabaseCount('customer_refund_settlements', 0);
    }

    public function test_new_refund_is_one_full_payment_partial_and_over_amounts_are_rejected(): void
    {
        Storage::fake('public');
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '10000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk()->assertJsonPath('settlement.refund_due', '20000.00');

        $this->decide();
        // Approved policy: one payment of the full refundable amount only.
        foreach (['19999.99', '20000.01', '10000.00', '0.01'] as $amount) {
            $this->refundPayment($amount)->assertStatus(422)->assertJsonValidationErrors('amount');
        }
        $this->assertDatabaseCount('customer_refund_transactions', 0);

        $this->refundPayment('20000.00')->assertOk()
            ->assertJsonPath('settlement.label', 'Refunded')
            ->assertJsonPath('settlement.remaining', '0.00');

        // A completed refund can never be paid again (new request id).
        $this->refundPayment('20000.00')->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->refundPayment('0.01')->assertStatus(422);
        $this->assertDatabaseCount('customer_refund_transactions', 1);
        $this->assertDatabaseHas('lead_refunds', ['id' => DB::table('customer_refund_settlements')->value('lead_refund_id'), 'status' => 2]);
        $timeline = app(RideRefundStatusService::class)->forLeadIds(collect([$this->ride->lead_id]));
        $this->assertSame('Refunded', $timeline[$this->ride->lead_id]['customer']['label']);
    }

    /** A historical partial installment, as recorded before the one-time policy. */
    private function legacyPartialRefund(string $amount): object
    {
        $settlement = DB::table('customer_refund_settlements')->first();
        DB::table('customer_refund_transactions')->insert(['id' => (string) Str::uuid(), 'settlement_id' => $settlement->id,
            'request_id' => (string) Str::uuid(), 'amount' => $amount, 'refund_type' => 'UPI Payment', 'refund_date' => '2026-10-20',
            'refund_proof' => 'customer-refunds/legacy.pdf', 'remarks' => 'Legacy installment', 'created_by' => $this->operationsUser->id,
            'created_at' => '2026-10-20 10:00:00', 'updated_at' => '2026-10-20 10:00:00']);
        DB::table('lead_refunds')->where('id', $settlement->lead_refund_id)->update(['status' => 1]);
        return DB::table('customer_refund_transactions')->first();
    }

    public function test_legacy_partial_refund_stays_visible_and_only_the_exact_balance_can_complete_it(): void
    {
        Storage::fake('public');
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '5000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk()->assertJsonPath('settlement.refund_due', '25000.00');
        $legacy = $this->legacyPartialRefund('10000.00');
        $this->decide();

        $timeline = app(RideRefundStatusService::class)->forLeadIds(collect([$this->ride->lead_id]));
        $this->assertSame('Partially Refunded', $timeline[$this->ride->lead_id]['customer']['label']);
        $this->assertSame(15000.0, $timeline[$this->ride->lead_id]['customer']['due']);

        // No further arbitrary installment; over-refund rejected.
        foreach (['5000.00', '14999.99', '15000.01'] as $amount) {
            $this->refundPayment($amount)->assertStatus(422)->assertJsonValidationErrors('amount');
        }
        // The exact outstanding balance completes it; history is untouched.
        $this->refundPayment('15000.00')->assertOk()->assertJsonPath('settlement.label', 'Refunded')
            ->assertJsonPath('settlement.already_refunded', '25000.00');
        $this->assertEquals((array) $legacy, (array) DB::table('customer_refund_transactions')->where('id', $legacy->id)->first());
        $this->refundPayment('0.01')->assertStatus(422);
        $this->assertDatabaseCount('customer_refund_transactions', 2);
    }

    public function test_payment_request_id_is_idempotent_only_for_the_same_payment_payload(): void
    {
        Storage::fake('public');
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '5000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk();
        $this->decide();

        $requestId = (string) Str::uuid();
        $payload = [
            'request_id' => $requestId, 'amount' => '25000.00',
            'refund_type' => 'UPI Payment', 'refund_date' => '2026-11-03',
            'remarks' => 'Full refund',
        ];

        $this->actingAs($this->operationsUser)
            ->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.rides.customer-refund.two-step.payment', $this->ride->id), $payload + [
                'refund_proof' => UploadedFile::fake()->create('proof.pdf', 100, 'application/pdf'),
            ])->assertOk();

        $this->actingAs($this->operationsUser)
            ->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.rides.customer-refund.two-step.payment', $this->ride->id), $payload + [
                'refund_proof' => UploadedFile::fake()->create('retry.pdf', 100, 'application/pdf'),
            ])->assertOk()->assertJsonPath('duplicate', true);

        $this->actingAs($this->operationsUser)
            ->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.rides.customer-refund.two-step.payment', $this->ride->id), array_merge($payload, [
                'amount' => '9000.00',
                'refund_proof' => UploadedFile::fake()->create('changed.pdf', 100, 'application/pdf'),
            ]))->assertStatus(409);

        $this->assertDatabaseCount('customer_refund_transactions', 1);
    }

    public function test_sales_user_is_denied_even_when_posting_directly(): void
    {
        [$salesUser, $ride] = $this->fixture(UserType::SALES_EXECUTIVE);

        $this->actingAs($salesUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $ride->id), [
                'cancellation_amount' => '1.00', 'reason' => 'Unauthorized request',
            ])
            ->assertForbidden();
    }

    public function test_zero_customer_refund_assessment_is_locked(): void
{
    $url = route(
        'admin.rides.customer-refund.two-step.assessment',
        $this->ride->id
    );

    $this->actingAs($this->operationsUser)
        ->postJson($url, [
            'cancellation_amount' => '30000.00',
            'reason' => 'Original cancellation',
        ])
        ->assertOk()
        ->assertJsonPath('settlement.refund_due', '0.00');

    $settlement = DB::table('customer_refund_settlements')
        ->where('lead_id', $this->ride->lead_id)
        ->first();

    $this->assertNotNull($settlement);

    $this->assertDatabaseHas('lead_refunds', [
        'id' => $settlement->lead_refund_id,
        'status' => 2,
    ]);

    $this->actingAs($this->operationsUser)
        ->postJson($url, [
            'cancellation_amount' => '25000.00',
            'reason' => 'Corrected cancellation amount',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('refund');

    $this->assertDatabaseHas('customer_refund_settlements', [
        'id' => $settlement->id,
        'cancellation_amount' => 30000,
        'refund_due' => 0,
        'reason' => 'Original cancellation',
    ]);

    $this->assertDatabaseHas('lead_refunds', [
        'id' => $settlement->lead_refund_id,
        'refund_amount' => 0,
        'status' => 2,
    ]);

    $this->assertDatabaseCount('customer_refund_settlements', 1);
    $this->assertDatabaseCount('lead_refunds', 1);
    $this->assertDatabaseCount('customer_refund_transactions', 0);
}


public function test_customer_assessment_edit_resets_approval_only_when_changed(): void
{
    $url = route(
        'admin.rides.customer-refund.two-step.assessment',
        $this->ride->id
    );

    $this->actingAs($this->operationsUser)
        ->postJson($url, [
            'cancellation_amount' => '10000.00',
            'reason' => 'Original customer cancellation',
        ])
        ->assertOk();

    $settlement = DB::table('customer_refund_settlements')
        ->where('lead_id', $this->ride->lead_id)
        ->first();

    $refundId = $settlement->lead_refund_id;

    foreach (['approved', 'rejected'] as $decision) {
        // Simulate an existing Accounts review decision.
        DB::table('lead_refunds')
            ->where('id', $refundId)
            ->update([
                'approval_status' => $decision,
                'approval_decided_by' => $this->operationsUser->id,
                'approval_decided_at' => now(),
                'approval_note' => 'Previous review',
            ]);

        // Saving identical details must preserve approval.
        $this->actingAs($this->operationsUser)
            ->postJson($url, [
                'cancellation_amount' => '10000.00',
                'reason' => 'Original customer cancellation',
            ])
            ->assertOk();

        $this->assertDatabaseHas('lead_refunds', [
            'id' => $refundId,
            'approval_status' => $decision,
            'approval_note' => 'Previous review',
        ]);

        // A real financial correction requires a fresh review.
        $this->actingAs($this->operationsUser)
            ->postJson($url, [
                'cancellation_amount' => '12000.00',
                'reason' => 'Revised customer cancellation',
            ])
            ->assertOk()
            ->assertJsonPath('settlement.refund_due', '18000.00');

        $this->assertDatabaseHas('lead_refunds', [
            'id' => $refundId,
            'approval_status' => 'pending',
            'approval_note' => null,
            'approval_decided_by' => null,
            'approval_decided_at' => null,
        ]);

        // Restore original assessment before next decision.
        $this->actingAs($this->operationsUser)
            ->postJson($url, [
                'cancellation_amount' => '10000.00',
                'reason' => 'Original customer cancellation',
            ])
            ->assertOk();
    }

    $this->assertDatabaseCount('customer_refund_settlements', 1);
    $this->assertDatabaseCount('lead_refunds', 1);
    $this->assertDatabaseCount('customer_refund_transactions', 0);
}

    /* ---------- Stale assessment after customer payment reversal ---------- */

    /** Approved cash 25,000 + 10,000 = 35,000; returns the 10,000 audit id. */
    private function thirtyFiveThousandPaid(): string
    {
        Schema::create('customer_payment_reversals', function (Blueprint $t) { $t->uuid('id')->primary(); $t->uuid('payment_audit_id'); $t->timestamps(); });
        $followup = LeadFollowup::where('lead_id', $this->ride->lead_id)->value('id');
        DB::table('payment_audit_trail')->where('lead_followup_id', $followup)->update(['paid_amount' => 25000]);
        $second = (string) Str::uuid();
        DB::table('payment_audit_trail')->insert(['id' => $second, 'lead_followup_id' => $followup,
            'payment_status' => 1, 'paid_amount' => 10000, 'created_at' => now(), 'updated_at' => now()]);
        return $second;
    }

    /** Records the approval decision through the real endpoint. */
    private function decide(string $decision = 'approve'): void
    {
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.refunds.approval', DB::table('customer_refund_settlements')->value('lead_refund_id')),
                ['decision' => $decision, 'note' => 'Reviewed'])
            ->assertOk();
    }

    private function refundPayment(string $amount)
    {
        return $this->actingAs($this->operationsUser)->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.rides.customer-refund.two-step.payment', $this->ride->id), [
                'request_id' => (string) Str::uuid(), 'amount' => $amount,
                'refund_type' => 'UPI Payment', 'refund_date' => '2026-11-03',
                'refund_proof' => UploadedFile::fake()->create('proof.pdf', 100, 'application/pdf'),
            ]);
    }

    public function test_stale_assessment_after_payment_reversal_blocks_refund_until_reassessed(): void
    {
        Storage::fake('public');
        $reversible = $this->thirtyFiveThousandPaid();
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '5000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk()->assertJsonPath('settlement.refund_due', '30000.00');

        $this->decide();
        DB::table('customer_payment_reversals')->insert(['id' => (string) Str::uuid(), 'payment_audit_id' => $reversible]);

        // The saved 30,000 is stale: current cash 25,000 supports only 20,000.
        $this->refundPayment('30000.00')->assertStatus(422)->assertJsonValidationErrors('refund');
        $this->refundPayment('20000.00')->assertStatus(422)->assertJsonValidationErrors('refund');
        $this->assertDatabaseCount('customer_refund_transactions', 0);
        // The original assessment is not silently overwritten.
        $this->assertSame(30000.0, (float) DB::table('customer_refund_settlements')->value('refund_due'));

        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '5000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk()->assertJsonPath('settlement.refund_due', '20000.00')
            ->assertJsonPath('approval.status', 'pending');
        // The reassessed amount is a new decision.
        $this->refundPayment('20000.00')->assertStatus(422)->assertJsonValidationErrors('refund');
        $this->decide();
        $this->refundPayment('20000.01')->assertStatus(422);
        $this->refundPayment('20000.00')->assertOk()->assertJsonPath('settlement.remaining', '0.00');
        $this->assertDatabaseCount('customer_refund_transactions', 1);
    }

    public function test_reversal_after_partial_refund_preserves_prior_refund_and_blocks_new_payment(): void
    {
        Storage::fake('public');
        $reversible = $this->thirtyFiveThousandPaid();
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '5000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk();
        // Historical partial installment (new partials are no longer accepted).
        $prior = $this->legacyPartialRefund('10000.00');
        $this->decide();

        DB::table('customer_payment_reversals')->insert(['id' => (string) Str::uuid(), 'payment_audit_id' => $reversible]);
        // Even the exact former balance is blocked: the assessment is stale.
        $this->refundPayment('20000.00')->assertStatus(422)->assertJsonValidationErrors('refund');
        $this->refundPayment('10000.00')->assertStatus(422)->assertJsonValidationErrors('refund');

        $this->assertDatabaseCount('customer_refund_transactions', 1);
        $this->assertEquals((array) $prior, (array) DB::table('customer_refund_transactions')->first());
    }

    public function test_stale_assessment_correction_then_reassessment_then_one_full_refund(): void
    {
        Storage::fake('public');
        $assess = fn () => $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '5000.00', 'reason' => 'Cancelled by customer',
            ]);
        $reversible = $this->thirtyFiveThousandPaid();
        $assess()->assertOk()->assertJsonPath('settlement.refund_due', '30000.00');
        $legacy = $this->legacyPartialRefund('10000.00');
        $this->decide();

        // Customer payment reversed: assessment is stale.
        DB::table('customer_payment_reversals')->insert(['id' => (string) Str::uuid(), 'payment_audit_id' => $reversible]);
        $this->refundPayment('20000.00')->assertStatus(422)->assertJsonValidationErrors('refund');
        // Effective refund cash (10,000) still exists: reassessment stays blocked.
        $assess()->assertStatus(422)->assertJsonValidationErrors('refund');
        $this->assertSame(30000.0, (float) DB::table('customer_refund_settlements')->value('refund_due'));

        // Audited correction of the historical refund transaction.
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.correct-payment', $this->ride->id), [
                'transaction_id' => $legacy->id, 'reason' => 'Recorded against the wrong customer account',
            ])->assertOk()->assertJsonPath('settlement.already_refunded', '0.00');

        // Now no effective refund payment survives: reassessment on current cash (25,000).
        $assess()->assertOk()->assertJsonPath('settlement.refund_due', '20000.00')
            ->assertJsonPath('settlement.approved_paid', '25000.00')
            ->assertJsonPath('settlement.remaining', '20000.00');
        $this->assertDatabaseHas('lead_refunds', ['id' => DB::table('customer_refund_settlements')->value('lead_refund_id'),
            'original_amount' => 25000, 'refund_amount' => 20000, 'status' => 0]);

        $this->decide();
        // One full refund of the reassessed amount; partial/over rejected; no double refund.
        $this->refundPayment('10000.00')->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->refundPayment('20000.01')->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->refundPayment('20000.00')->assertOk()->assertJsonPath('settlement.label', 'Refunded')
            ->assertJsonPath('settlement.already_refunded', '20000.00');
        $this->refundPayment('20000.00')->assertStatus(422);
        // Completed refund: reassessment is blocked again.
        $assess()->assertStatus(422)->assertJsonValidationErrors('refund');

        // The corrected historical row keeps amount, reason, actor and timestamps.
        $corrected = DB::table('customer_refund_transactions')->where('id', $legacy->id)->first();
        $this->assertNotNull($corrected->reversed_at);
        $this->assertSame($this->operationsUser->id, $corrected->reversed_by);
        $this->assertSame('Recorded against the wrong customer account', $corrected->reversal_reason);
        foreach (['amount', 'refund_type', 'refund_date', 'refund_proof', 'remarks', 'created_by', 'created_at', 'request_id'] as $column) {
            $this->assertEquals($legacy->{$column}, $corrected->{$column}, $column);
        }
        $this->assertDatabaseCount('customer_refund_transactions', 2);
        $this->assertDatabaseCount('customer_refund_settlements', 1);
    }

    public function test_reassessment_stays_blocked_while_any_effective_refund_payment_survives(): void
    {
        Storage::fake('public');
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '5000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk();
        $first = $this->legacyPartialRefund('5000.00');
        $this->legacyPartialRefund('5000.00');
        // Correct only one of two historical installments.
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.correct-payment', $this->ride->id), [
                'transaction_id' => $first->id, 'reason' => 'Duplicate entry corrected',
            ])->assertOk()->assertJsonPath('settlement.already_refunded', '5000.00');

        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '6000.00', 'reason' => 'Changed charge',
            ])->assertStatus(422)->assertJsonValidationErrors('refund');
        $this->assertSame(5000.0, (float) DB::table('customer_refund_settlements')->value('cancellation_amount'));
    }

    public function test_refund_proof_keeps_the_original_2_mb_limit_and_file_types(): void
    {
        Storage::fake('public');
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '10000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk();
        $this->decide();
        $post = fn ($proof) => $this->actingAs($this->operationsUser)->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.rides.customer-refund.two-step.payment', $this->ride->id), [
                'request_id' => (string) Str::uuid(), 'amount' => '20000.00', 'refund_type' => 'UPI Payment',
                'refund_date' => '2026-11-03', 'refund_proof' => $proof]);

        $post(UploadedFile::fake()->create('too-big.pdf', 2049, 'application/pdf'))
            ->assertStatus(422)->assertJsonValidationErrors('refund_proof');
        $post(UploadedFile::fake()->create('proof.exe', 10, 'application/x-msdownload'))
            ->assertStatus(422)->assertJsonValidationErrors('refund_proof');
        $this->assertDatabaseCount('customer_refund_transactions', 0);

        $post(UploadedFile::fake()->create('boundary.pdf', 2048, 'application/pdf'))->assertOk();
        $this->assertDatabaseCount('customer_refund_transactions', 1);
    }

    public function test_racing_refund_submissions_cannot_create_a_second_payment(): void
    {
        Storage::fake('public');
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '10000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk()->assertJsonPath('settlement.remaining', '20000.00');

        $this->decide();
        // Two tabs loaded the same 20,000 form. Tab A commits first.
        $tabA = (string) Str::uuid();
        $payload = fn (string $requestId) => ['request_id' => $requestId, 'amount' => '20000.00',
            'refund_type' => 'UPI Payment', 'refund_date' => '2026-11-03',
            'refund_proof' => UploadedFile::fake()->create('proof.pdf', 100, 'application/pdf')];
        $post = fn (array $data) => $this->actingAs($this->operationsUser)->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.rides.customer-refund.two-step.payment', $this->ride->id), $data);

        $post($payload($tabA))->assertOk();
        // Tab B (different request id) re-reads under the settlement lock: nothing outstanding.
        $post($payload((string) Str::uuid()))->assertStatus(422)->assertJsonValidationErrors('amount');
        // Tab A network retry (same request id): idempotent, no second row.
        $post($payload($tabA))->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('customer_refund_transactions', 1);
        $this->assertSame(20000.0, (float) DB::table('customer_refund_transactions')->sum('amount'));

        // Last line of defence: the request id is unique at database level.
        $row = (array) DB::table('customer_refund_transactions')->first();
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('customer_refund_transactions')->insert(array_merge($row, ['id' => (string) Str::uuid()]));
    }

    /* ---------- Legacy Refund Queue / Ride Status endpoints: shared guard ---------- */

    private function followupId(): string
    {
        return LeadFollowup::where('lead_id', $this->ride->lead_id)->value('id');
    }

    private function legacyStore(User $user, array $data)
    {
        return $this->actingAs($user)->postJson(route('admin.refunds.store'), $data + ['followup_id' => $this->followupId()]);
    }

    /** A legacy (non-settlement) refund row ready to be marked done. */
    private function legacyRefund(string $original, string $amount, int $status = 1, ?string $followupId = null): string
    {
        $id = (string) Str::uuid();
        DB::table('lead_refunds')->insert(['id' => $id, 'lead_followup_id' => $followupId ?? $this->followupId(),
            'original_amount' => $original, 'refund_amount' => $amount, 'refund_reason' => 'Customer cancelled',
            'refund_type' => 'UPI Payment', 'refund_date' => '2026-11-03', 'refund_proof' => 'refunds/legacy-proof.pdf',
            'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        return $id;
    }

    public function test_legacy_queue_store_cannot_exceed_current_effective_customer_cash(): void
    {
        // Approved cash 30,000.
        $this->legacyStore($this->operationsUser, ['original_amount' => '30000.01', 'refund_amount' => '1000'])
            ->assertStatus(422)->assertJsonPath('success', false);
        $this->legacyStore($this->operationsUser, ['original_amount' => '40000', 'refund_amount' => '35000'])
            ->assertStatus(422);
        $this->assertDatabaseCount('lead_refunds', 0);

        $this->legacyStore($this->operationsUser, ['original_amount' => '30000', 'refund_amount' => '20000', 'refund_reason' => 'Cancelled'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('lead_refunds', ['original_amount' => 30000, 'refund_amount' => 20000, 'status' => 1]);
    }

    public function test_legacy_mark_done_rejects_duplicate_stale_and_over_refund(): void
    {
        $reversible = $this->thirtyFiveThousandPaid(); // cash 35,000
        $done = fn (string $id) => $this->actingAs($this->operationsUser)->postJson(route('admin.refunds.mark-done', $id));

        // Valid completion, then duplicate completion.
        $first = $this->legacyRefund('35000', '20000');
        $done($first)->assertOk()->assertJsonPath('refund.status', 2);
        $before = (array) DB::table('lead_refunds')->where('id', $first)->first();
        $done($first)->assertStatus(409);
        $this->assertEquals($before, (array) DB::table('lead_refunds')->where('id', $first)->first());

        // A second legacy refund may only use what is left (35,000 - 20,000 = 15,000).
        $second = $this->legacyRefund('35000', '15000.01');
        $done($second)->assertStatus(422);
        $this->assertSame(1, (int) DB::table('lead_refunds')->where('id', $second)->value('status'));

        // Customer payment reversal after the assessment: stale, blocked.
        DB::table('lead_refunds')->where('id', $second)->update(['refund_amount' => 5000]);
        DB::table('customer_payment_reversals')->insert(['id' => (string) Str::uuid(), 'payment_audit_id' => $reversible]);
        $done($second)->assertStatus(422)->assertJson(['success' => false]);
        $this->assertStringContainsString('reassess', strtolower($done($second)->json('message')));
        $this->assertSame(1, (int) DB::table('lead_refunds')->where('id', $second)->value('status'));

        // Operations reassesses on current cash (25,000) and Accounts can complete it.
        DB::table('lead_refunds')->where('id', $second)->update(['original_amount' => 25000]);
        $done($second)->assertOk();
        $this->assertSame(25000.0, (float) DB::table('lead_refunds')->where('status', 2)->sum('refund_amount'));
    }

    public function test_ride_status_legacy_save_uses_the_same_guard(): void
    {
        $post = fn (array $data) => $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.ride-status.save-refund', $this->ride->id), $data + ['followup_id' => $this->followupId()]);
        $post(['original_amount' => '30000.01', 'refund_amount' => '100'])->assertStatus(422);
        $this->legacyRefund('30000', '30000', 2);              // a completed legacy refund exists on another booking row
        DB::table('lead_refunds')->update(['lead_followup_id' => (string) Str::uuid()]); // detach: not this booking
        $post(['original_amount' => '30000', 'refund_amount' => '30000.01'])->assertStatus(422);
        $post(['original_amount' => '30000', 'refund_amount' => '30000'])->assertOk();
    }

    public function test_unauthorized_roles_cannot_use_legacy_refund_endpoints(): void
    {
        $refund = $this->legacyRefund('30000', '10000');
        foreach ([UserType::SALES_EXECUTIVE, UserType::SALES_MANAGER, UserType::HR] as $role) {
            [$user] = $this->fixture($role);
            $this->legacyStore($user, ['original_amount' => '30000', 'refund_amount' => '1'])->assertForbidden();
            $this->actingAs($user)->postJson(route('admin.refunds.mark-done', $refund))->assertForbidden();
        }
        $this->assertSame(1, (int) DB::table('lead_refunds')->where('id', $refund)->value('status'));
    }

    public function test_settlement_managed_refund_cannot_be_saved_or_completed_through_legacy_endpoints(): void
    {
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '5000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk();
        $refundId = DB::table('customer_refund_settlements')->value('lead_refund_id');
        $this->legacyStore($this->operationsUser, ['original_amount' => '30000', 'refund_amount' => '25000', 'refund_id' => $refundId])->assertStatus(409);
        $this->actingAs($this->operationsUser)->postJson(route('admin.refunds.mark-done', $refundId))->assertStatus(409);
        $this->assertSame(0, (int) DB::table('lead_refunds')->where('id', $refundId)->value('status'));
        $this->assertDatabaseCount('customer_refund_transactions', 0);
    }

    public function test_completed_legacy_refund_proof_is_protected_and_open_proof_can_be_removed(): void
    {
        // Mirrors 2025_11_20_000000_add_remarks_to_lead_refunds_table.
        Schema::table('lead_refunds', fn (Blueprint $t) => $t->text('remarks')->nullable());
        [$accounts] = $this->fixture(UserType::ACCOUNTS_EXECUTIVE);
        $refund = $this->legacyRefund('30000', '30000', 2);
        $remove = fn () => $this->actingAs($accounts)
            ->deleteJson(route('admin.refunds.delete-proof', $refund), ['remarks' => 'Re-uploading clearer proof']);

        $before = (array) DB::table('lead_refunds')->where('id', $refund)->first();
        $remove()->assertStatus(409)->assertJsonPath('success', false);
        $this->assertEquals($before, (array) DB::table('lead_refunds')->where('id', $refund)->first());

        DB::table('lead_refunds')->where('id', $refund)->update(['status' => 1]);
        $remove()->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('lead_refunds', ['id' => $refund, 'status' => 1, 'refund_proof' => null, 'remarks' => 'Re-uploading clearer proof']);
    }

    /* ---------- Assessed / Paid / Outstanding / Status everywhere ---------- */

    private function surfaces(): array
    {
        $workflow = app(\App\Services\Rides\CustomerRefundWorkflowService::class);
        $refund = \App\Models\LeadRefund::with('leadFollowup')->orderByDesc('created_at')->firstOrFail();
        $position = $workflow->positionFor($refund);
        $ride = app(RideRefundStatusService::class)->forLeadIds(collect([$this->ride->lead_id]))[$this->ride->lead_id]['customer'];
        $client = (object) ['name' => 'Client', 'email' => 'c@example.test', 'address' => 'Addr', 'contact_number' => '9876543210', 'alternate_number' => null];
        $html = view('admin.account.refunds.refund-invoice-preview', ['refund' => $refund, 'is_pdf' => false, 'refundData' => [
            'refund' => $refund, 'client' => $client, 'service_names' => '', 'extra_service_names' => '',
            'ride' => ['from_date' => '-', 'to_date' => '-', 'duration' => '-', 'from_place' => '-', 'to_place' => '-'],
            'all_rides' => [], 'original_invoice' => null, 'voucher' => null, 'refund_date' => '03-11-2026',
            'refund_invoice_id' => 'REF-2026-0001', 'position' => $position,
        ]])->render();

        return [$position, $ride, $html];
    }

    private function assertSurfaces(float $assessed, float $paid, float $outstanding, string $status): void
    {
        [$position, $ride, $html] = $this->surfaces();
        $this->assertSame([$assessed, $paid, $outstanding, $status],
            [(float) $position['assessed'], (float) $position['paid'], (float) $position['outstanding'], $position['status']], 'shared position');
        $this->assertSame([$assessed, $paid, $outstanding, $status],
            [(float) $ride['assessed'], (float) $ride['paid'], (float) $ride['outstanding'], $ride['label']], 'Ride Status');
        $this->assertSame($outstanding, (float) $ride['due']);
        foreach ([$assessed, $paid, $outstanding] as $amount) {
            $this->assertStringContainsString(number_format($amount, 2), $html, 'refund invoice');
        }
        $this->assertStringContainsString($status, $html);
        $this->assertStringContainsString('Refund Authorized (Assessed)', $html);
    }

    public function test_refund_figures_are_distinct_and_identical_across_surfaces(): void
    {
        Storage::fake('public');
        $reversible = $this->thirtyFiveThousandPaid();
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '10000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk()->assertJsonPath('settlement.refund_due', '25000.00');

        // Unpaid: the assessment is not cash.
        $this->assertSurfaces(25000.0, 0.0, 25000.0, 'Refund Pending');
        // Partial historical installment.
        $legacy = $this->legacyPartialRefund('10000.00');
        $this->assertSurfaces(25000.0, 10000.0, 15000.0, 'Partially Refunded');
        // Corrected installment: not cash.
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.correct-payment', $this->ride->id), [
                'transaction_id' => $legacy->id, 'reason' => 'Wrong account corrected',
            ])->assertOk();
        $this->assertSurfaces(25000.0, 0.0, 25000.0, 'Refund Pending');
        // Customer payment reversed after assessment: stale.
        DB::table('customer_payment_reversals')->insert(['id' => (string) Str::uuid(), 'payment_audit_id' => $reversible]);
        $this->assertSurfaces(25000.0, 0.0, 25000.0, 'Reassessment Required');
        // Reassessed on 25,000 cash and paid in full: completed.
        $this->actingAs($this->operationsUser)
            ->postJson(route('admin.rides.customer-refund.two-step.assessment', $this->ride->id), [
                'cancellation_amount' => '10000.00', 'reason' => 'Cancelled by customer',
            ])->assertOk()->assertJsonPath('settlement.refund_due', '15000.00');
        $this->decide();
        $this->refundPayment('15000.00')->assertOk();
        $this->assertSurfaces(15000.0, 15000.0, 0.0, 'Refunded');
    }

    public function test_legacy_refund_figures_never_treat_processing_as_paid(): void
    {
        $refund = $this->legacyRefund('30000', '25000', 1);
        $this->assertSurfaces(25000.0, 0.0, 25000.0, 'Refund Processing');
        DB::table('lead_refunds')->where('id', $refund)->update(['status' => 0]);
        $this->assertSurfaces(25000.0, 0.0, 25000.0, 'Refund Pending');
        DB::table('lead_refunds')->where('id', $refund)->update(['status' => 2]);
        $this->assertSurfaces(25000.0, 25000.0, 0.0, 'Refunded');
        // Open legacy refund whose cash later fell below its assessment: stale.
        DB::table('lead_refunds')->where('id', $refund)->update(['status' => 1]);
        DB::table('payment_audit_trail')->update(['paid_amount' => 20000]);
        $this->assertSurfaces(25000.0, 0.0, 25000.0, 'Reassessment Required');
    }

    private function fixture(string $role): array
    {
        $type = UserType::create(['id' => (string) Str::uuid(), 'user_type' => $role]);
        $user = User::create([
            'name' => $role . ' Tester', 'email' => Str::uuid() . '@example.test',
            'password' => bcrypt('secret'), 'user_type_id' => $type->id, 'status' => 1,
        ]);
        $lead = Lead::create(['id' => (string) Str::uuid()]);
        $followup = LeadFollowup::create([
            'id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'status' => LeadFollowup::STATUS_CANCELLED,
        ]);
        $ride = LeadRide::withoutEvents(fn () => LeadRide::create([
            'id' => (string) Str::uuid(), 'lead_id' => $lead->id,
        ]));
        DB::table('payment_audit_trail')->insert([
            'id' => (string) Str::uuid(), 'lead_followup_id' => $followup->id,
            'payment_status' => 1, 'paid_amount' => 30000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$user, $ride];
    }

    private function schema(): void
    {
        Schema::create('user_types', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('user_type');
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->string('name'); $t->string('email'); $t->string('password');
            $t->uuid('user_type_id')->nullable(); $t->boolean('status')->default(true); $t->rememberToken(); $t->timestamps();
        });
        Schema::create('leads', function (Blueprint $t) { $t->uuid('id')->primary(); $t->timestamps(); });
        Schema::create('lead_followups', function (Blueprint $t) { $t->uuid('id')->primary(); $t->uuid('lead_id'); $t->integer('status'); $t->timestamp('next_followup_date')->nullable(); $t->timestamps(); });
        Schema::create('lead_rides', function (Blueprint $t) { $t->uuid('id')->primary(); $t->uuid('lead_id'); $t->timestamps(); });
        Schema::create('payment_audit_trail', function (Blueprint $t) { $t->uuid('id')->primary(); $t->uuid('lead_followup_id'); $t->string('payment_status'); $t->decimal('paid_amount', 14, 2); $t->timestamps(); });
        Schema::create('lead_vendor_payments', function (Blueprint $t) { $t->uuid('id')->primary(); $t->uuid('lead_id'); $t->timestamps(); });
        Schema::create('lead_refunds', function (Blueprint $t) { $t->uuid('id')->primary(); $t->uuid('lead_followup_id'); $t->decimal('original_amount', 14, 2)->nullable(); $t->decimal('refund_amount', 14, 2)->nullable(); $t->string('refund_type')->nullable(); $t->date('refund_date')->nullable(); $t->text('refund_reason')->nullable(); $t->string('refund_proof')->nullable(); $t->integer('status')->default(0); $t->timestamps(); });
        Schema::table('lead_refunds', function (Blueprint $t) {
            $t->string('approval_status')->nullable();
            $t->uuid('approval_decided_by')->nullable();
            $t->timestamp('approval_decided_at')->nullable();
            $t->text('approval_note')->nullable();
        });
        Schema::create('customer_refund_settlements', function (Blueprint $t) { $t->uuid('id')->primary(); $t->uuid('lead_id')->unique(); $t->uuid('lead_followup_id'); $t->uuid('lead_refund_id')->unique(); $t->decimal('approved_paid', 14, 2); $t->decimal('cancellation_amount', 14, 2); $t->decimal('refund_due', 14, 2); $t->text('reason'); $t->uuid('assessed_by'); $t->timestamp('assessed_at'); $t->timestamps(); });
        Schema::create('customer_refund_transactions', function (Blueprint $t) { $t->uuid('id')->primary(); $t->uuid('settlement_id'); $t->uuid('request_id')->unique(); $t->decimal('amount', 14, 2); $t->string('refund_type'); $t->date('refund_date'); $t->string('refund_proof'); $t->text('remarks')->nullable(); $t->uuid('created_by'); $t->timestamp('reversed_at')->nullable(); $t->uuid('reversed_by')->nullable(); $t->text('reversal_reason')->nullable(); $t->timestamps(); });
    }
}
