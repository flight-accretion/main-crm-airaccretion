<?php

namespace App\Services\WhatsApp;

/**
 * Deterministic last line of defence for customer-facing WhatsApp AI replies.
 *
 * The model is told the rules in its prompt, but prompt rules alone are not a
 * control. Every reply is checked here before it can be sent:
 * - no credentials, internal prompt labels or JSON scaffolding leak out;
 * - every URL must appear verbatim in the CRM data the model was given
 *   (no invented product links or pictures);
 * - every currency amount must appear in the CRM data the model was given
 *   (no invented prices or discounts);
 * - every cancellation, refund or reschedule term must be in that data too
 *   (no invented policy; a pending policy is never in it);
 * - no payment handles/links and no booking/payment/refund confirmations,
 *   which the AI has no authority to give.
 *
 * A rejected reply is never sent; the caller hands the conversation to a human.
 */
class WhatsAppAiReplyGuardService
{
    private const INTERNAL_MARKERS = [
        'crm runtime data',
        'return json only',
        'crm approved pricing data',
        'crm live product data',
        'website catalog data:',
        'system prompt',
        'developer message',
        'my instructions',
        'n8n',
    ];

    private const COMMITMENT_PATTERNS = [
        '/\byour\s+(?:booking|reservation|ride|seat|flight)\s+(?:is|has\s+been)\s+(?:confirmed|booked|reserved)\b/iu',
        '/\b(?:booking|reservation)\s+confirmed\b/iu',
        '/\b(?:we\s+have|i\s+have|we\'ve|i\'ve)\s+(?:received|got)\s+your\s+payment\b/iu',
        '/\bpayment\s+(?:is\s+)?(?:received|successful|confirmed)\b/iu',
        '/\b(?:your\s+)?(?:refund|cancellation)\s+(?:is|has\s+been)\s+(?:approved|processed|confirmed|done)\b/iu',
        '/\b(?:i|we)\s+(?:have\s+)?(?:cancelled|canceled)\s+your\b/iu',
        '/\bdiscount\s+(?:is\s+)?approved\b/iu',
    ];

    private const POLICY_TOPIC = '/\b(?:cancel\w*|refund\w*|non-?refundable|reschedul\w*)|रद्द|कैंसिल|कैंसल|रिफंड|रिफ़ंड|वापसी/iu';

    /** Terms a policy states; the key is what the approved data must also state. */
    private const POLICY_TERMS = [
        'full_refund' => '/\b(?:full(?:y)?|complete|100\s*%|poora|pura)\s+(?:refund\w*|paisa|amount)|पूरा\s+(?:रिफंड|रिफ़ंड|पैसा)/iu',
        'no_refund' => '/\bnon-?refundable\b|\b(?:no|not)\s+(?:be\s+)?refund\w*|\brefund\s+nahi/iu',
        'free_change' => '/\b(?:free|no[- ]cost|without\s+(?:any\s+)?(?:charge|fee|penalty)|no\s+(?:charge|fee|penalty)|free\s+of\s+(?:charge|cost))\b/iu',
        'charge' => '/\b(?:cancellation|rescheduling|reschedule)\s+(?:fee|charge|penalty)s?\b|\b(?:incur|deduct\w*)\b/iu',
    ];

    private const DISCOUNT_PATTERN = '/(?:\b\d{1,2}\s*%\s*off\b|\bdiscount(?:ed)?\s+(?:of|price|rate|offer)\b|\b(?:special|offer|festive|limited)\s+(?:price|offer|rate|deal)\b|\bflat\s+(?:₹|rs\.?|inr)?\s*\d|\bsave\s+(?:₹|rs\.?|inr)|\b(?:cashback|coupon|promo\s*code)\b)/iu';

    private const TAX_PATTERN = '/\b(?:gst|tax(?:es)?)\b/iu';

    private const AVAILABILITY_PATTERN = '/(?:\b(?:slots?|seats?)\s+(?:are\s+|is\s+)?(?:available|left|open|remaining)\b|\bavailable\s+(?:on|for)\s+(?:\d|today|tomorrow|tonight|this|next|mon|tue|wed|thu|fri|sat|sun)|\bonly\s+\d+\s+(?:slots?|seats?)\b|\b(?:fully\s+booked|sold\s+out|confirmed\s+availability)\b)/iu';

    /**
     * A claim that something can be done or is open at a specific date or
     * time, without booking inventory behind it ("we have yachts available
     * for this Saturday", "we can arrange it tomorrow", "Saturday ko
     * available hai"). Informational recommendations without a date pass.
     */
    private const AVAILABILITY_DATE_PATTERN = '/(?:\b(?:available|free|open|can\s+(?:definitely\s+|surely\s+|easily\s+)?(?:arrange|accommodate|book|do|organi[sz]e|confirm)|have\s+(?:a\s+)?(?:slots?|seats?|space|room|availability))\b[^.!?\n।]{0,60}?\b(?:today|tomorrow|tonight|this\s+(?:week(?:end)?|mon|tue|wed|thu|fri|sat|sun)[a-z]*|next\s+(?:week(?:end)?|mon|tue|wed|thu|fri|sat|sun)[a-z]*|on\s+(?:mon|tue|wed|thu|fri|sat|sun)[a-z]*|\d{1,2}(?:st|nd|rd|th)?\s+(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*|(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\s+\d{1,2}\b|\d{1,2}[\/-]\d{1,2}|\d{1,2}(?::\d{2})?\s*(?:am|pm)\b)|\b(?:today|tomorrow|tonight|aaj|kal|this\s+(?:week(?:end)?|mon|tue|wed|thu|fri|sat|sun)[a-z]*|next\s+(?:week(?:end)?|mon|tue|wed|thu|fri|sat|sun)[a-z]*|(?:mon|tues|wednes|thurs|fri|satur|sun)day)\b[^.!?\n।]{0,40}?\b(?:is|are|will\s+be)?\s*(?:available|free|open)\b(?:\s+(?:hai|hain|he))?|(?:आज|कल|परसों|\S*वार)[^.!?\n।]{0,40}उपलब्ध)/iu';

    private const PERSON_BASIS = '/(?:\bper\s*(?:person|head|pax|passenger|guest|adult|seat)\b|\/\s*(?:person|pax|head)\b|\beach\s+person\b|\bpp\b)/iu';

    private const VEHICLE_BASIS = '/(?:\bper\s*(?:flight|aircraft|helicopter|plane|yacht|boat|charter|booking|group|trip|sortie)\b|\bfor\s+the\s+(?:whole|entire|full)\s+(?:aircraft|helicopter|plane|yacht|boat|group|charter)\b)/iu';

    /**
     * Build a product-keyed index from the live Website Catalog response the
     * model was given. Only this structure is authoritative for prices/links.
     *
     * @param array $catalogData ['status' => 'ok', 'catalog' => [...], 'similar_services' => [...]]
     */
    public function catalogIndex(array $catalogData): array
    {
        $index = ['available' => ($catalogData['status'] ?? null) === 'ok', 'services' => [], 'all_urls' => []];

        $add = function (array $service, ?array $location) use (&$index): void {
            $id = (int) ($service['website_service_product_id'] ?? 0);

            if ($id <= 0) {
                return;
            }

            $urls = array_values(array_filter([
                $service['url'] ?? null,
                $service['filtered_url'] ?? null,
                $location['url'] ?? null,
            ]));
            $amounts = array_map('strval', array_keys($this->numbers((string) ($service['price'] ?? ''))));
            $addOns = [];

            foreach ((array) ($service['add_ons'] ?? []) as $addOn) {
                foreach (array_keys($this->numbers((string) ($addOn['price'] ?? ''))) as $amount) {
                    $addOns[$amount] = true;
                }
            }

            $occurrence = [
                'name' => (string) ($service['name'] ?? ''),
                'price' => $service['price'] ?? null,
                'amounts' => $amounts,
                'add_on_amounts' => array_map('strval', array_keys($addOns)),
                'price_type' => (string) ($service['price_type'] ?? ''),
                'duration_minutes' => $this->durations((string) ($service['duration'] ?? '')),
                'city' => (string) (($service['city'] ?? null) ?: ($location['city'] ?? '') ?: ($location['name'] ?? '')),
                'urls' => $urls,
                'text' => mb_strtolower(implode(' ', array_filter([
                    $service['price_type'] ?? null,
                    $service['ai_note'] ?? null,
                    implode(' ', (array) ($service['highlights'] ?? [])),
                ]))),
            ];

            if (!isset($index['services'][$id])) {
                $index['services'][$id] = $occurrence + ['conflict' => false];
            } else {
                $known = $index['services'][$id];

                if ($occurrence['amounts'] !== [] && $known['amounts'] !== [] && $occurrence['amounts'] != $known['amounts']) {
                    $index['services'][$id]['conflict'] = true;
                }

                $index['services'][$id]['urls'] = array_values(array_unique(array_merge($known['urls'], $urls)));
            }

            foreach ($urls as $url) {
                $index['all_urls'][$url] = $id;
            }
        };

        foreach ((array) ($catalogData['catalog'] ?? []) as $entry) {
            $location = is_array($entry['location'] ?? null) ? $entry['location'] : null;

            foreach (['services', 'similar_services'] as $key) {
                foreach ((array) ($entry[$key] ?? []) as $service) {
                    if (is_array($service)) {
                        $add($service, $location);
                    }
                }
            }
        }

        foreach ((array) ($catalogData['similar_services'] ?? []) as $service) {
            if (is_array($service)) {
                $add($service, null);
            }
        }

        return $index;
    }

    /**
     * Replace {{price:ID}} / {{link:ID}} tokens with the authoritative catalog
     * value (deterministic Laravel rendering). Unknown products or missing
     * prices are rejected instead of being guessed.
     *
     * @return array{reply:string, references:int[], error:?string}
     */
    public function renderCatalogTokens(string $reply, array $index): array
    {
        $references = [];
        $error = null;

        $rendered = preg_replace_callback('/\{\{\s*(price|link)\s*:\s*(\d+)\s*\}\}/iu', function ($match) use ($index, &$references, &$error) {
            $id = (int) $match[2];
            $service = $index['services'][$id] ?? null;

            if (!($index['available'] ?? false)) {
                $error = $error ?: 'price_unavailable';

                return $match[0];
            }

            if (!$service) {
                $error = $error ?: 'unknown_price_reference';

                return $match[0];
            }

            $references[$id] = true;

            if (strtolower($match[1]) === 'link') {
                if ($service['urls'] === []) {
                    $error = $error ?: 'unverified_url';

                    return $match[0];
                }

                return $service['urls'][0];
            }

            if ($service['conflict']) {
                $error = $error ?: 'price_conflict';

                return $match[0];
            }

            $price = trim((string) $service['price']);

            if ($price === '' || $service['amounts'] === []) {
                $error = $error ?: 'price_missing';

                return $match[0];
            }

            // A bare number from the catalog is rendered as rupees: the
            // Website Catalog API and the existing guard both use INR.
            return is_numeric(str_replace(',', '', $price))
                ? '₹' . number_format((float) str_replace(',', '', $price), floor((float) str_replace(',', '', $price)) == (float) str_replace(',', '', $price) ? 0 : 2)
                : $price;
        }, $reply);

        return ['reply' => (string) $rendered, 'references' => array_keys($references), 'error' => $error];
    }

    /**
     * Product-bound commercial checks: a quoted amount must belong to the
     * product the reply refers to (its price or one of its add-ons), and the
     * stated basis, duration, location, link, tax, discount and availability
     * claims must be supported by that product's catalog data.
     *
     * @param int[] $references website_service_product_id values the reply quotes
     */
    public function validateCommercial(string $reply, array $index, array $references, array $state = []): array
    {
        $references = array_values(array_unique(array_filter(array_map('intval', $references))));
        $referenced = array_intersect_key($index['services'] ?? [], array_flip($references));

        foreach ($references as $id) {
            if (!isset($index['services'][$id])) {
                return $this->reject('unknown_price_reference');
            }
        }

        if (preg_match_all('~(?:https?://|www\.)[^\s<>"\']+~iu', $reply, $urlMatches) > 0) {
            foreach ($urlMatches[0] as $url) {
                $url = rtrim($url, '.,;:!?)]}*_');
                $owner = $index['all_urls'][$url] ?? null;

                if ($owner !== null && $referenced !== [] && !isset($referenced[$owner])) {
                    $belongsToReferenced = false;

                    foreach ($referenced as $service) {
                        $belongsToReferenced = $belongsToReferenced || in_array($url, $service['urls'], true);
                    }

                    if (!$belongsToReferenced) {
                        return $this->reject('url_product_mismatch');
                    }
                }
            }
        }

        if (preg_match(self::DISCOUNT_PATTERN, $reply) === 1) {
            return $this->reject('unsupported_discount');
        }

        if (preg_match(self::AVAILABILITY_PATTERN, $reply) === 1 || preg_match(self::AVAILABILITY_DATE_PATTERN, $reply) === 1) {
            return $this->reject('unverified_availability');
        }

        if (preg_match(self::TAX_PATTERN, $reply) === 1) {
            $taxVerified = false;

            foreach ($referenced as $service) {
                $taxVerified = $taxVerified || preg_match(self::TAX_PATTERN, $service['text']) === 1;
            }

            if (!$taxVerified) {
                return $this->reject('unverified_tax');
            }
        }

        $amounts = $this->replyAmounts($this->withoutCustomerBudget($reply, $state));

        if ($amounts === []) {
            return ['valid' => true, 'reason' => null];
        }

        if (!($index['available'] ?? false)) {
            return $this->reject('price_unavailable');
        }

        if ($referenced === []) {
            return $this->reject('price_without_reference');
        }

        foreach ($referenced as $service) {
            if ($service['conflict']) {
                return $this->reject('price_conflict');
            }
        }

        foreach ($amounts as $amount) {
            $owned = false;

            foreach ($referenced as $service) {
                $owned = $owned
                    || in_array($amount, $service['amounts'], true)
                    || in_array($amount, $service['add_on_amounts'], true);
            }

            if ($owned) {
                continue;
            }

            foreach ($index['services'] as $id => $service) {
                if (!isset($referenced[$id]) && in_array($amount, $service['amounts'], true)) {
                    return $this->reject('price_product_mismatch');
                }
            }

            $anyPrice = false;

            foreach ($referenced as $service) {
                $anyPrice = $anyPrice || $service['amounts'] !== [];
            }

            return $this->reject($anyPrice ? 'unverified_price' : 'price_missing');
        }

        $replyPerson = preg_match(self::PERSON_BASIS, $reply) === 1;
        $replyVehicle = preg_match(self::VEHICLE_BASIS, $reply) === 1;

        foreach ($referenced as $service) {
            $catalogPerson = preg_match(self::PERSON_BASIS, $service['price_type']) === 1;
            $catalogVehicle = preg_match(self::VEHICLE_BASIS, $service['price_type']) === 1;

            if (($replyPerson && $catalogVehicle && !$catalogPerson) || ($replyVehicle && $catalogPerson && !$catalogVehicle)) {
                return $this->reject('price_basis_mismatch');
            }
        }

        $replyDurations = $this->durations($reply);

        if ($replyDurations !== []) {
            $known = [];

            foreach ($referenced as $service) {
                $known = array_merge($known, $service['duration_minutes']);
            }

            if ($known !== [] && array_diff($replyDurations, $known) !== []) {
                return $this->reject('price_duration_mismatch');
            }
        }

        $city = $this->normalizePlace((string) ($state['city'] ?? ''));

        if ($city !== '') {
            foreach ($referenced as $service) {
                $serviceCity = $this->normalizePlace($service['city']);

                if ($serviceCity !== '' && !str_contains($serviceCity, $city) && !str_contains($city, $serviceCity)) {
                    return $this->reject('price_location_mismatch');
                }
            }
        }

        return ['valid' => true, 'reason' => null];
    }

    /** @return string[] normalized currency amounts quoted in the reply */
    /**
     * Removes the customer's own stated budget where the reply names it as
     * the budget ("your budget of ₹5000", "₹5,000 budget"). The same figure
     * attached to a product ("the Mini Yacht is ₹5000") is still a price claim.
     */
    private function withoutCustomerBudget(string $reply, array $state): string
    {
        $minor = app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class)->budgetMinor($state['budget'] ?? null);

        if ($minor === null) {
            return $reply;
        }

        $amount = '(?:₹|\bINR\b|\bRs\.?|\brs\b)?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)\s*(k\b|thousand\b)?';
        $patterns = [
            '/\bbudget\s+(?:of|is|was|:)?\s*(?:around|about|approx(?:imately|\.)?|up\s+to|under)?\s*'.$amount.'/iu',
            '/'.$amount.'\s*budget\b/iu',
        ];

        foreach ($patterns as $pattern) {
            $reply = (string) preg_replace_callback($pattern, function (array $m) use ($minor) {
                $value = (float) str_replace(',', '', $m[1]) * (empty($m[2]) ? 1 : 1000);

                return (int) round($value * 100) === $minor ? ' your budget ' : $m[0];
            }, $reply);
        }

        return $reply;
    }

    private function replyAmounts(string $reply): array
    {
        $pattern = '/(?:₹|\bINR\b|\bRs\.?|\brupees?\b|\brs\b)\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)|([0-9][0-9,]*(?:\.[0-9]{1,2})?)\s*(?:\/-|₹|\bINR\b|\brupees?\b|\brs\b|\bk\b)/iu';
        $amounts = [];

        if (preg_match_all($pattern, $reply, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $raw = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
                $amount = $this->normalizeNumber($raw);

                if ($amount === null) {
                    continue;
                }

                if (preg_match('/\bk\b/iu', $match[0]) === 1) {
                    $amount = $this->normalizeNumber((string) ((float) $amount * 1000));
                }

                $amounts[$amount] = true;
            }
        }

        return array_map('strval', array_keys($amounts));
    }

    /** @return int[] durations in minutes */
    private function durations(string $text): array
    {
        $minutes = [];

        if (preg_match_all('/(\d+(?:\.\d+)?)\s*(minutes?|mins?|hours?|hrs?)\b/iu', $text, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $value = (float) $match[1];
                $minutes[] = (int) round(str_starts_with(strtolower($match[2]), 'h') ? $value * 60 : $value);
            }
        }

        return array_values(array_unique($minutes));
    }

    private function normalizePlace(string $place): string
    {
        return trim((string) preg_replace('/[^a-z]+/', ' ', mb_strtolower($place)));
    }

    public function validate(string $reply, string $grounding, ?string $approvedData = null): array
    {
        $reply = trim($reply);

        if ($reply === '') {
            return $this->reject('empty_reply');
        }

        $maxLength = max(200, (int) config('whatcrm.ai_reply_max_chars', 1500));

        if (mb_strlen($reply) > $maxLength) {
            return $this->reject('reply_too_long');
        }

        if ($this->containsSecret($reply)) {
            return $this->reject('secret_leak');
        }

        $lower = mb_strtolower($reply);

        foreach (self::INTERNAL_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                return $this->reject('internal_prompt_leak');
            }
        }

        if (preg_match('/^\s*[\{\[]/u', $reply) === 1 && json_decode($reply, true) !== null) {
            return $this->reject('structured_output_leak');
        }

        if ($this->containsPaymentDetails($reply)) {
            return $this->reject('unauthorized_payment_details');
        }

        foreach (self::COMMITMENT_PATTERNS as $pattern) {
            if (preg_match($pattern, $reply) === 1) {
                return $this->reject('unauthorized_commitment');
            }
        }

        if ($this->hasUnverifiedPolicy($reply, $approvedData ?? $grounding)) {
            return $this->reject('unverified_policy');
        }

        // Catalog tokens are filled in after this check; any other placeholder
        // was never going to be, and must not reach the customer.
        if (self::hasUnresolvedPlaceholder((string) preg_replace('/\{\{\s*catalog_(?:price|budget_gap)\s*:\s*K[1-9][0-9]?\s*\}\}/iu', '', $reply))) {
            return $this->reject('unresolved_placeholder');
        }

        $unverifiedUrl = $this->firstUnverifiedUrl($reply, $grounding);

        if ($unverifiedUrl !== null) {
            return $this->reject('unverified_url');
        }

        if ($this->hasUnverifiedAmount($reply, $grounding)) {
            return $this->reject('unverified_price');
        }

        return ['valid' => true, 'reason' => null];
    }

    /**
     * Internal markers that must never be in a sent text: template tokens
     * (complete or broken), withheld-price markers, CRM identifiers and empty
     * template values. Links are excluded: their address may hold an ID.
     */
    public static function hasUnresolvedPlaceholder(string $text): bool
    {
        $text = (string) preg_replace('~https?://[^\s<>"{}]+~iu', ' ', $text);

        return preg_match(
            '/\{\{|\}\}|\$\{|\{\$|<%|\[amount withheld|\b(?:catalog_price|catalog_budget_gap|website_service_product_id|price_references)\b|\{\s*(?:price|link)\s*:|\[(?:price|link)\s*:|%7B%7B'
            .'|\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b|(?<![\p{L}])undefined(?![\p{L}])|\[object Object\]/iu',
            $text
        ) === 1;
    }

    private function reject(string $reason): array
    {
        return ['valid' => false, 'reason' => $reason];
    }

    private function hasUnverifiedPolicy(string $reply, string $grounding): bool
    {
        $stated = $this->policyTerms($reply);

        return $stated !== [] && array_diff($stated, $this->policyTerms($grounding)) !== [];
    }

    /** @return string[] terms stated in sentences about cancellation, refund or rescheduling ("48 hour", "full_refund") */
    private function policyTerms(string $text): array
    {
        $terms = [];

        foreach (preg_split('/[!?\n।]+|\.(?=\s|$)/u', $text) ?: [] as $sentence) {
            if (preg_match(self::POLICY_TOPIC, $sentence) !== 1) {
                continue;
            }

            foreach (self::POLICY_TERMS as $term => $pattern) {
                if (preg_match($pattern, $sentence) === 1) {
                    $terms[] = $term;
                }
            }

            preg_match_all('/(\d{1,3})\s*-?\s*(%|percent|प्रतिशत|hours?|hrs?|ghante|घंटे|घंटों|days?|din|दिन|दिनों)(?![\p{L}\p{M}])/iu', $sentence, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $unit = mb_strtolower($match[2]);
                $terms[] = (int) $match[1].' '.match (true) {
                    in_array($unit, ['%', 'percent', 'प्रतिशत'], true) => 'percent',
                    in_array($unit, ['day', 'days', 'din', 'दिन', 'दिनों'], true) => 'day',
                    default => 'hour',
                };
            }
        }

        return array_values(array_unique($terms));
    }

    private function containsSecret(string $reply): bool
    {
        return preg_match(
            '/(?:\bsk-[A-Za-z0-9_\-]{16,}|\bAIza[0-9A-Za-z_\-]{20,}|-----BEGIN [A-Z ]*PRIVATE KEY-----|\bBearer\s+[A-Za-z0-9\-_\.=]{20,}|\bapi[_\- ]?key\s*[:=])/u',
            $reply
        ) === 1;
    }

    private function containsPaymentDetails(string $reply): bool
    {
        return preg_match(
            '/(?:upi:\/\/|\b[a-z0-9.\-_]{2,}@(?:ybl|okaxis|oksbi|okhdfcbank|okicici|paytm|upi|apl|ibl|axl)\b|\bifsc\s*[:\-]?\s*[a-z]{4}0[a-z0-9]{6}\b|\b(?:account|a\/c)\s*(?:no|number)\.?\s*[:\-]?\s*\d{9,18}\b|\b(?:rzp\.io|razorpay\.me|paytm\.me|pay\.google\.com|phonepe\.com\/pay)\b)/iu',
            $reply
        ) === 1;
    }

    private function firstUnverifiedUrl(string $reply, string $grounding): ?string
    {
        if (preg_match_all('~(?:https?://|www\.)[^\s<>"\']+~iu', $reply, $matches) < 1) {
            return null;
        }

        $normalizedGrounding = str_replace('\\/', '/', $grounding);

        foreach ($matches[0] as $url) {
            $url = rtrim($url, '.,;:!?)]}*_');

            if ($url === '' || !str_contains($normalizedGrounding, $url)) {
                return $url;
            }
        }

        return null;
    }

    private function hasUnverifiedAmount(string $reply, string $grounding): bool
    {
        $pattern = '/(?:₹|\bINR\b|\bRs\.?|\brupees?\b|\brs\b)\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)|([0-9][0-9,]*(?:\.[0-9]{1,2})?)\s*(?:\/-|₹|\bINR\b|\brupees?\b|\brs\b|\bk\b)/iu';

        if (preg_match_all($pattern, $reply, $matches, PREG_SET_ORDER) < 1) {
            return false;
        }

        $groundingNumbers = $this->numbers($grounding);

        foreach ($matches as $match) {
            $raw = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
            $amount = $this->normalizeNumber($raw);

            if ($amount === null) {
                continue;
            }

            if (preg_match('/\bk\b/iu', $match[0]) === 1) {
                $amount = $this->normalizeNumber((string) ((float) $amount * 1000));
            }

            if (!isset($groundingNumbers[$amount])) {
                return true;
            }
        }

        return false;
    }

    private function numbers(string $text): array
    {
        $numbers = [];

        if (preg_match_all('/[0-9][0-9,]*(?:\.[0-9]+)?/u', $text, $matches) > 0) {
            foreach ($matches[0] as $raw) {
                $normalized = $this->normalizeNumber($raw);

                if ($normalized !== null) {
                    $numbers[$normalized] = true;
                }
            }
        }

        return $numbers;
    }

    private function normalizeNumber(string $raw): ?string
    {
        $raw = str_replace(',', '', trim($raw));

        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }

        $value = (float) $raw;

        return floor($value) == $value
            ? (string) (int) $value
            : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
