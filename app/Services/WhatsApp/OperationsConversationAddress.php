<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppConversation;
use App\Support\WhatsAppPhoneNumber;
use InvalidArgumentException;

class OperationsConversationAddress
{
    public function contactKey(string $rawPhone, string $legacyKey): string
    {
        $address = $this->number($rawPhone);
        $digits = substr($address, 1);
        // Keep short explicit international numbers distinct from local contact keys.
        $fullKey = strlen($digits) <= 10 ? $address : $digits;
        $legacy = WhatsAppConversation::query()
            ->where('channel', 'operations')
            ->whereHas('contact', fn ($query) => $query->where('normalized_phone', $legacyKey))
            ->with('contact')
            ->first();

        if (!$legacy) {
            return strlen($legacyKey) === 10 && $this->number($legacyKey) === $address ? $legacyKey : $fullKey;
        }

        try {
            return $this->recipient($legacy) === $address ? $legacyKey : $fullKey;
        } catch (InvalidArgumentException) {
            // Keep mixed historic conversations intact and route a new receipt by its full number.
            return $fullKey;
        }
    }

    public function recipient(WhatsAppConversation $conversation): string
    {
        // The shared contact's raw number can be updated by Sales. Operations
        // replies use the address recorded by their own inbound webhook.
        $addresses = $conversation->messages()
            ->where('direction', 'incoming')
            ->whereNotNull('raw_payload->number')
            ->select('raw_payload->number as received_number')
            ->distinct()
            ->get()
            ->map(fn ($message) => $this->number($message->received_number))
            ->unique();

        if ($addresses->count() > 1) {
            throw new InvalidArgumentException('This Operations conversation has conflicting customer numbers. Review it before replying.');
        }

        return $addresses->first() ?? $this->number(
            $conversation->contact?->normalized_phone ?: $conversation->contact?->raw_phone
        );
    }

    public function number(?string $rawPhone, ?string $countryCode = null): string
    {
        $digits = preg_replace('/\D+/', '', (string) $rawPhone);
        if (str_starts_with(ltrim((string) $rawPhone), '+') && strlen($digits) >= 7 && strlen($digits) <= 15) {
            return '+' . $digits;
        }

        return WhatsAppPhoneNumber::e164($rawPhone, $countryCode);
    }
}
