<?php

namespace App\Services;

use Illuminate\Support\Str;

class WhatsAppDeterministicRouterService
{
    /**
     * High-confidence, zero-token routing that runs before any AI call.
     * Immediate handoffs (in priority order): urgent air ambulance,
     * cancellation request, explicit human request, discount approval request.
     * Ambiguous wording is left to the AI (needs_human), which sees the same rules.
     */
    public function route(string $message, array $state = [], ?string $messageType = null): array
    {
        $text = $this->normalize($message);
        $updates = [];
        $family = $this->serviceFamily($text);

        // A catalog cart/order submission is buying intent: a salesperson
        // takes over. It confirms no booking, payment, slot or sale.
        if (strtolower((string) $messageType) === 'order') {
            $updates['initial_booking_intent'] = true;

            return $this->handoff('catalog_order_intent', 'P2', $updates);
        }

        if ($family) {
            $updates['service_family'] = $family;
        }

        if (
            ($family === 'air_ambulance' || ($state['service_family'] ?? null) === 'air_ambulance')
            && $this->isUrgent($text)
        ) {
            return $this->handoff('urgent_air_ambulance', 'P1', $updates);
        }

        // Other medical transport families (registered in
        // config/whatsapp_service_families.php, enabled only after owner
        // confirmation) hand over just as fast.
        if (
            ($this->isMedicalFamily($family) || $this->isMedicalFamily($state['service_family'] ?? null))
            && $this->isUrgent($text)
        ) {
            return $this->handoff('urgent_medical_transport', 'P1', $updates);
        }

        if ($this->isCancellationRequest($text)) {
            return $this->handoff('cancellation_request', 'P1', $updates);
        }

        if ($this->isHumanRequest($text)) {
            return $this->handoff('customer_requested_human', 'P2', $updates);
        }

        if ($this->isDiscountRequest($text)) {
            return $this->handoff('discount_approval_request', 'P2', $updates);
        }

        if ($this->matchesAny($text, [
            'send payment link',
            'share payment link',
            'send me the payment link',
            'send me payment link',
            'pay now',
            'i want to pay',
            'we want to pay',
            'ready to pay',
            'i will make payment',
            'payment link bhejo',
            'payment link bhej do',
            'payment karna hai',
        ])) {
            $updates['initial_payment_intent'] = true;
        }

        if ($this->matchesAny($text, [
            'i want to book',
            'we want to book',
            'please book',
            'book this',
            'book it',
            'i want to reserve',
            'please reserve',
            'reserve this',
            'confirm my booking',
            'confirm our booking',
            'i want to finalize',
            'book karna hai',
            'book kar do',
            'booking kar do',
        ])) {
            $updates['initial_booking_intent'] = true;
        }

        return [
            'handoff' => false,
            'reason' => null,
            'priority' => null,
            'updates' => $updates,
        ];
    }

    private function handoff(string $reason, string $priority, array $updates): array
    {
        return [
            'handoff' => true,
            'reason' => $reason,
            'priority' => $priority,
            'updates' => $updates,
        ];
    }

    private function isUrgent(string $text): bool
    {
        return $this->matchesAny($text, [
            'urgent', 'urgently', 'emergency', 'asap', 'immediately', 'right now',
            'critical', 'serious condition', 'icu', 'ventilator', 'today itself',
            'jaldi', 'turant', 'abhi', 'तुरंत', 'जल्दी', 'आपातकाल',
        ]);
    }

    private function isCancellationRequest(string $text): bool
    {
        if (!preg_match('/\b(?:cancel|cancell?ation|cancelled|canceled)\b|रद्द|कैंसिल/u', $text)) {
            return false;
        }

        // Negations and informational questions are not cancellation requests.
        if (preg_match(
            '/\b(?:don\'?t|do not|dont|not|no need to|never|won\'?t|wouldn\'?t)\s+(?:want\s+to\s+|need\s+to\s+|have\s+to\s+)?cancel|\bcancel\s+(?:nahi|nahin|mat)\b|\bmat\s+cancel|\bcancell?ation\s+(?:policy|charges?|fees?|terms|rules)\b|\bwhat\s+(?:if|is|are)\b.*\bcancel|\bif\s+i\s+cancel\b|\bcan\s+i\s+cancel\s+later\b/u',
            $text
        )) {
            return false;
        }

        return (bool) preg_match(
            '/\b(?:please\s+|pls\s+|plz\s+|kindly\s+)?cancel\s+(?:my|the|this|our|it|booking|ride|flight|order|reservation)\b|\b(?:want|need|would like|wish)\s+to\s+cancel\b|\bcancell?ation\s+(?:request|kar|karna|karo)\b|\bcancel\s+(?:kar|karna|karo|kardo|kar\s+do|karwa)|\bcancel\s+(?:it|please|pls|plz)\b|^cancel\b|रद्द\s+कर|कैंसिल\s+कर/u',
            $text
        );
    }

    private function isHumanRequest(string $text): bool
    {
        return (bool) preg_match(
            '/\b(?:call me|call back|callback|connect me|speak to|speak with|talk to|talk with|baat karni|baat karao|baat kara do|call karo|call kar do)\b|\b(?:human|representative|real person|live agent|customer care|customer support|sales executive)\b|\b(?:your|the|sales|support)\s+agent\b|\bagent\s+se\s+baat\b|\bwhatsapp me\b|\bकॉल\s+कर/u',
            $text
        );
    }

    private function isDiscountRequest(string $text): bool
    {
        return (bool) preg_match(
            '/\b(?:give|want|need|any|extra|additional|special|more)\s+(?:a\s+|some\s+)?discount\b|\b(?:give|get|offer|provide|do)\s+(?:me|us)\s+(?:a\s+|some\s+|any\s+)?(?:\d+\s*%\s*)?discount\b|\b(?:can|could|will|may)\s+(?:i|we)\s+(?:get|have)\s+(?:a\s+|some\s+|any\s+)?(?:\d+\s*%\s*)?discount\b|\b\d+\s*%\s*(?:discount|off)\b|\bdiscount\s+(?:do|dedo|de do|milega|chahiye|please|pls|kar)\b|\b(?:reduce|lower|kam)\s+(?:the\s+)?(?:price|rate|cost|amount)\b|\b(?:price|rate|amount)\s+kam\b|\bkuch\s+kam\b|\bbest\s+(?:final\s+)?price\s+(?:do|dedo|de do|please|pls)\b|छूट/u',
            $text
        );
    }

    /**
     * Phrase matching on word boundaries ("agent" must not match
     * "travel agent" unless the phrase list says so; "book" must not match
     * "facebook").
     */
    private function matchesAny(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/u';

            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The service family a text (a customer message or a CRM product name)
     * names, using the same deterministic phrase rules as routing.
     */
    public function serviceFamilyOf(string $text): ?string
    {
        return $this->serviceFamily($this->normalize($text));
    }

    private function serviceFamily(string $text): ?string
    {
        return $this->registryFamily($text, true)
            ?? $this->builtInFamily($text)
            ?? $this->registryFamily($text, false);
    }

    /**
     * Enabled families from config/whatsapp_service_families.php. Disabled
     * (unconfirmed) families are never returned.
     */
    private function registryFamily(string $text, bool $checkFirst): ?string
    {
        foreach ((array) config('whatsapp_service_families.families', []) as $family => $definition) {
            if (
                !filter_var($definition['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
                || (bool) ($definition['check_first'] ?? false) !== $checkFirst
            ) {
                continue;
            }

            $phrases = array_values(array_filter(array_map(
                fn ($phrase) => mb_strtolower(trim((string) $phrase)),
                (array) ($definition['phrases'] ?? [])
            )));

            if ($phrases !== [] && $this->containsAny($text, $phrases)) {
                return (string) $family;
            }
        }

        return null;
    }

    private function isMedicalFamily(?string $family): bool
    {
        if ($family === null || $family === '' || $family === 'air_ambulance') {
            return false;
        }

        $definition = config('whatsapp_service_families.families.'.$family);

        return is_array($definition)
            && filter_var($definition['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && (bool) ($definition['medical_urgent'] ?? false);
    }

    private function builtInFamily(string $text): ?string
    {
        if (
            $this->containsAny($text, [
                'air ambulance',
                'medical flight',
                'patient transfer',
                'hospital transfer',
                'icu',
                'stretcher',
                'organ transfer',
                'medical evacuation',
            ])
        ) {
            return 'air_ambulance';
        }

        if ($this->containsAny($text, ['yacht', 'cruise'])) {
            return 'yacht';
        }

        if ($this->containsAny($text, ['speed boat', 'speedboat'])) {
            return 'speed_boat';
        }

        if ($this->containsAny($text, ['hot air balloon', 'balloon ride'])) {
            return 'hot_air_balloon';
        }

        if (
            $this->containsAny($text, [
                'chardham',
                'char dham',
                'vaishnodevi',
                'vaishno devi',
                'ujjain',
                'omkareshwar',
                'kedarnath',
            ])
        ) {
            return 'pilgrimage';
        }

        if (
            $this->containsAny($text, [
                'private jet',
                'private aircraft',
                'aircraft charter',
                'plane charter',
            ])
        ) {
            return 'private_aircraft_charter';
        }

        if (
            $this->containsAny($text, [
                'helicopter charter',
                'heli charter',
                'charter helicopter',
            ])
        ) {
            return 'private_helicopter_charter';
        }

        if (
            $this->containsAny($text, [
                'plane ride',
                'airplane ride',
                'flight ride',
            ])
        ) {
            return 'plane_joyride';
        }

        if (
            !$this->containsAny($text, ['helicopter tour'])
            && $this->containsAny($text, [
                'helicopter ride',
                'helicopter joyride',
                'heli ride',
            ])
        ) {
            return 'helicopter_joyride';
        }

        return null;
    }

    private function normalize(string $text): string
    {
        // Devanagari spellings of the Latin phrases below are recognised the
        // same way (WhatsAppHindiTerms); Latin-only text is unchanged.
        $text = \App\Services\WhatsApp\WhatsAppHindiTerms::withLatin($text);

        return trim(
            preg_replace('/\s+/', ' ', Str::lower($text)) ?: ''
        );
    }

    private function containsAny(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (Str::contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }
}
