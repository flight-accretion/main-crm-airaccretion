<?php

namespace Tests\Feature;

use App\Http\Controllers\CustomerPaymentReversalController;
use App\Http\Controllers\PaymentReviewController;
use App\Http\Middleware\RoleMiddleware;
use App\Models\CustomerPaymentReversal;
use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\User;
use App\Models\UserType;
use App\Services\CustomerPaymentReversalService;
use App\Support\PaymentApprovalAccess;
use App\Support\PaymentReversalPresenter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Payment approval / reversal permission parity and reversed-history
 * visibility, on isolated in-memory SQLite (LeadListFixtureTestCase).
 */
class PaymentReversalParityTest extends LeadListFixtureTestCase
{
    /** @var array<string, User> */
    private array $roles = [];
    private string $followup;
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

        foreach ([
            UserType::SUPER_ADMIN, UserType::OWNER, UserType::ADMIN,
            UserType::SENIOR_OPERATIONS_MANAGER, UserType::OPERATIONS_MANAGER, UserType::OPERATIONS_EXECUTIVE,
            UserType::SENIOR_ACCOUNTS_MANAGER, UserType::ACCOUNTS_MANAGER, UserType::ACCOUNTS_EXECUTIVE,
            UserType::HR, UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER, UserType::SALES_EXECUTIVE,
        ] as $role) {
            $id = 'role-' . Str::slug($role);
            DB::table('user_types')->insert(['id' => $id, 'user_type' => $role]);
            $user = new User(['name' => $role . ' User', 'user_type_id' => $id, 'status' => 1]); $user->id = 'u-' . Str::slug($role); $user->save();
            $this->roles[$role] = $user;
        }

        $this->followup = (string) Str::uuid();
        DB::table('lead_followups')->insert(['id' => $this->followup, 'lead_id' => 'a', 'status' => 4, 'total_amount' => 35000,
            'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00']);
        foreach (['oct' => [10000, '2026-10-05', 'GW-OCT-1'], 'nov' => [25000, '2026-11-05', 'GW-NOV-1']] as $key => [$amount, $date, $ref]) {
            $this->audits[$key] = (string) Str::uuid();
            DB::table('payment_audit_trail')->insert(['id' => $this->audits[$key], 'lead_followup_id' => $this->followup,
                'payment_status' => 1, 'paid_amount' => $amount, 'paid_date' => $date, 'payment_method' => 'UPI',
                'payment_reference' => $ref, 'created_at' => $date, 'updated_at' => $date]);
        }
    }

    private const APPROVERS = [UserType::SUPER_ADMIN, UserType::OWNER, UserType::ADMIN,
        UserType::SENIOR_OPERATIONS_MANAGER, UserType::OPERATIONS_MANAGER, UserType::OPERATIONS_EXECUTIVE,
        UserType::SENIOR_ACCOUNTS_MANAGER, UserType::ACCOUNTS_MANAGER, UserType::ACCOUNTS_EXECUTIVE];
    private const DENIED = [UserType::HR, UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER, UserType::SALES_EXECUTIVE];

    private function reverse(User $user, string $audit, string $reason = 'Wrong approval corrected by test')
    {
        $request = Request::create('/admin/payments/' . $audit . '/reverse', 'POST', ['reason' => $reason, 'reference' => (string) Str::uuid()]);
        $request->setUserResolver(fn () => $user); auth()->setUser($user); app()->instance('request', $request);
        return (new CustomerPaymentReversalController())->store($request, $audit, app(CustomerPaymentReversalService::class));
    }

    private function roleGroups(string $routeName): array
    {
        $route = Route::getRoutes()->getByName($routeName);
        return collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'role:'))->values()->all();
    }

    public function test_reversal_route_uses_exactly_the_approval_route_roles(): void
    {
        $approval = $this->roleGroups('admin.account.payment-review.approve');
        $this->assertNotEmpty($approval);
        foreach (['admin.account.payment-review.approve-all', 'admin.account.payment-history.approve', 'admin.customer-payments.reverse'] as $name) {
            $this->assertSame($approval, $this->roleGroups($name), $name);
        }
    }

    public function test_route_middleware_and_shared_check_match_for_every_role(): void
    {
        $groups = explode(',', substr($this->roleGroups('admin.customer-payments.reverse')[0], 5));
        foreach (array_merge(self::APPROVERS, self::DENIED) as $role) {
            $allowed = in_array($role, self::APPROVERS, true);
            $this->assertSame($allowed, PaymentApprovalAccess::allows($this->roles[$role]), $role);
            $request = Request::create('/x', 'POST'); $request->setUserResolver(fn () => $this->roles[$role]);
            try {
                (new RoleMiddleware())->handle($request, fn () => response('ok'), ...$groups);
                $this->assertTrue($allowed, "$role passed route middleware");
            } catch (HttpException $e) {
                $this->assertFalse($allowed, "$role blocked by route middleware");
                $this->assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_unauthorized_direct_post_is_forbidden_at_controller_and_service(): void
    {
        foreach (self::DENIED as $role) {
            try { $this->reverse($this->roles[$role], $this->audits['oct']); $this->fail("$role reversed"); }
            catch (HttpException $e) { $this->assertSame(403, $e->getStatusCode(), $role); }
            try { app(CustomerPaymentReversalService::class)->reverse($this->audits['oct'], $this->roles[$role], 'Service level direct call', (string) Str::uuid()); $this->fail("$role reversed via service"); }
            catch (HttpException $e) { $this->assertSame(403, $e->getStatusCode(), $role); }
        }
        $this->assertSame(0, DB::table('customer_payment_reversals')->count());
    }

    public function test_every_approver_can_reverse_an_eligible_payment(): void
    {
        foreach (self::APPROVERS as $role) {
            $audit = (string) Str::uuid();
            DB::table('payment_audit_trail')->insert(['id' => $audit, 'lead_followup_id' => $this->followup, 'payment_status' => 1,
                'paid_amount' => 100, 'paid_date' => '2026-10-06', 'created_at' => '2026-10-06', 'updated_at' => '2026-10-06']);
            $response = $this->reverse($this->roles[$role], $audit);
            $this->assertSame(200, $response->getStatusCode(), $role);
            $this->assertSame($role, CustomerPaymentReversal::where('payment_audit_id', $audit)->firstOrFail()->context['actor_role']);
        }
    }

    public function test_reversal_preserves_original_audit_and_guards_repeat_and_ineligible(): void
    {
        $before = (array) DB::table('payment_audit_trail')->where('id', $this->audits['oct'])->first();
        $accounts = $this->roles[UserType::ACCOUNTS_EXECUTIVE];
        $this->reverse($accounts, $this->audits['oct']);
        $this->assertEquals($before, (array) DB::table('payment_audit_trail')->where('id', $this->audits['oct'])->first());
        $reversal = CustomerPaymentReversal::where('payment_audit_id', $this->audits['oct'])->firstOrFail();
        $this->assertSame($accounts->id, $reversal->actor_id);
        $this->assertSame('Wrong approval corrected by test', $reversal->reason);
        $this->assertNotNull($reversal->created_at);
        $this->assertEquals(10000, $reversal->amount);

        try { $this->reverse($this->roles[UserType::OPERATIONS_EXECUTIVE], $this->audits['oct']); $this->fail('double reversal'); }
        catch (HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        try { $this->reverse($accounts, $this->audits['nov'], 'too short'); $this->fail('short reason accepted'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('reason', $e->errors()); }
        foreach ([2, 3, 4] as $status) {
            DB::table('payment_audit_trail')->where('id', $this->audits['nov'])->update(['payment_status' => $status]);
            try { $this->reverse($accounts, $this->audits['nov']); $this->fail("status $status reversed"); }
            catch (HttpException $e) { $this->assertSame(422, $e->getStatusCode()); }
        }
        $this->assertSame(1, DB::table('customer_payment_reversals')->count());
        $this->assertSame(2, PaymentAuditTrail::withReversed()->where('lead_followup_id', $this->followup)->count());
    }

    public function test_payment_review_history_shows_reversal_details_and_button_parity(): void
    {
        $this->reverse($this->roles[UserType::OWNER], $this->audits['oct'], 'Owner reversal for history check');
        $show = function (User $user) {
            auth()->setUser($user);
            return collect((new PaymentReviewController())->show($this->followup)->getData(true)['paymentHistory'])->keyBy('payment_audit_id');
        };

        $history = $show($this->roles[UserType::ACCOUNTS_EXECUTIVE]);
        $this->assertTrue($history[$this->audits['oct']]['reversed']);
        $this->assertSame('Owner reversal for history check', $history[$this->audits['oct']]['reversal_reason']);
        $this->assertSame(UserType::OWNER . ' User', $history[$this->audits['oct']]['reversed_by_name']);
        $this->assertSame(UserType::OWNER, $history[$this->audits['oct']]['reversed_by_role']);
        $this->assertNotNull($history[$this->audits['oct']]['reversed_at']);
        $this->assertSame('GW-OCT-1', $history[$this->audits['oct']]['audit_trail']['payment_reference']);
        $this->assertArrayNotHasKey('actor', $history[$this->audits['oct']]['reversal']);
        $this->assertFalse($history[$this->audits['oct']]['can_reverse']);
        $this->assertTrue($history[$this->audits['nov']]['can_reverse']);
        $this->assertFalse($show($this->roles[UserType::SALES_MANAGER])[$this->audits['nov']]['can_reverse']);
    }

    public function test_inactive_approver_is_denied_at_helper_service_controller_and_ui(): void
    {
        foreach (self::APPROVERS as $role) {
            $user = $this->roles[$role];
            $user->status = 0; $user->save();
            $this->assertFalse(PaymentApprovalAccess::allows($user->fresh()), $role . ' (inactive) direct helper');
            try { app(CustomerPaymentReversalService::class)->reverse($this->audits['oct'], $user->fresh(), 'Inactive direct service call', (string) Str::uuid()); $this->fail("$role inactive reversed via service"); }
            catch (HttpException $e) { $this->assertSame(403, $e->getStatusCode(), $role); }
            try { $this->reverse($user->fresh(), $this->audits['oct']); $this->fail("$role inactive reversed via controller"); }
            catch (HttpException $e) { $this->assertSame(403, $e->getStatusCode(), $role); }
            auth()->setUser($user->fresh());
            $history = collect((new PaymentReviewController())->show($this->followup)->getData(true)['paymentHistory'])->keyBy('payment_audit_id');
            $this->assertFalse($history[$this->audits['oct']]['can_reverse'], $role . ' inactive sees no reverse button');
            $user->status = 1; $user->save();
            $this->assertTrue(PaymentApprovalAccess::allows($user->fresh()), $role . ' reactivated');
        }
        $this->assertSame(0, DB::table('customer_payment_reversals')->count());
        // Unknown/legacy status values are not treated as active.
        $this->roles[UserType::ADMIN]->status = 2; $this->roles[UserType::ADMIN]->save();
        $this->assertFalse(PaymentApprovalAccess::allows($this->roles[UserType::ADMIN]->fresh()));
        $this->assertFalse(PaymentApprovalAccess::allows(null));
    }

    public function test_stacked_role_declarations_are_all_required_never_merged(): void
    {
        $route = Route::getRoutes()->getByName(PaymentApprovalAccess::APPROVAL_ROUTE);
        $route->middleware('role:ACCOUNTS_ROLES,OWNER');
        $route->computedMiddleware = null;
        $this->assertCount(2, PaymentApprovalAccess::approvalRoleDeclarations());

        foreach (array_merge(self::APPROVERS, self::DENIED) as $role) {
            // Expected = the real middleware chain: every role: declaration must pass.
            $request = Request::create('/x', 'POST'); $request->setUserResolver(fn () => $this->roles[$role]);
            $passes = true;
            foreach ($route->gatherMiddleware() as $middleware) {
                if (!is_string($middleware) || !str_starts_with($middleware, 'role:')) continue;
                try { (new RoleMiddleware())->handle($request, fn () => response('ok'), ...explode(',', substr($middleware, 5))); }
                catch (HttpException $e) { $passes = false; }
            }
            $this->assertSame($passes, PaymentApprovalAccess::allows($this->roles[$role]), $role);
        }
        // Narrower, not broader: Admin and Operations lose access, Accounts and Owner keep it.
        $this->assertFalse(PaymentApprovalAccess::allows($this->roles[UserType::ADMIN]));
        $this->assertFalse(PaymentApprovalAccess::allows($this->roles[UserType::OPERATIONS_MANAGER]));
        $this->assertTrue(PaymentApprovalAccess::allows($this->roles[UserType::ACCOUNTS_EXECUTIVE]));
        $this->assertTrue(PaymentApprovalAccess::allows($this->roles[UserType::OWNER]));

        // An empty declaration admits nobody.
        $route->middleware('role:'); $route->computedMiddleware = null;
        foreach (self::APPROVERS as $role) $this->assertFalse(PaymentApprovalAccess::allows($this->roles[$role]), $role);
    }

    public function test_access_is_identical_with_compiled_route_cache(): void
    {
        $before = collect(array_merge(self::APPROVERS, self::DENIED))->mapWithKeys(fn ($r) => [$r => PaymentApprovalAccess::allows($this->roles[$r])])->all();
        $routes = app('router')->getRoutes();
        foreach ($routes as $route) {
            try { $route->prepareForSerialization(); } catch (\Throwable $e) { $this->markTestSkipped('Routes cannot be serialized in this environment: ' . get_class($e)); }
        }
        // Same structure `php artisan route:cache` writes and loads.
        $compiled = $routes->compile();
        app('router')->setCompiledRoutes($compiled);
        $this->assertInstanceOf(\Illuminate\Routing\CompiledRouteCollection::class, Route::getRoutes());
        $after = collect(array_merge(self::APPROVERS, self::DENIED))->mapWithKeys(fn ($r) => [$r => PaymentApprovalAccess::allows($this->roles[$r])])->all();
        $this->assertSame($before, $after);
        $this->assertSame(array_fill_keys(self::APPROVERS, true) + array_fill_keys(self::DENIED, false), $after);
    }

    /** @return array{total: int, schema: int, reversal: int, history: \Illuminate\Support\Collection} */
    private function paymentReviewQueries(User $viewer): array
    {
        auth()->setUser($viewer);
        DB::flushQueryLog(); DB::enableQueryLog();
        $history = collect((new PaymentReviewController())->show($this->followup)->getData(true)['paymentHistory']);
        $log = collect(DB::getQueryLog()); DB::disableQueryLog();
        return [
            'total' => $log->count(),
            'schema' => $log->filter(fn ($q) => str_contains($q['query'], 'sqlite_master'))->count(),
            'reversal' => $log->filter(fn ($q) => str_contains($q['query'], 'customer_payment_reversals'))->count(),
            'history' => $history,
        ];
    }

    private function addReversedAudits(int $count, User $actor): void
    {
        for ($i = 0; $i < $count; $i++) {
            $audit = (string) Str::uuid();
            DB::table('payment_audit_trail')->insert(['id' => $audit, 'lead_followup_id' => $this->followup, 'payment_status' => 1,
                'paid_amount' => 100 + $i, 'paid_date' => '2026-10-07', 'created_at' => '2026-10-07', 'updated_at' => '2026-10-07']);
            $this->reverse($actor, $audit, "Correction number $i for query test");
        }
    }

    public function test_reversal_history_queries_do_not_grow_per_reversed_row(): void
    {
        $viewer = $this->roles[UserType::ACCOUNTS_EXECUTIVE];
        $this->addReversedAudits(2, $this->roles[UserType::ADMIN]);
        $this->paymentReviewQueries($viewer); // warm-up: viewer's userType is lazily loaded once
        $small = $this->paymentReviewQueries($viewer);
        $this->addReversedAudits(6, $this->roles[UserType::OWNER]);
        $large = $this->paymentReviewQueries($viewer);

        $this->assertSame(10, $large['history']->count());
        $this->assertSame(8, $large['history']->where('reversed', true)->count());
        $this->assertSame($small['total'], $large['total'], 'total queries constant: no per-row reversal or actor lookups');
        $this->assertSame($small['reversal'], $large['reversal'], 'reversals eager-loaded once');
        $this->assertSame($small['schema'], $large['schema'], 'schema probe count constant');
        // 1 presenter probe for the whole history + 1 per effective-total query
        // (PaymentAuditTrail global scope); none per history row.
        $this->assertLessThanOrEqual(3, $large['schema'], 'schema probes are per request/query, not per row or field');

        // Details unchanged: reason, actor name/role, timestamp, permission-based button.
        $row = $large['history']->firstWhere('reversal_reason', 'Correction number 5 for query test');
        $this->assertTrue($row['reversed']);
        $this->assertSame(UserType::OWNER . ' User', $row['reversed_by_name']);
        $this->assertSame(UserType::OWNER, $row['reversed_by_role']);
        $this->assertNotNull($row['reversed_at']);
        $this->assertFalse($row['can_reverse']);
        $this->assertArrayNotHasKey('actor', $row['reversal']);
        $this->assertTrue($large['history']->firstWhere('payment_audit_id', $this->audits['oct'])['can_reverse']);
        $denied = $this->paymentReviewQueries($this->roles[UserType::SALES_MANAGER]);
        $this->assertFalse($denied['history']->contains('can_reverse', true));
    }

    public function test_view_lead_and_add_followup_history_resolve_schema_once(): void
    {
        $this->addReversedAudits(5, $this->roles[UserType::ADMIN]);
        $followup = LeadFollowup::findOrFail($this->followup);
        // Table availability is request-scoped (D-03/D-07): start the measured block as a fresh request,
        // exactly as the framework does between requests and queue jobs.
        $this->app->forgetScopedInstances();
        DB::flushQueryLog(); DB::enableQueryLog();
        $history = $followup->paymentAuditHistory()->with(PaymentReversalPresenter::with($available = PaymentReversalPresenter::available()))->get();
        $details = $history->map(fn ($audit) => PaymentReversalPresenter::details($audit, $available));
        $log = collect(DB::getQueryLog()); DB::disableQueryLog();
        $this->assertSame(7, $details->count());
        $this->assertSame(5, $details->where('reversed', true)->count());
        $this->assertSame(1, $log->filter(fn ($q) => str_contains($q['query'], 'sqlite_master'))->count(), 'one schema probe for the batch');
        $this->assertLessThanOrEqual(4, $log->count(), 'history + reversals + actors, no per-row queries');
    }

    public function test_history_relations_include_reversed_but_effective_totals_do_not(): void
    {
        $this->reverse($this->roles[UserType::ADMIN], $this->audits['oct']);
        $this->reverse($this->roles[UserType::ADMIN], $this->audits['nov']);
        $followup = LeadFollowup::findOrFail($this->followup);

        // Final effective installment reversed: history still finds both originals.
        $history = $followup->paymentAuditHistory()->with(PaymentReversalPresenter::with())->get();
        $this->assertCount(2, $history);
        $this->assertTrue(collect($history)->every(fn ($audit) => PaymentReversalPresenter::details($audit)['reversed']));
        $this->assertSame('Admin User', PaymentReversalPresenter::details($history->first())['reversed_by_name']);

        // Effective readers are unchanged.
        $this->assertCount(0, $followup->paymentAuditTrail()->get());
        $this->assertEquals(0, PaymentAuditTrail::where('lead_followup_id', $this->followup)->sum('paid_amount'));
        $this->assertEquals(0, app(\App\Services\EffectiveCustomerPayments::class)->approvedForLead('a'));
    }
}
