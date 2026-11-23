<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppContact;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\WhatCrmMessageNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OperationsMessageIngestionService
{
    public function __construct(
        private WhatCrmMessageNormalizer $normalizer,
        private OperationsConversationAddress $address
    ) {
    }

    public function incoming(array $payload): array
    {
        $data = $this->normalizer->normalize($payload);

        if (empty($data['normalized_phone'])) {
            throw new InvalidArgumentException(
                'Valid customer phone number required.'
            );
        }

        $data['normalized_phone'] = $this->address->contactKey($data['raw_phone'], $data['normalized_phone']);
        $providerId = $data['provider_message_id'];

        return $this->store($data, null, $providerId !== null && $providerId !== ''
            ? 'operations:incoming:' . hash('sha256', (string) $providerId)
            : null);
    }

    public function outgoing(
        array $payload,
        string $employeeId,
        ?string $providerMessageId = null,
        ?string $conversationId = null
    ): array {
        $data = $this->normalizer->normalize(
            array_merge($payload, [
                'direction' => 'outgoing',
                'agent_user_id' => $employeeId,
            ])
        );

        if (empty($data['normalized_phone'])) {
            throw new InvalidArgumentException(
                'Valid customer phone number required.'
            );
        }

        if ($conversationId === null) {
            $data['normalized_phone'] = $this->address->contactKey($data['raw_phone'], $data['normalized_phone']);
        }

        return $this->store(
            $data,
            $employeeId,
            $providerMessageId ? 'operations:' . substr($providerMessageId, 0, 489) : null,
            $conversationId
        );
    }

    private function store(
        array $data,
        ?string $employeeId,
        ?string $storedProviderId = null,
        ?string $conversationId = null
    ): array {
        return DB::transaction(function () use (
            $data,
            $employeeId,
            $storedProviderId,
            $conversationId
        ) {
            $conversation = $conversationId === null
                ? $this->lockOrCreateConversation($data)
                : WhatsAppConversation::query()->where('channel', 'operations')->lockForUpdate()->findOrFail($conversationId);

            if ($storedProviderId) {
                $existing = WhatsAppMessage::query()
                    ->where('provider_message_id', $storedProviderId)
                    ->where('conversation_id', $conversation->id)
                    ->first();

                if ($existing) {
                    return [
                        'success' => true,
                        'duplicate' => true,
                        'conversation_id' => $conversation->id,
                        'message_id' => $existing->id,
                    ];
                }
            }

            $direction = $employeeId
                ? 'outgoing'
                : 'incoming';

            $message = WhatsAppMessage::create([
                'conversation_id' => $conversation->id,
                'provider_message_id' => $storedProviderId,
                'direction' => $direction,
                'sender_type' => $employeeId
                    ? 'agent'
                    : 'customer',
                'sender_user_id' => $employeeId,
                'message_type' => $data['message_type'],
                'body' => $data['body'],
                'provider_status' =>
                    $data['provider_status'],
                'message_at' => $data['message_at'],
                'raw_payload' => $data['raw_payload'],
            ]);

            // No assignment and no lead/AI workflow.
            if (!$employeeId) {
                $conversation->unread_count =
                    (int) $conversation->unread_count + 1;

                if (Schema::hasColumn(
                    'whatsapp_conversations',
                    'last_customer_message_at'
                ) && (!$conversation->last_customer_message_at
                    || $message->message_at >= $conversation->last_customer_message_at)) {
                    $conversation->last_customer_message_at =
                        $data['message_at'];
                }
            }

            if (!$conversation->last_message_at || $message->message_at >= $conversation->last_message_at) {
                $conversation->last_message = $data['body'];
                $conversation->last_message_at = $data['message_at'];
            }

            $conversation->save();

            return [
                'success' => true,
                'duplicate' => false,
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
            ];
        });
    }

    private function lockOrCreateConversation(array $data): WhatsAppConversation
    {
        WhatsAppContact::query()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'normalized_phone' => $data['normalized_phone'],
            'name' => $data['customer_name'],
            'raw_phone' => $data['raw_phone'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Serialize contact lookup and conversation creation across workers.
        $contact = WhatsAppContact::query()
            ->where('normalized_phone', $data['normalized_phone'])
            ->lockForUpdate()
            ->firstOrFail();

        return $contact->operationsConversation()->lockForUpdate()->first()
            ?? $contact->operationsConversation()->create([
                'channel' => 'operations',
                'status' => 'open',
                'unread_count' => 0,
                'assigned_user_id' => null,
            ]);
    }
}
