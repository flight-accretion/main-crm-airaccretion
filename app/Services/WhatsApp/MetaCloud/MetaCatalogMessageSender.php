<?php

namespace App\Services\WhatsApp\MetaCloud;

use App\Models\WhatsAppConversation;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatsApp\CustomerServiceWindow;
use App\Support\WhatsAppPhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Sends one native catalog message to a Sales conversation and records it in
 * that same CRM conversation. Transport: the direct Meta WhatsApp Cloud API
 * with the Sales META_WHATSAPP_* credentials. Normal Sales text, media and
 * template messages stay on WhatCRM, and Operations never uses this.
 *
 * The recipient always comes from the conversation's own contact and the
 * sender from configuration: nothing the model produced can choose either.
 * The Sales channel and the existing 24-hour customer window are checked
 * again here. Callers must already hold the batch send claim.
 *
 * Outcomes: accepted, rejected (definitely not sent), uncertain (may have
 * been sent: never retry, never fall back), not_sent (blocked before any
 * request).
 */
class MetaCatalogMessageSender
{
    private MetaWhatsAppCloudClient $client;

    private CatalogMessageBuilder $builder;

    private CustomerServiceWindow $window;

    private WhatCrmMessageIngestionService $ingestion;

    public function __construct(
        MetaWhatsAppCloudClient $client,
        CatalogMessageBuilder $builder,
        CustomerServiceWindow $window,
        WhatCrmMessageIngestionService $ingestion
    ) {
        $this->client = $client;
        $this->builder = $builder;
        $this->window = $window;
        $this->ingestion = $ingestion;
    }

    public function send(WhatsAppConversation $conversation, Collection $items, string $body): array
    {
        if (($conversation->channel ?? 'sales') !== 'sales') {
            return $this->notSent('wrong_channel');
        }

        $contact = $conversation->contact;

        if (!$contact) {
            return $this->notSent('contact_missing');
        }

        if (!($this->window->status($conversation)['open'] ?? false)) {
            return $this->notSent('customer_window_closed');
        }

        try {
            $to = WhatsAppPhoneNumber::e164((string) ($contact->normalized_phone ?: $contact->raw_phone), null, false);
            $retailerIds = $items->pluck('retailer_id')->map(fn ($id) => (string) $id)->values()->all();
            $payload = $this->builder->build(
                $to,
                trim((string) config('meta_catalog.catalog_id')),
                $retailerIds,
                $body,
                (string) config('meta_whatsapp.catalog.list_header', 'Recommended options'),
                (string) config('meta_whatsapp.catalog.section_title', 'Recommended')
            );
        } catch (InvalidArgumentException $exception) {
            return $this->notSent('invalid_payload');
        }

        $messageType = $payload['interactive']['type'];
        $result = $this->client->send($payload);

        if ($result['outcome'] !== MetaWhatsAppCloudClient::OUTCOME_ACCEPTED) {
            Log::warning('crm.whatsapp.catalog_send_not_accepted', [
                'conversation_id' => $conversation->id,
                'outcome' => $result['outcome'],
                'error_code' => $result['error_code'],
                'error_category' => $result['error_category'],
                'http_status' => $result['http_status'],
            ]);

            return $result + ['message_type' => $messageType, 'retailer_ids' => $retailerIds, 'crm_message_id' => null];
        }

        $crmMessageId = null;

        try {
            $stored = $this->ingestion->process([
                'message_id' => $result['message_id'],
                'chat_id' => $conversation->whatcrm_chat_id,
                'number' => $to,
                'customer_name' => $contact->name,
                'message' => $this->storedBody($body, $items),
                'message_type' => $messageType,
                'direction' => 'outgoing',
                'message_at' => now()->toIso8601String(),
                'status' => 'accepted',
                'agent_user_id' => null,
                'raw_payload' => [
                    'crm_outbound' => true,
                    'transport' => 'meta_cloud_api',
                    'catalog' => [
                        'message_type' => $messageType,
                        'catalog_id' => $payload['interactive']['action']['catalog_id'],
                        'retailer_ids' => $retailerIds,
                        'product_names' => $items->pluck('name')->values()->all(),
                    ],
                    // Credentials are never part of the payload.
                    'meta_request' => $payload,
                    'meta_response' => ['message_id' => $result['message_id']],
                ],
            ]);
            $crmMessageId = data_get($stored, 'message_id');
        } catch (Throwable $exception) {
            // The customer has the message; the chat record failed. Never resend.
            Log::error('crm.whatsapp.catalog_message_record_failed', [
                'conversation_id' => $conversation->id,
                'exception' => get_class($exception),
            ]);
        }

        return $result + ['message_type' => $messageType, 'retailer_ids' => $retailerIds, 'crm_message_id' => $crmMessageId];
    }

    private function storedBody(string $body, Collection $items): string
    {
        $names = $items->pluck('name')->filter()->map(fn ($name) => '• '.trim((string) $name))->implode("\n");

        return trim($body)."\n\n[Catalog".($items->count() > 1 ? ' – '.$items->count().' products' : '')."]\n".$names;
    }

    private function notSent(string $reason): array
    {
        return [
            'outcome' => 'not_sent',
            'message_id' => null,
            'http_status' => null,
            'error_code' => $reason,
            'error_category' => $reason === 'customer_window_closed' ? 'customer_window_closed' : 'precondition',
            'message_type' => null,
            'retailer_ids' => [],
            'crm_message_id' => null,
        ];
    }
}
