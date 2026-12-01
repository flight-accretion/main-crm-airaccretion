<?php

namespace App\Services\Payments;

class PaymentReferenceExtractor
{
    public static function fromNarration(?string $narration): array
    {
        if (!$narration) {
            return [];
        }

        $references = [];

        // Read-only and conservative. Every extracted ID must contain a digit,
        // so ordinary words ("Reference confirmed by accounts") never match.
        // A plain ID is 8-35 letters/digits. After an explicit "label:" an ID may
        // also contain internal "/" or "-" (NEFT: ABCD/12345, UTR: 12345678-AB),
        // up to the 150-character column. An over-long ID is skipped, never truncated.
        // Slash-delimited narrations (UPI/668446048064/NAME/BANK) keep "/" as a
        // field separator so names and banks are not absorbed into the ID.
        $plain = '((?=[A-Za-z0-9]*\d)[A-Za-z0-9]{8,35})(?![A-Za-z0-9])';
        $labelled = '((?=[A-Za-z0-9\/-]*\d)[A-Za-z0-9](?:[A-Za-z0-9]|[\/-](?=[A-Za-z0-9])){7,149})(?![A-Za-z0-9]|[\/-][A-Za-z0-9])';
        $rails = '(?:UPI|UTR|RRN|NEFT|IMPS|RTGS)';
        $labels = '(?:transaction\s*(?:id|no)?|txn\s*(?:id|no)?|bank\s*ref(?:erence)?|reference\s*(?:id|no)?)';

        $patterns = [
            // Razorpay payment IDs
            '/(?<![A-Za-z0-9])(pay_[A-Za-z0-9]{8,})(?![A-Za-z0-9])/i',

            // Explicit "UTR: ...", "NEFT # ..." IDs (internal / and - allowed)
            '/\b' . $rails . '\s*[:#]\s*' . $labelled . '/i',

            // Slash/hyphen-delimited rails: UPI/668446048064/..., IMPS-12345678
            '/\b' . $rails . '\s*[\/-]\s*' . $plain . '/i',

            // Explicit "Transaction ID: ...", "Bank ref = ..." (internal / and - allowed)
            '/\b' . $labels . '\s*[:#=]\s*' . $labelled . '/i',

            // Space/hyphen-separated labels: "txn no 12345678"
            '/\b' . $labels . '(?:\s+|\s*-\s*)' . $plain . '/i',

            // Legacy 12-digit reference followed by UPI
            '/(?<!\d)(\d{12})(?!\d)\s+UPI\b/i',
        ];

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $narration, $matches);

            foreach ($matches[1] ?? [] as $value) {
                $references[] = $value;
            }
        }

        return array_values(array_unique($references));
    }

    public static function forPayment(
        ?string $storedReference,
        ?string $narration
    ): array {
        $references = [];

        if (trim((string) $storedReference) !== '') {
            $references[] = trim($storedReference);
        }

        return array_values(array_unique(array_merge(
            $references,
            self::fromNarration($narration)
        )));
    }
}