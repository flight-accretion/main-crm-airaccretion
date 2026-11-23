<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppConversation;
use Carbon\Carbon;

class CustomerServiceWindow
{
    public function status(WhatsAppConversation $conversation): array
    {
        // The window belongs to this specific conversation.
        // Sales and Operations conversations remain independent.
        $message = $conversation->messages()
            ->where('direction', 'incoming')
            ->orderByRaw(
                'COALESCE(message_at, created_at) DESC'
            )
            ->orderByDesc('created_at')
            ->first();

        if (!$message) {
            return [
                'open' => false,
                'expires_at' => null,
                'reason' => 'no_customer_message',
            ];
        }

        $customerAt = $message->message_at
            ?: $message->created_at;

        if (!$customerAt) {
            return [
                'open' => false,
                'expires_at' => null,
                'reason' => 'missing_customer_timestamp',
            ];
        }

        $expiresAt = Carbon::parse($customerAt)
            ->addHours(24);

        $open = now()->lt($expiresAt);

        return [
            'open' => $open,
            'expires_at' => $expiresAt->toIso8601String(),
            'reason' => $open ? 'open' : 'expired',
        ];
    }
}
