<?php

namespace Tests\Feature;

use App\Http\Controllers\CustomerPaymentDeletionController;
use App\Http\Controllers\CustomerPaymentReversalController;
use App\Http\Controllers\PaymentReviewController;
use App\Models\CustomerPaymentReversal;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\User;
use App\Models\UserType;
use App\Services\CustomerPaymentReversalService;
use App\Services\EffectiveCustomerPayments;
use App\Services\LeadStatusTransitionService;
use App\Services\Payments\EffectivePaymentStatusResolver;
use App\Support\PaymentApprovalAccess;
use App\Support\PaymentDeletionAccess;
use App\Support\PaymentReversalPresenter;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * T-064 Delete Payment (View Lead -> Payment History), kept separate from the
 * existing Reverse Payment; effective payment status resolver for leads with
 * a reversed or deleted installment. Isolated in-memory SQLite fixture.
 */
class CustomerPaymentDeletionTest extends LeadListFixtureTestCase
{
    private const ALL_ROLES = [
        UserType::SUPER_ADMIN, UserType::OWNER, UserType::ADMIN,
        UserType::SENIOR_OPERATIONS_MANAGER, UserType::OPERATIONS_MANAGER, UserType::OPERATIONS_EXECUTIVE,
        UserType::SENIOR_ACCOUNTS_MANAGER, UserType::ACCOUNTS_MANAGER, UserType::ACCOUNTS_EXECUTIVE,
        UserType::HR, UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER, UserType::SALES_EXECUTIVE,
    ];

    /** Existing Reverse Payment authority = payment approval authority (restored pre-T-064). */
    private const REVERSERS = [UserType::SUPER_ADMIN, UserType::OWNER, UserType::ADMIN,
        UserType::SENIOR_OPERATIONS_MANAGER, UserType::OPERATIONS_MANAGER, UserType::OPERATIONS_EXECUTIVE,
        UserType::SENIOR_ACCOUNTS_MANAGER, UserType::ACCOUNTS_MANAGER, UserType::ACCOUNTS_EXECUTIVE];

    private const PAID_SALES_STATUSES = [LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
        LeadFollowup::STATUS_SALES_FOLLOW_UP, LeadFollowup::STATUS_CLOSE_FOLLOW_UP];
    private const UNPAID_SALES_STATUSES = [LeadFollowup::STATUS_ACTIVE, LeadFollowup::STATUS_CANCELLED,
        LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED];

    /** @var array<string, User> */
    private array $roles = [];
    private string $followup;
    /** @var string[] four approved ₹10,000 installments */
    private array $audits = [];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('lead_followups', function (Blueprint $t) {
            $t->decimal('total_amount', 15, 2)->nullable(); $t->boolean('pricing_revision')->nullable();
            $t->string('payment_method')->nullable(); $t->date('paid_date')->nullable();
            $t->text('service_ids')->nullable(); $t->text('extra_service_ids')->nullable();
        });
        Schema::table('payment_audit_trail', function (Blueprint $t) {
            $t->dateTime('paid_date')->nullable(); $t->string('payment_method')->nullable(); $t->text('narration')->nullable();
            $t->string('payment_reference')->nullable(); $t->string('created_by')->nullable(); $t->timestamps();
        });
        Schema::create('customer_payment_reversals', function (Blueprint $t) {
            $t->string('id')->primary(); $t->string('payment_audit_id')->unique(); $t->string('lead_id');
            $t->decimal('amount', 15, 2); $t->text('reason'); $t->string('actor_id'); $t->string('reference')->unique();
            $t->timestamp('created_at')->nullable(); $t->text('context')->nullable();
        });
        Schema::create('vouchers', function (Blueprint $t) { $t->string('id')->primary(); $t->string('lead_id'); $t->timestamps(); });

        foreach (self::ALL_ROLES as $role) {
            $id = 'role-' . Str::slug($role);
            DB::table('user_types')->insert(['id' => $id, 'user_type' => $role]);
            $user = new User(['name' => $role . ' User', 'user_type_id' => $id, 'status' => 1]); $user->id = 'u-' . Str::slug($role); $user->save();
            $this->roles[$role] = $user;
        }

        // ₹40,000 booking, latest business follow-up = Partial Payment Received.
        $this->followup = (string) Str::uuid();
        DB::table('lead_followups')->insert(['id' => $this->followup, 'lead_id' => 'a', 'status' => LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
            'total_amount' => 40000, 'created_at' => '2026-10-20 10:00:00', 'updated_at' => '2026-10-20 10:00:00']);
        foreach (['2026-10-05', '2026-10-25', '2026-11-05', '2026-11-20'] as $i => $date) {
            $this->audits[$i] = $this->addApprovedAudit(10000, $date, 1, null, 'GW-' . ($i + 1));
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function addApprovedAudit(int $amount, string $date, int $status = 1, ?string $followup = null, ?string $reference = null): string
    {
        $audit = (string) Str::uuid();
        DB::table('payment_audit_trail')->insert(['id' => $audit, 'lead_followup_id' => $followup ?? $this->followup, 'payment_status' => $status,
            'paid_amount' => $amount, 'paid_date' => $date, 'payment_method' => 'UPI', 'payment_reference' => $reference,
            'created_at' => $date, 'updated_at' => $date]);
        return $audit;
    }

    private function superAdmin(): User
    {
        return $this->roles[UserType::SUPER_ADMIN];
    }

    private function leadA(): Lead
    {
        return (new Lead())->forceFill(['id' => 'a']);
    }

    private function postRequest(User $user, string $uri, array $data): Request
    {
        $request = Request::create($uri, 'POST', $data);
        $request->setUserResolver(fn () => $user); auth()->setUser($user); app()->instance('request', $request);
        return $request;
    }

    private function deletePayment(User $user, string $audit, string $reason = 'Wrongly approved payment removed', ?string $reference = null)
    {
        $request = $this->postRequest($user, '/admin/payments/' . $audit . '/delete', ['reason' => $reason, 'reference' => $reference ?? (string) Str::uuid()]);
        return (new CustomerPaymentDeletionController())->store($request, $audit, app(CustomerPaymentReversalService::class));
    }

    private function reverse(User $user, string $audit, string $reason = 'Wrong approval reversed by test')
    {
        $request = $this->postRequest($user, '/admin/payments/' . $audit . '/reverse', ['reason' => $reason, 'reference' => (string) Str::uuid()]);
        return (new CustomerPaymentReversalController())->store($request, $audit, app(CustomerPaymentReversalService::class));
    }

    private function expectStatus(int $status, callable $call, string $message): HttpException
    {
        try {
            $call();
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode(), $message);
            return $e;
        }
        $this->fail($message . ': no HTTP error');
    }

    private function cash(): float
    {
        return app(EffectiveCustomerPayments::class)->approvedForLead('a');
    }

    private function label(): string
    {
        return app(LeadStatusTransitionService::class)->displayedBusinessStatusLabel($this->leadA());
    }

    // ------------------------------------------------------------------
    // Authorization: Super Admin only, Owner explicitly excluded
    // ------------------------------------------------------------------

    public function test_delete_route_uses_the_dedicated_gate_and_no_role_alias(): void
    {
        $route = Route::getRoutes()->getByName('admin.customer-payments.delete');
        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $middleware = $route->gatherMiddleware();
        $this->assertContains('can:' . PaymentDeletionAccess::GATE, $middleware);
        $this->assertEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'role:')),
            'a role: middleware would admit Owner through the Super Admin alias');
    }

    public function test_all_13_roles_delete_authorization_matrix_at_helper_gate_controller_and_service(): void
    {
        $this->assertCount(13, self::ALL_ROLES);
        foreach (self::ALL_ROLES as $role) {
            $user = $this->roles[$role];
            $allowed = $role === UserType::SUPER_ADMIN;
            $this->assertSame($allowed, PaymentDeletionAccess::allows($user), "$role helper");
            $this->assertSame($allowed, Gate::forUser($user)->allows(PaymentDeletionAccess::GATE), "$role gate");
            if ($allowed) {
                continue;
            }
            $this->expectStatus(403, fn () => $this->deletePayment($user, $this->audits[0]), "$role controller");
            $this->expectStatus(403, fn () => app(CustomerPaymentReversalService::class)
                ->delete($this->audits[0], $user, 'Direct service call by test', (string) Str::uuid()), "$role service");
        }
        $this->assertSame(0, DB::table('customer_payment_reversals')->count());
        $this->assertSame(200, $this->deletePayment($this->superAdmin(), $this->audits[0])->getStatusCode());
    }

    public function test_owner_is_explicitly_denied_even_though_owner_aliases_super_admin(): void
    {
        $owner = $this->roles[UserType::OWNER];
        $this->assertSame(UserType::SUPER_ADMIN, $owner->authorizationRole(), 'precondition: Owner aliases Super Admin elsewhere');
        $this->assertTrue(PaymentApprovalAccess::allows($owner), 'Owner keeps approval and Reverse Payment rights');
        $this->assertFalse(PaymentDeletionAccess::allows($owner));
        $this->assertFalse(Gate::forUser($owner)->allows(PaymentDeletionAccess::GATE));

        // Through the real HTTP stack (auth, active user, gate middleware).
        $this->actingAs($owner)->postJson('/admin/payments/' . $this->audits[0] . '/delete',
            ['reason' => 'Owner tries to delete payment', 'reference' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->roles[UserType::ADMIN])->postJson('/admin/payments/' . $this->audits[0] . '/delete',
            ['reason' => 'Admin tries to delete payment', 'reference' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame(0, DB::table('customer_payment_reversals')->count());
        $this->actingAs($this->superAdmin())->postJson('/admin/payments/' . $this->audits[0] . '/delete',
            ['reason' => 'Super Admin deletes wrong payment', 'reference' => (string) Str::uuid()])->assertOk();
        $this->assertSame(1, DB::table('customer_payment_reversals')->count());
    }

    public function test_inactive_super_admin_cannot_delete(): void
    {
        $admin = $this->superAdmin();
        $admin->status = 0; $admin->save();
        $this->assertFalse(PaymentDeletionAccess::allows($admin->fresh()));
        $this->expectStatus(403, fn () => app(CustomerPaymentReversalService::class)
            ->delete($this->audits[0], $admin->fresh(), 'Inactive direct service call', (string) Str::uuid()), 'inactive service');
        $this->assertFalse(PaymentDeletionAccess::allows(null));
        $this->assertSame(0, DB::table('customer_payment_reversals')->count());
    }

    // ------------------------------------------------------------------
    // Audit, duplicates and mutual exclusion with Reverse Payment
    // ------------------------------------------------------------------

    public function test_delete_keeps_the_original_approval_and_records_a_full_audit(): void
    {
        Carbon::setTestNow('2026-12-11 15:30:00');
        $before = (array) DB::table('payment_audit_trail')->where('id', $this->audits[1])->first();
        $data = $this->deletePayment($this->superAdmin(), $this->audits[1], 'Duplicate approval of GW-2')->getData(true);

        $this->assertEquals($before, (array) DB::table('payment_audit_trail')->where('id', $this->audits[1])->first(), 'no physical change');
        $row = CustomerPaymentReversal::where('payment_audit_id', $this->audits[1])->firstOrFail();
        $this->assertTrue($row->isDeletion());
        $this->assertSame('deletion', $row->context['action']);
        $this->assertSame(UserType::SUPER_ADMIN, $row->context['actor_role']);
        $this->assertSame('GW-2', $row->context['original_payment_reference']);
        $this->assertSame($this->superAdmin()->id, $row->actor_id);
        $this->assertSame('Duplicate approval of GW-2', $row->reason);
        $this->assertEquals(10000, $row->amount);
        $this->assertSame('2026-12-11 15:30:00', $row->created_at->format('Y-m-d H:i:s'));
        $this->assertSame($row->id, $data['deletion_id']);
        $this->assertEquals([30000, 40000, 10000, 0], [$data['effective_approved'], $data['booking_amount'], $data['pending'], $data['excess']]);
    }

    public function test_duplicate_delete_reverse_after_delete_and_delete_after_reverse_are_rejected(): void
    {
        $this->deletePayment($this->superAdmin(), $this->audits[0]);
        $e = $this->expectStatus(409, fn () => $this->deletePayment($this->superAdmin(), $this->audits[0]), 'duplicate delete');
        $this->assertStringContainsString('already been deleted', $e->getMessage());
        $e = $this->expectStatus(409, fn () => $this->reverse($this->roles[UserType::ACCOUNTS_MANAGER], $this->audits[0]), 'reverse after delete');
        $this->assertStringContainsString('deleted and cannot be reversed', $e->getMessage());

        $this->reverse($this->roles[UserType::ACCOUNTS_MANAGER], $this->audits[1]);
        $e = $this->expectStatus(409, fn () => $this->deletePayment($this->superAdmin(), $this->audits[1]), 'delete after reverse');
        $this->assertStringContainsString('already been reversed', $e->getMessage());

        $this->assertSame(2, DB::table('customer_payment_reversals')->count(), 'one ledger row per installment');
        $this->assertEquals(20000, $this->cash(), 'no double deduction');
    }

    public function test_reference_reuse_client_amount_short_reason_and_ineligible_payments_are_rejected(): void
    {
        $reference = (string) Str::uuid();
        $this->deletePayment($this->superAdmin(), $this->audits[0], 'First deletion with reference', $reference);
        $this->expectStatus(409, fn () => $this->deletePayment($this->superAdmin(), $this->audits[1], 'Second deletion same reference', $reference), 'reference reuse');

        $request = $this->postRequest($this->superAdmin(), '/x', ['reason' => 'Partial delete attempt', 'reference' => (string) Str::uuid(), 'amount' => 1]);
        try { (new CustomerPaymentDeletionController())->store($request, $this->audits[1], app(CustomerPaymentReversalService::class)); $this->fail('amount accepted'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('amount', $e->errors()); }
        try { $this->deletePayment($this->superAdmin(), $this->audits[1], 'too short'); $this->fail('short reason accepted'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('reason', $e->errors()); }

        foreach ([2, 3, 4] as $status) {
            DB::table('payment_audit_trail')->where('id', $this->audits[1])->update(['payment_status' => $status]);
            $this->expectStatus(422, fn () => $this->deletePayment($this->superAdmin(), $this->audits[1]), "status $status");
        }
        $zero = $this->addApprovedAudit(0, '2026-11-25');
        $this->expectStatus(422, fn () => $this->deletePayment($this->superAdmin(), $zero), 'zero amount');
        $this->assertSame(1, DB::table('customer_payment_reversals')->count());
    }

    // ------------------------------------------------------------------
    // Existing Reverse Payment restored (pre-T-064 behaviour)
    // ------------------------------------------------------------------

    public function test_reverse_payment_is_restored_for_the_nine_approval_roles_and_denied_to_others(): void
    {
        $this->assertSame(['role:ADMIN_ROLES,ACCOUNTS_ROLES,OPERATIONS_ROLES,OWNER'], collect(Route::getRoutes()
            ->getByName('admin.customer-payments.reverse')->gatherMiddleware())
            ->filter(fn ($m) => is_string($m) && str_starts_with($m, 'role:'))->values()->all());
        foreach (self::ALL_ROLES as $role) {
            $user = $this->roles[$role];
            $allowed = in_array($role, self::REVERSERS, true);
            $this->assertSame($allowed, PaymentApprovalAccess::allows($user), $role);
            $audit = $this->addApprovedAudit(100, '2026-11-26');
            if ($allowed) {
                $this->assertSame(200, $this->reverse($user, $audit)->getStatusCode(), $role);
                $row = CustomerPaymentReversal::where('payment_audit_id', $audit)->firstOrFail();
                $this->assertFalse($row->isDeletion(), "$role reversal is not a deletion");
                $this->assertArrayNotHasKey('action', $row->context);
            } else {
                $this->expectStatus(403, fn () => $this->reverse($user, $audit), "$role reverse");
            }
        }
        $this->assertSame(count(self::REVERSERS), DB::table('customer_payment_reversals')->count());
    }

    public function test_reverse_payment_is_not_blocked_by_customer_refunds_but_delete_is(): void
    {
        Schema::create('customer_refund_settlements', function (Blueprint $t) { $t->string('id')->primary(); $t->string('lead_id'); });
        Schema::create('lead_refunds', function (Blueprint $t) {
            $t->string('id')->primary(); $t->string('lead_followup_id'); $t->integer('status')->nullable(); $t->string('approval_status')->nullable();
            $t->string('refund_proof')->nullable(); $t->dateTime('refund_date')->nullable(); $t->string('refund_invoice_id')->nullable();
        });
        $assertDeleteBlocked = function (string $case) {
            $e = $this->expectStatus(409, fn () => $this->deletePayment($this->superAdmin(), $this->audits[0]), $case);
            $this->assertStringContainsString('customer refund', $e->getMessage(), $case);
            $this->assertFalse(DB::table('customer_payment_reversals')->where('payment_audit_id', $this->audits[0])->exists(), $case);
        };

        DB::table('customer_refund_settlements')->insert(['id' => 's1', 'lead_id' => 'a']);
        $assertDeleteBlocked('two-step settlement (from assessment onward)');
        // Existing Reverse Payment keeps its pre-T-064 behaviour: no refund restriction.
        $this->assertSame(200, $this->reverse($this->roles[UserType::ACCOUNTS_EXECUTIVE], $this->audits[3])->getStatusCode());
        DB::table('customer_refund_settlements')->delete();

        DB::table('lead_refunds')->insert(['id' => 'r1', 'lead_followup_id' => $this->followup, 'status' => 1, 'approval_status' => 'pending']);
        $assertDeleteBlocked('partly processed legacy refund');
        DB::table('lead_refunds')->where('id', 'r1')->update(['status' => 2]);
        $assertDeleteBlocked('completed legacy refund');
        DB::table('lead_refunds')->where('id', 'r1')->update(['status' => 0, 'approval_status' => 'approved']);
        $assertDeleteBlocked('approved unpaid legacy refund');

        // Approved 2026-12-11: an unresolved pending legacy refund also blocks Delete Payment.
        DB::table('lead_refunds')->where('id', 'r1')->update(['status' => 0, 'approval_status' => 'pending']);
        $assertDeleteBlocked('pending legacy refund awaiting approval');
        DB::table('lead_refunds')->where('id', 'r1')->update(['status' => 0, 'approval_status' => null]);
        $assertDeleteBlocked('pending legacy refund created before approval tracking');
        $this->assertSame(200, $this->reverse($this->roles[UserType::ACCOUNTS_EXECUTIVE], $this->audits[2])->getStatusCode(),
            'Reverse Payment is still not restricted by a pending legacy refund');

        // Confirmed 2026-12-11: a rejected refund with payment evidence still blocks.
        foreach ([['refund_proof' => 'refunds/proof.pdf'], ['refund_date' => '2026-11-03 00:00:00'], ['refund_invoice_id' => 'REF-2026-0001']] as $evidence) {
            DB::table('lead_refunds')->where('id', 'r1')->update($evidence + ['status' => 0, 'approval_status' => 'rejected',
                'refund_proof' => null, 'refund_date' => null, 'refund_invoice_id' => null]);
            $assertDeleteBlocked('rejected legacy refund with '.array_key_first($evidence));
        }

        // A rejected, unpaid legacy request (no proof, date or invoice) and other leads' refunds do not block.
        DB::table('lead_refunds')->where('id', 'r1')->update(['status' => 0, 'approval_status' => 'rejected',
            'refund_proof' => null, 'refund_date' => null, 'refund_invoice_id' => null]);
        DB::table('customer_refund_settlements')->insert(['id' => 's2', 'lead_id' => 'b']);
        $this->assertSame(200, $this->deletePayment($this->superAdmin(), $this->audits[0])->getStatusCode());
        $this->assertSame(1, DB::table('lead_refunds')->count(), 'refund records untouched');
        $this->assertSame(1, (int) DB::table('lead_refunds')->value('status') + 1, 'refund status not modified');
    }

    // ------------------------------------------------------------------
    // Financial scenarios
    // ------------------------------------------------------------------

    public function test_four_installments_one_deleted_three_unchanged_then_all_deleted(): void
    {
        $originals = DB::table('payment_audit_trail')->whereIn('id', $this->audits)->get()->keyBy('id')->map(fn ($row) => (array) $row);
        $this->assertEquals(40000, $this->cash());

        $data = $this->deletePayment($this->superAdmin(), $this->audits[2])->getData(true);
        $this->assertEquals([30000, 10000], [$data['effective_approved'], $data['pending']]);
        foreach ([0, 1, 3] as $i) {
            $this->assertFalse(DB::table('customer_payment_reversals')->where('payment_audit_id', $this->audits[$i])->exists());
        }
        $this->assertCount(3, LeadFollowup::findOrFail($this->followup)->paymentAuditTrail()->get(), 'three remain effective');
        $this->assertSame(4, PaymentAuditTrail::withReversed()->where('lead_followup_id', $this->followup)->count(), 'all four retained');

        $expected = [0 => [20000, 20000], 1 => [10000, 30000], 3 => [0, 40000]];
        foreach ($expected as $i => [$cash, $pending]) {
            $data = $this->deletePayment($this->superAdmin(), $this->audits[$i])->getData(true);
            $this->assertEquals([$cash, $pending], [$data['effective_approved'], $data['pending']], "after deleting #$i");
        }
        foreach ($this->audits as $audit) {
            $this->assertEquals($originals[$audit], (array) DB::table('payment_audit_trail')->where('id', $audit)->first());
        }
        $this->assertEquals(40000, LeadFollowup::latestPricingSnapshot('a')->total_amount, 'Total Customer Amount preserved');
    }

    public function test_mixed_reverse_and_delete_never_double_deduct_and_new_payment_counts(): void
    {
        $this->reverse($this->roles[UserType::ACCOUNTS_MANAGER], $this->audits[0]);
        $this->deletePayment($this->superAdmin(), $this->audits[1]);
        $this->assertEquals(20000, $this->cash());
        $this->assertEquals(20000, app(EffectiveCustomerPayments::class)->approvedTotalsByLead(collect(['a']))->get('a'));

        // Pending submission never counts; a later approval counts normally.
        $this->addApprovedAudit(5000, '2026-12-01', PaymentAuditTrail::STATUS_PARTIAL_PAYMENT_RECEIVED_SUBMITTED);
        $this->addApprovedAudit(15000, '2026-12-02');
        $this->assertEquals(35000, $this->cash());
    }

    public function test_deletion_is_booked_in_the_deletion_month_and_reconciles(): void
    {
        $service = app(EffectiveCustomerPayments::class);
        Carbon::setTestNow('2026-12-11 11:00:00');
        $this->deletePayment($this->superAdmin(), $this->audits[0]); // paid 2026-10-05, deleted in December

        $this->assertEquals(20000, $service->cashForPeriod('2026-10-01', '2026-11-01'), 'October collections not rewritten');
        $this->assertEquals(20000, $service->cashForPeriod('2026-11-01', '2026-12-01'), 'November unchanged');
        $this->assertEquals(-10000, $service->cashForPeriod('2026-12-01', '2027-01-01'), 'correction booked in December');
        $this->assertEquals($this->cash(), $service->cashForPeriod('2026-10-01', '2027-01-01'), 'periods reconcile to the current balance');

        // Financial-year boundary: paid in FY 2026-27 (March), deleted in FY 2027-28 (April).
        $march = $this->addApprovedAudit(7000, '2027-03-20');
        Carbon::setTestNow('2027-04-02 09:00:00');
        $this->deletePayment($this->superAdmin(), $march);
        $this->assertEquals(7000, $service->cashForPeriod('2027-03-01', '2027-04-01'), 'previous FY month keeps the receipt');
        $this->assertEquals(-7000, $service->cashForPeriod('2027-04-01', '2027-05-01'), 'correction in the new FY');
        // FY 2026-27 = 40,000 + 7,000 receipts - 10,000 December correction; the April deletion is not in it.
        $this->assertEquals(40000 + 7000 - 10000, $service->cashForPeriod('2026-04-01', '2027-04-01'), 'FY 2026-27 total unchanged by the April deletion');
        $this->assertEquals($this->cash(), $service->cashForPeriod('2026-04-01', '2028-04-01'), 'all periods reconcile');
        $this->assertEquals(30000, $this->cash());
    }

    // ------------------------------------------------------------------
    // History labels: Deleted vs Reversed
    // ------------------------------------------------------------------

    public function test_history_shows_deleted_and_reversed_distinctly_and_legacy_rows_stay_reversals(): void
    {
        $this->deletePayment($this->superAdmin(), $this->audits[0], 'Deleted for history check');
        $this->reverse($this->roles[UserType::OWNER], $this->audits[1], 'Reversed for history check');
        // A historical reversal row written before T-064 has no action marker.
        DB::table('customer_payment_reversals')->insert(['id' => (string) Str::uuid(), 'payment_audit_id' => $this->audits[2], 'lead_id' => 'a',
            'amount' => 10000, 'reason' => 'Legacy reversal row', 'actor_id' => $this->superAdmin()->id, 'reference' => (string) Str::uuid(),
            'created_at' => '2026-11-30 10:00:00', 'context' => json_encode(['actor_role' => UserType::ADMIN])]);

        auth()->setUser($this->roles[UserType::ACCOUNTS_EXECUTIVE]);
        $history = collect((new PaymentReviewController())->show($this->followup)->getData(true)['paymentHistory'])->keyBy('payment_audit_id');
        $this->assertTrue($history[$this->audits[0]]['reversed']);
        $this->assertTrue($history[$this->audits[0]]['deleted']);
        $this->assertSame('Deleted for history check', $history[$this->audits[0]]['reversal_reason']);
        $this->assertSame(UserType::SUPER_ADMIN, $history[$this->audits[0]]['reversed_by_role']);
        $this->assertTrue($history[$this->audits[1]]['reversed']);
        $this->assertFalse($history[$this->audits[1]]['deleted']);
        $this->assertFalse($history[$this->audits[2]]['deleted'], 'legacy row without marker stays a reversal');
        $this->assertFalse($history[$this->audits[0]]['can_reverse'], 'deleted row never offers Reverse');
        $this->assertTrue($history[$this->audits[3]]['can_reverse'], 'approvers still see Reverse on effective rows');

        $details = PaymentReversalPresenter::details(PaymentAuditTrail::withReversed()->findOrFail($this->audits[0]));
        $this->assertTrue($details['deleted']);
    }

    // ------------------------------------------------------------------
    // Effective payment status resolver (affected leads only)
    // ------------------------------------------------------------------

    public function test_resolver_labels_follow_remaining_payments_for_affected_leads_only(): void
    {
        $resolver = app(EffectivePaymentStatusResolver::class);
        $followupsBefore = DB::table('lead_followups')->where('lead_id', 'a')->count();
        $this->assertSame('Partial Payment Received', $this->label(), 'stored label before any correction');
        $this->assertFalse($resolver->isAffected('a'));

        // Stored "Full" with full receipts: unaffected lead keeps its stored label.
        DB::table('lead_followups')->where('id', $this->followup)->update(['status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED]);
        $this->assertSame('Full Payment Received', $this->label());

        $this->deletePayment($this->superAdmin(), $this->audits[0]);
        $this->assertTrue($resolver->isAffected('a'));
        $this->assertSame('Partial Payment Received', $this->label(), '30k of 40k remains');
        $this->reverse($this->roles[UserType::ACCOUNTS_MANAGER], $this->audits[1]);
        $this->deletePayment($this->superAdmin(), $this->audits[2]);
        $this->assertSame('Partial Payment Received', $this->label(), '10k remains');
        $this->deletePayment($this->superAdmin(), $this->audits[3]);
        $this->assertSame(EffectivePaymentStatusResolver::PAYMENT_VOIDED_LABEL, $this->label(), 'all approved payments removed');

        // Stored follow-up never rewritten, no follow-up created.
        $this->assertSame(LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, (int) DB::table('lead_followups')->where('id', $this->followup)->value('status'));
        $this->assertSame($followupsBefore, DB::table('lead_followups')->where('lead_id', 'a')->count());

        // A new approval restores the effective Full status.
        $this->addApprovedAudit(40000, '2026-12-05');
        $this->assertSame('Full Payment Received', $this->label());

        // Unaffected lead b: stored Approved stays "Approved".
        DB::table('lead_followups')->insert(['id' => 'b-paid', 'lead_id' => 'b', 'status' => LeadFollowup::STATUS_APPROVED,
            'total_amount' => 5000, 'created_at' => '2026-10-20', 'updated_at' => '2026-10-20']);
        $this->assertSame('Approved', app(LeadStatusTransitionService::class)->displayedBusinessStatusLabel((new Lead())->forceFill(['id' => 'b'])));
    }

    public function test_resolver_preserves_cancelled_ride_completed_and_zero_amount_rules(): void
    {
        foreach ($this->audits as $audit) {
            $this->deletePayment($this->superAdmin(), $audit);
        }
        $this->assertSame(EffectivePaymentStatusResolver::PAYMENT_VOIDED_LABEL, $this->label());

        foreach ([LeadFollowup::STATUS_CANCELLED => 'Cancelled', LeadFollowup::STATUS_RIDE_COMPLETED => 'Ride Completed',
                     LeadFollowup::STATUS_RESCHEDULED => 'Rescheduled'] as $status => $label) {
            DB::table('lead_followups')->where('id', $this->followup)->update(['status' => $status]);
            $this->assertSame($label, $this->label(), "$label is a lifecycle status and is never changed");
        }

        // Zero total with a remaining receipt follows the existing rule (Partial, never Full).
        DB::table('lead_followups')->where('id', $this->followup)->update(['status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED, 'total_amount' => 0]);
        $this->addApprovedAudit(500, '2026-12-06');
        $this->assertSame('Partial Payment Received', $this->label());
    }

    public function test_status_filter_uses_effective_status_for_affected_leads_only(): void
    {
        DB::table('lead_followups')->insert(['id' => 'b-full', 'lead_id' => 'b', 'status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
            'total_amount' => 5000, 'created_at' => '2026-10-20', 'updated_at' => '2026-10-20']);
        DB::table('lead_followups')->where('id', $this->followup)->update(['status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED]);
        $ids = function (int $status): array {
            $query = Lead::query();
            app(LeadStatusTransitionService::class)->filterLatestActivity($query, (string) $status);
            return $query->orderBy('id')->pluck('id')->all();
        };
        $this->assertSame(['a', 'b'], $ids(3), 'unaffected: stored filter');
        $this->assertSame([], $ids(4));
        $activeBefore = $ids(LeadFollowup::STATUS_ACTIVE);
        $cancelledBefore = $ids(LeadFollowup::STATUS_CANCELLED);

        $this->deletePayment($this->superAdmin(), $this->audits[0]);
        $this->assertSame(['b'], $ids(3), 'a is effectively partial now');
        $this->assertSame(['a'], $ids(4), 'a appears under its effective status');

        foreach ([1, 2, 3] as $i) {
            $this->deletePayment($this->superAdmin(), $this->audits[$i]);
        }
        $this->assertSame(['b'], $ids(3));
        $this->assertSame([], $ids(4), 'Payment Voided lead leaves both payment filters');
        $this->assertSame($activeBefore, $ids(LeadFollowup::STATUS_ACTIVE), 'non-payment filters unaffected');
        $this->assertSame($cancelledBefore, $ids(LeadFollowup::STATUS_CANCELLED), 'non-payment filters unaffected');
    }

    public function test_funnel_counts_move_affected_leads_to_their_effective_bucket(): void
    {
        $resolver = app(EffectivePaymentStatusResolver::class);
        $counts = collect([LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED => 1, LeadFollowup::STATUS_ACTIVE => 2]);
        $this->assertEquals($counts->all(), $resolver->adjustBusinessStatusCounts($counts, Lead::query()->select('id'))->all(), 'unaffected: unchanged');

        DB::table('lead_followups')->where('id', $this->followup)->update(['status' => LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED]);
        $this->deletePayment($this->superAdmin(), $this->audits[0]);
        $adjusted = $resolver->adjustBusinessStatusCounts(collect([LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED => 1]), Lead::query()->select('id'));
        $this->assertSame(0, $adjusted->get(LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED));
        $this->assertSame(1, $adjusted->get(LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED));

        foreach ([1, 2, 3] as $i) {
            $this->deletePayment($this->superAdmin(), $this->audits[$i]);
        }
        $adjusted = $resolver->adjustBusinessStatusCounts(collect([LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED => 1]), Lead::query()->select('id'));
        $this->assertSame(0, $adjusted->get(LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED));
        $this->assertSame(0, (int) $adjusted->get(LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED, 0), 'no effective payment: out of booked');
    }

    // ------------------------------------------------------------------
    // Sales restrictions after deletion
    // ------------------------------------------------------------------

    public function test_partial_deletion_keeps_sales_restrictions_and_complete_deletion_restores_unpaid_permissions(): void
    {
        $service = app(LeadStatusTransitionService::class);
        $this->deletePayment($this->superAdmin(), $this->audits[0]);
        $this->assertTrue($service->salesPaymentRestrictionApplies($this->leadA()));
        $this->assertSame(self::PAID_SALES_STATUSES, $service->allowedSalesStatuses($this->leadA()));

        foreach ([1, 2, 3] as $i) {
            $this->deletePayment($this->superAdmin(), $this->audits[$i]);
        }
        $this->assertTrue($service->hasApprovedPayment($this->leadA()), 'historical approval retained');
        $this->assertFalse($service->salesPaymentRestrictionApplies($this->leadA()));
        $this->assertSame(self::UNPAID_SALES_STATUSES, $service->allowedSalesStatuses($this->leadA()));
        $service->assertManualTransition($this->leadA(), $this->roles[UserType::SALES_EXECUTIVE], LeadFollowup::STATUS_ACTIVE, 'Customer re-engaged', null);
        $this->assertSame(LeadFollowup::STATUS_SALES_FOLLOW_UP, $service->statusForAssignmentNote($this->leadA()), 'no automatic status change');

        $this->addApprovedAudit(5000, '2026-12-03');
        $this->assertTrue($service->salesPaymentRestrictionApplies($this->leadA()), 'new approval restores restrictions');
    }

    public function test_complete_deletion_with_voucher_or_completed_ride_keeps_restrictions(): void
    {
        $service = app(LeadStatusTransitionService::class);
        foreach ($this->audits as $audit) {
            $this->deletePayment($this->superAdmin(), $audit);
        }
        DB::table('vouchers')->insert(['id' => 'v1', 'lead_id' => 'a']);
        $this->assertTrue($service->salesPaymentRestrictionApplies($this->leadA()), 'voucher keeps restrictions');
        $this->assertSame(1, DB::table('vouchers')->count(), 'voucher untouched');
        DB::table('vouchers')->delete();

        DB::table('lead_followups')->insert(['id' => 'a-done', 'lead_id' => 'a', 'status' => LeadFollowup::STATUS_RIDE_COMPLETED,
            'created_at' => '2026-10-21 12:00:00', 'updated_at' => '2026-10-21 12:00:00']);
        $this->assertTrue($service->salesPaymentRestrictionApplies($this->leadA()), 'completed ride keeps restrictions');
        $this->assertSame('Ride Completed', $this->label());
    }
}
