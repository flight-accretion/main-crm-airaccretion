<?php

namespace App\Support;

use App\Models\User;
use App\Models\UserType;

/**
 * T-064 Delete Payment authority: active users whose ACTUAL role is Super Admin.
 *
 * Deliberately does NOT use authorizationRole(): Owner is aliased to Super
 * Admin everywhere else, but must not delete customer payments. The same rule
 * backs the View Lead button, the `delete-customer-payment` gate on the route,
 * the controller and the service, so the four checks cannot drift.
 *
 * Separate from PaymentApprovalAccess (approval and Reverse Payment authority),
 * which is unchanged.
 */
class PaymentDeletionAccess
{
    public const GATE = 'delete-customer-payment';

    public static function allows(?User $user): bool
    {
        if (!$user || (int) $user->status !== 1) {
            return false;
        }

        return $user->userType?->user_type === UserType::SUPER_ADMIN;
    }
}
