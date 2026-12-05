<?php

namespace App\Services;

use App\Models\Vendor;

/**
 * Single source for Vendor Master purchase-price rules.
 *
 * Vendor Master amounts (vendors.service_amounts / vendors.extra_service_amounts)
 * are only DEFAULTS for a new vendor selection. A booking's vendor cost is the
 * lead-level amount saved in lead_vendor_payment_details.vendor_service_amount
 * (and its parent total). Nothing here reads or writes lead-level amounts, so
 * changing Vendor Master pricing never reprices an existing booking.
 *
 * Rules:
 * - blank / missing  = not configured (callers keep their manual-entry behaviour)
 * - "0" / "0.00"     = configured zero (a valid amount)
 * - an amount is only valid for an item the vendor currently offers
 */
class VendorPricingService
{
    public const AMOUNT_PATTERN = '/\A[0-9]{1,13}(?:\.[0-9]{1,2})?\z/';

    /**
     * Configured purchase amount for one vendor + service, or null when not configured.
     */
    public function serviceCost(Vendor $vendor, string $serviceId): ?string
    {
        return $this->normalize($vendor->configuredServiceCost($serviceId));
    }

    /**
     * Configured purchase amount for one vendor + extra service (customer or
     * vendor-only scope), or null when not configured.
     */
    public function extraServiceCost(Vendor $vendor, string $extraServiceId): ?string
    {
        return $this->normalize($vendor->configuredExtraServiceCost($extraServiceId));
    }

    /**
     * Configured amounts for the given vendors, keyed item => vendor => amount.
     * Only configured amounts are included, so a missing key means "not configured".
     *
     * @param iterable<Vendor> $vendors
     * @return array{services: array<string, array<string, string>>, extra_services: array<string, array<string, string>>}
     */
    public function matrix(iterable $vendors): array
    {
        $matrix = ['services' => [], 'extra_services' => []];

        foreach ($vendors as $vendor) {
            $vendorId = (string) $vendor->id;

            foreach ($this->stringIds($vendor->service_ids) as $serviceId) {
                $amount = $this->serviceCost($vendor, $serviceId);
                if ($amount !== null) {
                    $matrix['services'][$serviceId][$vendorId] = $amount;
                }
            }

            foreach ($this->stringIds($vendor->extra_service_ids) as $extraServiceId) {
                $amount = $this->extraServiceCost($vendor, $extraServiceId);
                if ($amount !== null) {
                    $matrix['extra_services'][$extraServiceId][$vendorId] = $amount;
                }
            }
        }

        return $matrix;
    }

    /**
     * Build the stored amount map for the selected items.
     *
     * - A submitted key wins (blank/null clears that configuration).
     * - An omitted key keeps the existing amount (legacy clients that do not
     *   send pricing fields keep their configuration).
     * - Items that are no longer selected lose their amount.
     */
    public function mergeSelectedAmounts(array $selectedIds, array $submittedAmounts, array $existingAmounts = []): array
    {
        $result = [];

        foreach ($this->stringIds($selectedIds) as $id) {
            $amount = array_key_exists($id, $submittedAmounts)
                ? $submittedAmounts[$id]
                : ($existingAmounts[$id] ?? null);

            $normalized = $this->normalize($amount);

            if ($normalized !== null) {
                $result[$id] = $normalized;
            }
        }

        return $result;
    }

    /**
     * Canonical 2-decimal string ("25000.00", "0.00"), or null when blank/invalid.
     */
    public function normalize($amount): ?string
    {
        if ($amount === null || is_array($amount) || is_bool($amount)) {
            return null;
        }

        $amount = trim((string) $amount);

        if ($amount === '' || !preg_match(self::AMOUNT_PATTERN, $amount)) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = ltrim($whole, '0');

        return ($whole === '' ? '0' : $whole) . '.' . str_pad($fraction, 2, '0');
    }

    /**
     * @return string[]
     */
    private function stringIds($ids): array
    {
        if (!is_array($ids)) {
            return [];
        }

        $clean = [];
        foreach ($ids as $id) {
            if (is_string($id) || is_int($id)) {
                $clean[] = (string) $id;
            }
        }

        return array_values(array_unique($clean));
    }
}
