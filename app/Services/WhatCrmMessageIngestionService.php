<?php

namespace App\Services;

use App\Models\WhatsAppContact;
use App\Models\WhatsAppAiAgentSetting;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\WhatsApp\InboundMessageContent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class WhatCrmMessageIngestionService
{
    /** A router handoff acknowledgement to send once the ingestion commits. */
    private ?array $pendingAcknowledgement = null;

    public function __construct(
        private WhatCrmMessageNormalizer $normalizer,
        private WhatCrmAgentResolver $agentResolver,
        private WhatsAppLeadResolverService $leadResolver,
        private WhatsAppLeadFollowupService $followupService,
        private WhatsAppAiBufferService $aiBufferService,
        private WhatsAppAiEligibilityService $aiEligibility,
        private WhatsAppAiStateService $aiState,
        private WhatsAppDeterministicRouterService $deterministicRouter,
        private WhatsAppPreLeadHandoffService $handoffService
    ) {
    }

    /**
     * Sales only (Operations shares the normalizer and is unchanged):
     * variables the WhatCRM automation did not fill in ("{{{senderMessage}}}")
     * are neither text, nor a name, nor an ID two different messages would
     * share; "img:<link>|<caption>" is an image.
     */
    private function withoutProviderArtefacts(array $data, array $payload): array
    {
        if ($data['direction'] !== 'incoming') {
            return $data;
        }

        $content = InboundMessageContent::parse($data['body'], $data['message_type'], $payload);
        $data['body'] = $content['body'];
        $data['message_type'] = $content['type'];
        // Shown in chat lists when the message has no text of its own.
        $data['preview'] = $content['body'] === null ? InboundMessageContent::label($content) : null;

        foreach (['provider_message_id', 'whatcrm_chat_id', 'customer_name'] as $field) {
            $data[$field] = InboundMessageContent::resolved($data[$field]);
        }

        return $data;
    }

    public function process(array $payload): array
    {
        $this->aiBufferService->clearStatus();
        $data = $this->withoutProviderArtefacts($this->normalizer->normalize($payload), $payload);

        if (empty($data['normalized_phone'])) {
            throw new InvalidArgumentException(
                'A valid WhatsApp phone number is required.'
            );
        }

        if (!empty($data['provider_message_id'])) {
            $duplicate = WhatsAppMessage::query()
                ->where(
                    'provider_message_id',
                    $data['provider_message_id']
                )
                ->with('conversation')
                ->first();

            if ($duplicate) {
                $aiBatch = $this->queueAiIfNeeded(
                    $duplicate,
                    $duplicate->conversation
                );

                return $this->response(
                    true,
                    $duplicate->conversation,
                    $duplicate,
                    $aiBatch
                );
            }
        }

        $this->pendingAcknowledgement = null;

        $response = DB::transaction(function () use ($data) {
            if (!empty($data['provider_message_id'])) {
                $duplicate = WhatsAppMessage::query()
                    ->where(
                        'provider_message_id',
                        $data['provider_message_id']
                    )
                    ->with('conversation')
                    ->first();

                if ($duplicate) {
                    $aiBatch = $this->queueAiIfNeeded(
                        $duplicate,
                        $duplicate->conversation
                    );

                    return $this->response(
                        true,
                        $duplicate->conversation,
                        $duplicate,
                        $aiBatch
                    );
                }
            }

            $contact = $this->findOrCreateContact($data);

            $contact = WhatsAppContact::query()
                ->whereKey($contact->id)
                ->lockForUpdate()
                ->first();

            if (!empty($data['provider_message_id'])) {
                $duplicate = WhatsAppMessage::query()
                    ->where(
                        'provider_message_id',
                        $data['provider_message_id']
                    )
                    ->with('conversation')
                    ->first();

                if ($duplicate) {
                    $aiBatch = $this->queueAiIfNeeded(
                        $duplicate,
                        $duplicate->conversation
                    );

                    return $this->response(
                        true,
                        $duplicate->conversation,
                        $duplicate,
                        $aiBatch
                    );
                }
            }

            $conversation = WhatsAppConversation::query()
            ->where('contact_id', $contact->id)
            ->where('channel', 'sales')
            ->lockForUpdate()
            ->first();

            if (!$conversation) {
                $conversation = WhatsAppConversation::create(
                    $this->conversationCreateAttributes([
                    'contact_id' => $contact->id,
                    'whatcrm_chat_id' => $data['whatcrm_chat_id'],
                    'status' => 'open',
                    'unread_count' => 0,
                    'channel' => 'sales',
                    ])
                );
            }

            $agent = $this->agentResolver->resolve(
                $data['agent_user_id'],
                $data['agent_name'],
                $data['whatcrm_agent_id']
            );

            if (
                $data['whatcrm_chat_id']
                && $conversation->whatcrm_chat_id !== $data['whatcrm_chat_id']
            ) {
                $conversation->whatcrm_chat_id = $data['whatcrm_chat_id'];
            }

            if (
                $data['direction'] === 'outgoing'
                && !empty($data['lead_id'])
            ) {
                $conversation->lead_id = $data['lead_id'];
            }

            if (
                $data['direction'] === 'outgoing'
                && $agent
            ) {
                $conversation->assigned_user_id = $agent->id;
            }

            $message = WhatsAppMessage::create([
                'conversation_id' => $conversation->id,
                'provider_message_id' => $data['provider_message_id'],
                'direction' => $data['direction'],
                'sender_type' => $data['direction'] === 'incoming'
                    ? 'customer'
                    : 'agent',
                'sender_user_id' => $data['direction'] === 'outgoing'
                    ? optional($agent)->id
                    : null,
                'message_type' => $data['message_type'],
                'body' => $data['body'],
                'provider_status' => $data['provider_status'],
                'message_at' => $data['message_at'],
                'raw_payload' => $data['raw_payload'],
            ]);

            $aiBatch = null;

            if ($data['direction'] === 'incoming') {
                $this->routeReviewInbound($message);

                $this->markCustomerActivity(
                    $conversation,
                    $message
                );

                $activeLead = $this->aiEligibility
                    ->activeLead($conversation);

                if ($activeLead) {
                    $this->aiEligibility->markHumanOwned(
                        $conversation,
                        $activeLead,
                        'active_lead_found'
                    );

                    $this->followupService
                        ->createForIncomingMessage(
                            $activeLead,
                            $message,
                            $data,
                            $conversation
                        );
                } else {
                    $this->markAiPreLead($conversation);

                    $routerResult = $this->deterministicRouter
                        ->route(
                            (string) $message->body,
                            $this->aiState->get($conversation),
                            (string) $message->message_type
                        );

                    if (!empty($routerResult['updates'])) {
                        $this->aiState->merge(
                            $conversation,
                            $routerResult['updates']
                        );
                    }

                    if (
                        ($routerResult['handoff'] ?? false)
                        || $this->shouldFallbackToCrmLead($data)
                    ) {
                        // Outgoing messages sent before the handoff in the same
                        // second (whole-second timestamps) do not block the ack.
                        $knownOutgoing = ($routerResult['handoff'] ?? false)
                            ? app(WhatsAppAiReplyService::class)->outgoingMessageIdsThisSecond((string) $conversation->id)
                            : [];

                        $handedOff = $this->handoffService->handoff(
                            $conversation,
                            $data,
                            $routerResult['reason']
                                ?? 'customer_requested_human',
                            $routerResult['priority']
                                ?? 'P2'
                        );

                        // A deterministic handoff (urgent, cancellation, human,
                        // discount, payment, catalog order) answers nothing: one
                        // fixed acknowledgement goes out after this commits.
                        if ($handedOff && ($routerResult['handoff'] ?? false)) {
                            $this->pendingAcknowledgement = [
                                'conversation_id' => (string) $conversation->id,
                                'reason' => (string) ($routerResult['reason'] ?? 'customer_requested_human'),
                                'text' => (string) $message->body,
                                'known_outgoing' => $knownOutgoing,
                            ];
                        }
                    }
                }

                $conversation->refresh();
                $conversation->unread_count =
                    (int) $conversation->unread_count + 1;
                $conversation->save();

                if ($this->aiEligibility->canAiOwn($conversation)) {
                    $aiBatch = $this->queueAiIfNeeded(
                        $message,
                        $conversation
                    );
                }
            }

            $conversation->last_message = $data['body'] ?? ($data['preview'] ?? null);
            $conversation->last_message_at = $data['message_at'];
            $conversation->save();

            return $this->response(
                false,
                $conversation,
                $message,
                $aiBatch
            );
        });

        $this->sendPendingAcknowledgement();

        return $response;
    }

    /**
     * After commit only, so the handoff is visible to the send gate; it can
     * never fail or delay the stored inbound message.
     */
    private function sendPendingAcknowledgement(): void
    {
        $pending = $this->pendingAcknowledgement;
        $this->pendingAcknowledgement = null;

        if ($pending === null) {
            return;
        }

        try {
            app(WhatsAppAiReplyService::class)->sendHandoffAcknowledgement($pending['conversation_id'], $pending['reason'], $pending['text'], $pending['known_outgoing'] ?? []);
        } catch (\Throwable $exception) {
            Log::warning('whatsapp.ai.handoff_ack_failed', ['conversation_id' => $pending['conversation_id'], 'exception' => get_class($exception)]);
        }
    }

    private function findOrCreateContact(array $data): WhatsAppContact
    {
        $contact = WhatsAppContact::query()
            ->where(
                'normalized_phone',
                $data['normalized_phone']
            )
            ->first();

        if (!$contact) {
            return WhatsAppContact::create([
                'name' => $data['customer_name'],
                'normalized_phone' => $data['normalized_phone'],
                'raw_phone' => $data['raw_phone'],
            ]);
        }

        $dirty = false;

        if (
            $data['customer_name']
            && $contact->name !== $data['customer_name']
        ) {
            $contact->name = $data['customer_name'];
            $dirty = true;
        }

        if (
            $data['raw_phone']
            && $contact->raw_phone !== $data['raw_phone']
        ) {
            $contact->raw_phone = $data['raw_phone'];
            $dirty = true;
        }

        if ($dirty) {
            $contact->save();
        }

        return $contact;
    }

    private function conversationCreateAttributes(array $attributes): array
    {
        if ($this->hasConversationColumn('conversation_owner')) {
            $attributes['conversation_owner'] = 'AI';
        }

        if ($this->hasConversationColumn('activity_version')) {
            $attributes['activity_version'] = 0;
        }

        return $attributes;
    }

    private function markCustomerActivity(
        WhatsAppConversation $conversation,
        WhatsAppMessage $message
    ): void {
        $changed = false;
        $activityAt = $message->message_at ?: now();

        if ($this->hasConversationColumn('last_customer_message_at')) {
            $conversation->last_customer_message_at = $activityAt;
            $changed = true;
        }

        if ($this->hasConversationColumn('last_conversation_activity_at')) {
            $conversation->last_conversation_activity_at = $activityAt;
            $changed = true;
        }

        if ($this->hasConversationColumn('activity_version')) {
            $conversation->activity_version =
                (int) $conversation->activity_version + 1;
            $changed = true;
        }

        if ($changed) {
            $conversation->save();
        }
    }

    private function markAiPreLead(
        WhatsAppConversation $conversation
    ): void {
        $reEntry = $this->hasConversationColumn('conversation_owner')
            && strtoupper((string) $conversation->conversation_owner) === 'HUMAN';

        $conversation->lead_id = null;
        $conversation->assigned_user_id = null;

        if ($this->hasConversationColumn('conversation_owner')) {
            $conversation->conversation_owner = 'AI';
        }

        if ($reEntry) {
            // Controlled repeat-customer re-entry: reached only when no active
            // lead exists for this phone (the previous enquiry is closed), so
            // existing ownership rules already allow AI. Start a clean enquiry:
            // previous handoff markers would block the inactivity handoff and
            // previous memory would contaminate the new enquiry. Historical
            // context stays available to the AI through the CRM lead history.
            foreach (['human_handoff_at', 'handoff_reason', 'handoff_priority', 'human_summary', 'ai_followup_activity_version', 'ai_followup_sent_at'] as $column) {
                if ($this->hasConversationColumn($column)) {
                    $conversation->{$column} = null;
                }
            }

            $this->aiState->reset($conversation);
        }

        $conversation->save();
    }

    private function response(
        bool $duplicate,
        ?WhatsAppConversation $conversation,
        WhatsAppMessage $message,
        ?WhatsAppAiReplyBatch $aiBatch = null
    ): array {
        return [
            'success' => true,
            'duplicate' => $duplicate,
            'message_id' => $message->id,
            'conversation_id' => optional($conversation)->id,
            'contact_id' => optional($conversation)->contact_id,
            'lead_id' => optional($conversation)->lead_id,
            'assigned_user_id' => optional($conversation)
                ->assigned_user_id,
            'ai_status' => $this->aiBufferService->lastStatus(),
            'ai_reply_batch_id' => optional($aiBatch)->id,
        ];
    }

    private function hasConversationColumn(string $column): bool
    {
        return Schema::hasTable('whatsapp_conversations')
            && Schema::hasColumn('whatsapp_conversations', $column);
    }

    private function queueAiIfNeeded(
        WhatsAppMessage $message,
        ?WhatsAppConversation $conversation = null
    ): ?WhatsAppAiReplyBatch {
        if (
            $message->direction !== 'incoming'
            || $message->ai_processed_at
        ) {
            return null;
        }

        $conversation = $conversation
            ?: $message->conversation
            ?: WhatsAppConversation::query()
                ->find($message->conversation_id);

        if (!$conversation) {
            return null;
        }

        return $this->aiBufferService->queue(
            $conversation,
            $message
        );
    }

    private function routeReviewInbound(WhatsAppMessage $message): void
    {
        try {
            app(\App\Services\Review\ReviewInboundRouter::class)
                ->handle($message);
        } catch (\Throwable $e) {
            Log::error('Review inbound routing failed', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function shouldFallbackToCrmLead(array $data): bool
    {
        if ($this->whatsappAiReady()) {
            return false;
        }

        return $this->hasLeadSourceDetails($data)
            || $this->hasRetailFallbackMapping();
    }

    private function whatsappAiReady(): bool
    {
        if (!Schema::hasTable('whatsapp_ai_agent_settings')) {
            return false;
        }

        try {
            return WhatsAppAiAgentSetting::active()->isReady();
        } catch (\Throwable) {
            return false;
        }
    }

    private function hasLeadSourceDetails(array $data): bool
    {
        foreach (
            [
                'product',
                'service',
                'date',
                'service_date',
                'city',
                'guest',
                'route',
                'origin',
                'destination',
                'occasion',
            ]
            as $key
        ) {
            if (trim((string) ($data[$key] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    private function hasRetailFallbackMapping(): bool
    {
        try {
            return app(WhatsAppProductAllocationService::class)
                ->hasRetailFallbackMapping();
        } catch (\Throwable) {
            return false;
        }
    }
}
