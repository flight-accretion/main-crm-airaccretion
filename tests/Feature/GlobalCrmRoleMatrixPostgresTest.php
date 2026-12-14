<?php

namespace Tests\Feature;

use App\Http\Middleware\RoleMiddleware;
use App\Models\Lead;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Global acceptance: every CRM module page for all 13 roles. The expected access is the route's own
 * role middleware decision; the actual response must agree and must never be a server error.
 */
class GlobalCrmRoleMatrixPostgresTest extends IsolatedWave2PostgresTestCase
{
    private const ROLES = [
        UserType::SUPER_ADMIN, UserType::ADMIN, UserType::OWNER, UserType::SENIOR_SALES_MANAGER, UserType::SALES_MANAGER,
        UserType::SALES_EXECUTIVE, UserType::SENIOR_ACCOUNTS_MANAGER, UserType::ACCOUNTS_MANAGER, UserType::ACCOUNTS_EXECUTIVE,
        UserType::SENIOR_OPERATIONS_MANAGER, UserType::OPERATIONS_MANAGER, UserType::OPERATIONS_EXECUTIVE, UserType::HR,
    ];

    private function pages(Lead $lead): array
    {
        return [
            'Add Lead' => ['admin.clients.create', []],
            'View Leads' => ['admin.clients.index', []],
            'Add Follow-up / Lead History' => ['admin.leads.follow-up.create', ['lead' => $lead->id]],
            "Today's Follow-up" => ['admin.upcoming-follow-up.index', []],
            'Sales Dashboard' => ['admin.sales-dashboard', []],
            'Owner Dashboard' => ['admin.owner.dashboard', []],
            'Operations Dashboard' => ['admin.operations.dashboard', []],
            'KPI Dashboard' => ['admin.kpi.index', []],
            'Daily Work Done' => ['admin.kpi.work-done.index', []],
            'Upcoming Rides' => ['admin.rides.upcoming', []],
            'Ride Status' => ['admin.rides.ride-status', []],
            'Review Queue' => ['admin.operations.index', ['type' => 'review']],
            'Reschedule Queue' => ['admin.operations.reschedules.index', []],
            'Customer Refund Queue' => ['admin.refunds.index', []],
            'Vendor Refund Queue (Accounts)' => ['admin.account.vendor-refunds', []],
            'Vendor Refund Queue (Operations)' => ['admin.operations.vendor-refunds.index', []],
            'Exceptional Dashboard' => ['admin.account.exceptional', []],
            'Vendor Follow-ups' => ['admin.operations.vendor-followups.index', []],
            'Vendor Payments' => ['admin.account.vendor-payments', []],
            'Payment Review' => ['admin.account.payment-review', []],
            'Voucher Generation' => ['admin.vouchers.index', []],
            'Invoice Generation' => ['admin.account.invoices', []],
            'Admin Report (Pending Amount)' => ['admin.report', []],
            'Sales Report' => ['admin.report.sales', []],
            'Profit and Loss Report' => ['admin.report.profit-loss', []],
            'Incentive Report' => ['admin.report.incentives', []],
            'Vendor Payment Report' => ['admin.report.vendor', []],
        ];
    }

    private function middlewareAllows(User $user, string $routeName): bool
    {
        $route = app('router')->getRoutes()->getByName($routeName);
        foreach ($route->gatherMiddleware() as $middleware) {
            if (!is_string($middleware) || !str_starts_with($middleware, 'role:')) continue;
            $request = Request::create('/');
            $request->setUserResolver(fn () => $user);
            try {
                (new RoleMiddleware())->handle($request, fn () => response('ok'), ...explode(',', substr($middleware, 5)));
            } catch (HttpException $e) {
                return false;
            }
        }
        return true;
    }

    public function test_every_module_page_matches_role_middleware_for_all_thirteen_roles_without_server_errors(): void
    {
        $lead = Lead::findOrFail('2ca80782-2a45-47cf-88ce-9b568610a38d');
        $matrix = [];
        $failures = [];
        foreach (self::ROLES as $role) {
            $type = UserType::firstOrCreate(['user_type' => $role], ['id' => (string) Str::uuid(), 'status' => 1]);
            $user = User::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Matrix '.$role,
                'email' => 'matrix-'.Str::random(10).'@wave1.invalid', 'password' => bcrypt('synthetic-only'),
                'status' => 1, 'user_type_id' => $type->id]);
            foreach ($this->pages($lead) as $module => [$name, $params]) {
                $allowed = $this->middlewareAllows($user->fresh('userType'), $name);
                $status = $this->actingAs($user)->get(route($name, $params))->getStatusCode();
                $matrix[$module][$role] = $status;
                if ($status >= 500) {
                    $failures[] = "$module / $role: HTTP $status";
                } elseif (!$allowed && $status !== 403) {
                    $failures[] = "$module / $role: route denies the role but page returned $status";
                } elseif ($allowed && !in_array($status, [200, 302, 403], true)) {
                    $failures[] = "$module / $role: unexpected HTTP $status";
                }
            }
        }
        $dir = getenv('CRM_RIDE_PARITY_EVIDENCE_DIR');
        if ($dir && is_dir($dir)) {
            file_put_contents(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'role-matrix.json', json_encode($matrix, JSON_PRETTY_PRINT));
        }
        $this->assertSame([], $failures);
    }
}
