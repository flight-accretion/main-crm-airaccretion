<?php

namespace App\Services\MetaCatalog;

/**
 * Parses catalog/website price text into integer minor units plus an ISO
 * currency without floating point. Unparseable text returns null (never a
 * guessed amount).
 */
class CatalogPrice
{
    private const SYMBOLS = [
        '/₹/u' => 'INR',
        '/\bRs\.?(?=\s*\d)/iu' => 'INR',
        '/\bINR\b/iu' => 'INR',
        '/\$/u' => 'USD',
        '/\bUSD\b/iu' => 'USD',
        '/€/u' => 'EUR',
        '/\bEUR\b/iu' => 'EUR',
        '/\bAED\b/iu' => 'AED',
    ];

    /**
     * @return array{minor: int, currency: ?string}|null
     */
    public static function parse(?string $text, ?string $currencyHint = null): ?array
    {
        $text = trim((string) $text);

        if ($text === '') {
            return null;
        }

        $currency = null;
        $hint = strtoupper(trim((string) $currencyHint));

        if (preg_match('/^[A-Z]{3}$/', $hint)) {
            $currency = $hint;
        }

        $found = [];

        foreach (self::SYMBOLS as $pattern => $code) {
            if (preg_match($pattern, $text) === 1) {
                $found[$code] = true;
            }
        }

        // Two different currencies in one text, or a text currency that
        // contradicts the explicit currency field, is not a usable price.
        if (count($found) > 1 || ($found !== [] && $currency !== null && !isset($found[$currency]))) {
            return null;
        }

        $currency = $currency ?? (array_key_first($found) ?: null);

        // Ranges ("10,000 - 12,000") or several amounts are not one price.
        if (preg_match_all('/\d[\d,]*(?:\.\d+)?/', $text, $matches) !== 1) {
            return null;
        }

        $number = str_replace(',', '', $matches[0][0]);

        if (!preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/', $number, $parts)) {
            return null;
        }

        $fraction = str_pad($parts[2] ?? '', 2, '0');

        return ['minor' => ((int) $parts[1]) * 100 + (int) $fraction, 'currency' => $currency];
    }
}
