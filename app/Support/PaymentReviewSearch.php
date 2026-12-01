<?php

namespace App\Support;

use App\Http\Controllers\PaymentReviewController;
use App\Models\ExtraService;
use App\Models\Service;
use Illuminate\Support\Facades\DB;

/**
 * The one Payment Review search, shared by the Payment Review list
 * (PaymentReviewController::index) and the Payment Report export
 * (PaymentReportExport), so both return the same bookings.
 *
 * Matching policy (explicit):
 * - Payment references (PaymentReviewController::paymentReferenceLeadIds):
 *   exact match, ASCII-only case-insensitive (A-Z = a-z); every other
 *   character, including non-ASCII letters, must match exactly. PHP
 *   (asciiLower / strcasecmp) and SQL (asciiLowerSql) apply the same rule,
 *   so no collation-dependent Unicode case folding can create collisions.
 * - Generic text (notes, method, client name/email/phone, places, services):
 *   substring search. On PostgreSQL this is ILIKE (case-insensitive per the
 *   database collation, unchanged); elsewhere LIKE (ASCII case-insensitive).
 * - LIKE wildcards in the user's term (% and _) are always literal: they are
 *   escaped with ESCAPE '!' in every pattern.
 */
class PaymentReviewSearch
{
    public const ESCAPE = '!';

    private const UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const LOWER = 'abcdefghijklmnopqrstuvwxyz';

    /**
     * The submitted-payment follow-ups Payment Review lists (list and export alike):
     * - status 3/4 follow-ups: pending, rejected, and individually/history-approved
     *   installments (individual approval keeps this row and adds a status-8 child
     *   with parent_followup_id, which is never a payment row itself);
     * - status 8 follow-ups with no parent that own a payment audit: installments
     *   approved through Approve All, which changes the submitted row's status.
     * Each installment is therefore listed exactly once.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query LeadFollowup query
     */
    public static function applyPaymentRows($query)
    {
        return $query->whereNotNull('received_amount')
            ->where('received_amount', '>', 0)
            ->where(function ($rows) {
                $rows->whereIn('status', [
                    \App\Models\LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                    \App\Models\LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                ])->orWhere(function ($bulk) {
                    $bulk->where('status', \App\Models\LeadFollowup::STATUS_APPROVED)
                        ->whereNull('parent_followup_id')
                        ->whereHas('paymentAuditTrail', fn ($audit) => $audit->withReversed());
                });
            });
    }

    /** Escape LIKE wildcards so the term is matched literally. */
    public static function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    public static function containsPattern(string $term): string
    {
        return '%' . self::escapeLike($term) . '%';
    }

    /** ASCII-only lower-casing (non-ASCII bytes unchanged). */
    public static function asciiLower(string $value): string
    {
        return strtr($value, self::UPPER, self::LOWER);
    }

    /** SQL twin of asciiLower() for an internal column/expression. */
    public static function asciiLowerSql(string $expression): string
    {
        return self::driver() === 'pgsql'
            ? "translate({$expression}, '" . self::UPPER . "', '" . self::LOWER . "')"
            // SQLite lower() and MySQL-compatible fallbacks are ASCII-only here.
            : "lower({$expression})";
    }

    /** Case-insensitive, wildcard-safe "contains" predicate for an internal column. */
    public static function containsSql(string $column): string
    {
        if (!preg_match('/^[a-z_.]+$/', $column)) {
            throw new \InvalidArgumentException('Invalid column.');
        }

        return self::driver() === 'pgsql'
            ? "{$column} ILIKE ? ESCAPE '" . self::ESCAPE . "'"
            : "{$column} LIKE ? ESCAPE '" . self::ESCAPE . "'";
    }

    private static function jsonTextContainsSql(string $column): string
    {
        return self::driver() === 'pgsql'
            ? "{$column}::text ILIKE ? ESCAPE '" . self::ESCAPE . "'"
            : "CAST({$column} AS TEXT) LIKE ? ESCAPE '" . self::ESCAPE . "'";
    }

    /**
     * Apply the Payment Review search to a LeadFollowup query.
     *
     * @return array lead IDs matched by payment reference
     */
    public static function apply($query, string $search): array
    {
        $search = trim($search);
        if ($search === '') {
            return [];
        }

        $pattern = self::containsPattern($search);
        $referenceLeadIds = PaymentReviewController::paymentReferenceLeadIds($search);
        $serviceIds = Service::query()->whereRaw(self::containsSql('service'), [$pattern])->pluck('id')->all();
        $extraServiceIds = ExtraService::query()->whereRaw(self::containsSql('extra_service'), [$pattern])->pluck('id')->all();

        $query->where(function ($q) use ($pattern, $referenceLeadIds, $serviceIds, $extraServiceIds) {
            $q->whereRaw(self::containsSql('followup_note'), [$pattern])
                ->orWhereRaw(self::containsSql('payment_method'), [$pattern])
                ->orWhereIn('lead_id', $referenceLeadIds)
                ->orWhereHas('enquiry.client', function ($client) use ($pattern) {
                    $client->whereRaw(self::containsSql('name'), [$pattern])
                        ->orWhereRaw(self::containsSql('email'), [$pattern])
                        ->orWhereRaw(self::containsSql('contact_number'), [$pattern])
                        ->orWhereRaw(self::containsSql('alternate_number'), [$pattern]);
                })
                ->orWhereHas('enquiry.rideSegments', function ($ride) use ($pattern) {
                    $ride->whereRaw(self::containsSql('from_place'), [$pattern])
                        ->orWhereRaw(self::containsSql('to_place'), [$pattern]);
                });

            foreach ($serviceIds as $serviceId) {
                $q->orWhereRaw(self::jsonTextContainsSql('service_ids'), [self::containsPattern((string) $serviceId)]);
            }
            foreach ($extraServiceIds as $extraServiceId) {
                $q->orWhereRaw(self::jsonTextContainsSql('extra_service_ids'), [self::containsPattern((string) $extraServiceId)]);
            }
        });

        return $referenceLeadIds;
    }

    private static function driver(): string
    {
        return DB::connection()->getDriverName();
    }
}
