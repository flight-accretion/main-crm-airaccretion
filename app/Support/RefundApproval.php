<?php

namespace App\Support;

use App\Models\User;
use App\Models\UserType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Approval of customer and vendor refunds. A pending or rejected refund can be
 * neither paid out nor marked done. A NULL decision is a historical record from
 * before approval tracking ("Not required") and is not back-filled.
 */
class RefundApproval
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    public static function canDecide(?User $user): bool
    {
        return $user && in_array($user->authorizationRole(),
            array_merge([UserType::SUPER_ADMIN], UserType::ACCOUNTS_ROLES, UserType::OPERATIONS_ROLES), true);
    }

    public static function available(string $table): bool
    {
        // Lets code ship before the migration runs without failing refund creation.
        return Schema::hasTable($table) && Schema::hasColumn($table, 'approval_status');
    }

    public static function markPendingOnCreate(Model $refund): void
    {
        if (self::available($refund->getTable()) && $refund->getAttribute('approval_status') === null) {
            $refund->setAttribute('approval_status', self::PENDING);
        }
    }

    public static function label(?string $status): string
    {
        return match ($status) {
            self::PENDING => 'Waiting approval',
            self::APPROVED => 'Approved',
            self::REJECTED => 'Rejected',
            default => 'Not required',
        };
    }

    /**
     * Why this refund cannot be paid or completed yet, or null when it can.
     * $requireDecision also blocks historical records without a decision.
     */
    public static function blockReason(Model $refund, bool $requireDecision = false): ?string
    {
        $status = self::available($refund->getTable()) ? $refund->getAttribute('approval_status') : null;

        return self::blockReasonForStatus($status, $requireDecision);
    }

    public static function blockReasonForStatus(?string $status, bool $requireDecision = false): ?string
    {
        if ($status === self::PENDING) {
            return 'This refund is waiting for approval. Approve it in the refund queue first.';
        }
        if ($status === self::REJECTED) {
            return 'This refund was rejected. It must be reassessed or approved before it can be processed.';
        }

        return $requireDecision && $status !== self::APPROVED
            ? 'This refund has no approval decision. Approve it in the refund queue first.'
            : null;
    }

    /** Attributes that send a materially changed refund back for approval. */
    public static function resetAttributes(Model $refund): array
    {
        if (!self::available($refund->getTable()) || $refund->getAttribute('approval_status') === self::PENDING) {
            return [];
        }

        return [
            'approval_status' => self::PENDING,
            'approval_note' => null,
            'approval_decided_by' => null,
            'approval_decided_at' => null,
        ];
    }

    /** Combined state for a vendor payment that can hold several open refund rows. */
    public static function aggregate(iterable $statuses): ?string
    {
        $statuses = collect($statuses)->filter()->values();
        foreach ([self::PENDING, self::REJECTED, self::APPROVED] as $status) {
            if ($statuses->contains($status)) return $status;
        }
        return null;
    }
}
