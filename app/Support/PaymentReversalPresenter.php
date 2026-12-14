<?php

namespace App\Support;

use App\Models\PaymentAuditTrail;
use App\Services\EffectiveCustomerPayments;

/**
 * Presentation-only reversal details for payment HISTORY surfaces
 * (Payment Review, View Lead, Add Follow-up). Never used for totals.
 *
 * Performance: resolve schema availability ONCE per request/batch with
 * available() and pass it to details() for every row, so a history list does
 * not repeat the schema probe per row or per field. The reversal and its actor
 * come from the eager-loaded relation (with()), never a per-row query.
 */
class PaymentReversalPresenter
{
    /** One schema probe; callers reuse the result for the whole batch. */
    public static function available(): bool
    {
        return app(EffectiveCustomerPayments::class)->available();
    }

    /**
     * @param bool|null $available precomputed available() for the batch; null probes once for this call
     * @return array{reversed: bool, deleted: bool, reversal_reason: ?string, reversed_at: mixed, reversed_by_name: ?string, reversed_by_role: ?string}
     */
    public static function details(PaymentAuditTrail $audit, ?bool $available = null): array
    {
        $available ??= self::available();
        $reversal = $available ? $audit->reversal : null;

        return [
            // 'reversed' = removed from effective totals by either a reversal or a
            // T-064 deletion; 'deleted' tells the two apart for labels.
            'reversed' => $reversal !== null,
            'deleted' => $reversal !== null && $reversal->isDeletion(),
            'reversal_reason' => $reversal?->reason,
            'reversed_at' => $reversal?->created_at,
            'reversed_by_name' => $reversal?->actor?->name,
            'reversed_by_role' => $reversal ? ($reversal->context['actor_role'] ?? null) : null,
        ];
    }

    /** Eager-load spec for history queries; empty when reversals are not installed. */
    public static function with(?bool $available = null): array
    {
        return ($available ?? self::available()) ? ['reversal.actor'] : [];
    }
}
