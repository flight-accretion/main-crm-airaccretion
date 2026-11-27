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

        $patterns = [
            // Razorpay payment IDs
            '/(?<![A-Za-z0-9])(pay_[A-Za-z0-9]{8,})(?![A-Za-z0-9])/i',

            // Explicit UPI, UTR, NEFT, IMPS, RTGS, RRN IDs
            '/\b(?:UPI|UTR|RRN|NEFT|IMPS|RTGS)\s*[:\/#-]\s*([A-Za-z0-9]{8,35})\b/i',

            // Explicit transaction or bank references
            '/\b(?:transaction\s*(?:id|no)?|txn\s*(?:id|no)?|bank\s*ref(?:erence)?|reference\s*(?:id|no)?)\s*[:#=\s-]+\s*([A-Za-z0-9]{8,35})\b/i',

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