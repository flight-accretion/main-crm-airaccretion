<?php

namespace App\Services\WhatsApp;

/**
 * Data minimisation for text sent to the AI provider (FIX-07).
 *
 * Removes identifiers the sales conversation does not need: phone numbers,
 * e-mail addresses, UPI handles, bank account/card numbers, IFSC codes and
 * payment/transaction references. Ordinary sales details (dates, passenger
 * counts, prices, cities) are kept. The CRM database and the WhatCRM delivery
 * workflow are untouched: this only shapes AI-bound text.
 */
class WhatsAppAiPrivacyRedactor
{
    public const WITHHELD = 'Withheld for privacy';

    public static function redact(?string $text): string
    {
        $text = (string) $text;

        if ($text === '') {
            return $text;
        }

        $patterns = [
            // e-mail
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu' => '[email removed]',
            // UPI handle (name@bank)
            '/\b[a-z0-9.\-_]{2,}@[a-z]{2,}\b/iu' => '[payment handle removed]',
            // IFSC
            '/\b[A-Z]{4}0[A-Z0-9]{6}\b/u' => '[bank code removed]',
            // payment / transaction references
            '/\b(?:utr|rrn|txn|transaction|payment|reference|ref)\s*(?:id|no\.?|number|#)?\s*[:#\-]?\s*[A-Z0-9]{8,}\b/iu' => '[payment reference removed]',
            // account / card numbers (12-19 digits, optional spaces or dashes)
            '/(?<!\d)(?<!\d,)\+?(?:\d[ \-]?){11,18}\d(?!\d|,\d)/u' => '[number removed]',
        ];

        $text = (string) preg_replace(array_keys($patterns), array_values($patterns), $text);

        // Phone numbers: any run of digits with +, spaces, dashes or brackets that
        // holds 10-15 digits. Dates, counts and prices (fewer digits or commas) stay.
        return (string) preg_replace_callback(
            '/(?<!\w)(?<!\d,)\+?\(?\d[\d \-()]{7,20}\d(?!\d|,\d)/u',
            function ($match) {
                // A date such as 30-08-2026 (optionally followed by a time) is not a phone.
                if (preg_match('/\b\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{2,4}\b/', $match[0]) === 1) {
                    return $match[0];
                }

                $digits = strlen((string) preg_replace('/\D/', '', $match[0]));

                return $digits >= 10 && $digits <= 15 ? '[phone removed]' : $match[0];
            },
            $text
        );
    }
}
