<?php

namespace App\Support;

use App\Models\User;
use App\Models\UserType;
use Illuminate\Support\Facades\Route;

/**
 * Customer-payment reversal authority = customer-payment approval authority.
 *
 * The approval rule lives on the Payment Review approve route's `role:`
 * middleware. Reversal checks (route, controller, service, Payment Review
 * `can_reverse`) read the role groups from that same route at runtime, so the
 * two can never drift. Role resolution mirrors RoleMiddleware: the raw user
 * type or the authorization role (e.g. Owner aliasing) must be in the groups.
 *
 * - The actor must be active (EnsureActiveUser rule), also when this helper is
 *   called directly from a service, job or console outside HTTP middleware.
 * - Several `role:` declarations on the route are each enforced (Laravel runs
 *   every middleware), so the actor must satisfy ALL of them; they are never
 *   merged into a broader union.
 * - Fails closed when the approval route or its role rule cannot be resolved.
 */
class PaymentApprovalAccess
{
    public const APPROVAL_ROUTE = 'admin.account.payment-review.approve';

    public static function allows(?User $user): bool
    {
        if (!$user || (int) $user->status !== 1) {
            return false;
        }

        $declarations = self::approvalRoleDeclarations();
        if ($declarations === []) {
            return false;
        }

        $role = $user->userType?->user_type;
        if ($role === null) {
            return false;
        }
        $authorizationRole = $user->authorizationRole();

        foreach ($declarations as $roles) {
            if (!in_array($role, $roles, true) && !in_array($authorizationRole, $roles, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * One role list per `role:` middleware declaration on the approval route.
     *
     * @return array<int, string[]>
     */
    public static function approvalRoleDeclarations(): array
    {
        $route = Route::getRoutes()->getByName(self::APPROVAL_ROUTE);
        if (!$route) {
            return [];
        }

        $declarations = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (!is_string($middleware) || !str_starts_with($middleware, 'role:')) {
                continue;
            }
            $roles = [];
            foreach (explode(',', substr($middleware, 5)) as $group) {
                $group = trim($group);
                if ($group === '') {
                    continue;
                }
                $roles = array_merge($roles, defined(UserType::class . '::' . $group)
                    ? (array) constant(UserType::class . '::' . $group)
                    : [$group]);
            }
            // An empty declaration admits nobody (fail closed, never "anyone").
            $declarations[] = array_values(array_unique($roles));
        }

        return $declarations;
    }
}
