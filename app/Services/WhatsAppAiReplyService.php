<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadAllocationLog;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\WhatsAppAiAgentSetting;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class WhatsAppAiReplyService
{
    /** Whether the message being answered made an explicit catalog choice (set in updateAiState). */
    private bool $selectedThisTurn = false;

    /** Set by catalogPlan() when an explicit resend request was refused. */
    private bool $resendRefused = false;

    /** Whether the provider confirmed the last catalog set reached the customer. */
    private bool $resendPreviousConfirmed = false;

    public function __construct(
        private WhatsAppOpenAiClient $openAi,
        private WhatCrmOutboundMessageService $outbound,
        private WhatsAppProductAllocationService $allocator,
        private WhatsAppLeadFollowupService $followupService,
        private LeadProductRoutingService $productRouter,
        private LeadSourceDataHydrationService $sourceDataHydrator,
        private WhatsAppAiEligibilityService $aiEligibility,
        private WhatsAppAiStateService $aiState,
        private WhatsAppRequiredFieldsService $requiredFields
    ) {
    }

    public function processDue(int $limit = 25): array
    {
        if (
            !Schema::hasTable('whatsapp_ai_agent_settings')
            || !Schema::hasTable('whatsapp_ai_reply_batches')
        ) {
            return [
                'processed' => 0,
                'failed' => 0,
                'skipped' => 'ai_tables_missing',
            ];
        }

        $setting = WhatsAppAiAgentSetting::active();

        if (!$setting->isReady()) {
            return [
                'processed' => 0,
                'failed' => 0,
                'skipped' => 'ai_disabled_or_not_configured',
            ];
        }

        if (!$this->supportsDeliveryTracking()) {
            // Fail closed: without delivery tracking duplicate-send protection
            // cannot be guaranteed. Due batches are closed (no job retry loop);
            // conversations fall to the inactivity handoff.
            $this->skipDueBatchesWithoutDeliveryTracking();

            return [
                'processed' => 0,
                'failed' => 0,
                'skipped' => 'ai_delivery_tracking_missing',
            ];
        }

        $this->recoverStaleProcessingBatches();

        $this->expireStalePendingBatches();

        $batches = WhatsAppAiReplyBatch::query()
            ->where('status', 'pending')
            ->where('process_after', '<=', now())
            ->orderBy('process_after')
            ->limit($limit)
            ->get();

        $processed = 0;
        $failed = 0;

        foreach ($batches as $batch) {
            try {
                if ($this->processBatch($batch->id, $setting)) {
                    $processed++;
                }
            } catch (\Throwable $exception) {
                $failed++;

                // WhatsAppAiReplyBatch::query()
                //     ->whereKey($batch->id)
                //     ->update([
                //         'status' => 'failed',
                //         'error' => \App\Support\SecretRedactor::message($exception),
                //         'processed_at' => now(),
                //         'updated_at' => now(),
                //     ]);

                Log::error(
                    'WhatsApp AI reply batch failed',
                    [
                        'batch_id' => $batch->id,
                        'error' => \App\Support\SecretRedactor::message($exception),
                    ]
                );
            }
        }

        return [
            'processed' => $processed,
            'failed' => $failed,
        ];
    }

    /**
     * Process one due batch.
     *
     * Concurrency model (multi-container safe, no cache lock relied on):
     * - claimBatch() moves the batch pending -> processing with a conditional
     *   UPDATE while holding the conversation row lock (SELECT ... FOR UPDATE),
     *   so exactly one worker per conversation can hold a processing batch.
     * - No database transaction is held across the AI network call.
     * - claimSend() is the single linearization point for outbound delivery:
     *   ownership, the global kill switch and batch state are rechecked under
     *   the conversation row lock and the batch is marked "sending" in the
     *   same transaction. Human takeover committed before that point blocks
     *   the send; takeover after it cannot recall a message the provider has
     *   already accepted (documented limitation).
     */
    public function processBatch(
        string $batchId,
        ?WhatsAppAiAgentSetting $setting = null
    ): bool {
        $setting = $setting ?: WhatsAppAiAgentSetting::active();

        if (!$setting->isReady()) {
            return false;
        }

        if (!$this->supportsDeliveryTracking()) {
            $this->skipDueBatchesWithoutDeliveryTracking($batchId);

            return false;
        }

        $batch = $this->claimBatch($batchId);

        if (!$batch) {
            return false;
        }

        try {
            return $this->processClaimedBatch($batch, $setting);
        } catch (\Throwable $exception) {
            $batch->refresh();

            // A send that was started but not confirmed is uncertain: never resend.
            WhatsAppAiReplyBatch::query()
                ->whereKey($batch->id)
                ->where('status', 'processing')
                ->update([
                    'status' => 'failed',
                    'delivery_status' => $batch->delivery_status === 'sending'
                        ? 'uncertain'
                        : $batch->delivery_status,
                    'error' => \App\Support\SecretRedactor::message($exception),
                    'processed_at' => now(),
                    'updated_at' => now(),
                ]);

            throw $exception;
        }
    }

    public function claimBatch(string $batchId): ?WhatsAppAiReplyBatch
    {
        return DB::transaction(function () use ($batchId) {
            $candidate = WhatsAppAiReplyBatch::query()
                ->whereKey($batchId)
                ->where('status', 'pending')
                ->where('process_after', '<=', now())
                ->first();

            if (!$candidate) {
                return null;
            }

            $lockedConversation = WhatsAppConversation::query()
                ->whereKey($candidate->conversation_id)
                ->lockForUpdate()
                ->first();

            if (!$lockedConversation) {
                return null;
            }

            $alreadyProcessing = WhatsAppAiReplyBatch::query()
                ->where('conversation_id', $candidate->conversation_id)
                ->where('status', 'processing')
                ->exists();

            if ($alreadyProcessing) {
                return null;
            }

            $batch = WhatsAppAiReplyBatch::query()
                ->whereKey($batchId)
                ->where('status', 'pending')
                ->where('process_after', '<=', now())
                ->lockForUpdate()
                ->first();

            if (!$batch) {
                return null;
            }

            if ($this->isStaleBatch($batch)) {
                $batch->update([
                    'status' => 'skipped',
                    'processed_at' => now(),
                    'error' => 'Skipped stale WhatsApp AI batch.',
                ]);

                return null;
            }

            $claimed = WhatsAppAiReplyBatch::query()
                ->whereKey($batch->id)
                ->where('status', 'pending')
                ->where('process_after', '<=', now())
                ->update([
                    'status' => 'processing',
                    'locked_at' => now(),
                    'error' => null,
                    'updated_at' => now(),
                ]);

            if ($claimed !== 1) {
                return null;
            }

            return $batch->refresh();
        }, 3);
    }

    private function processClaimedBatch(
        WhatsAppAiReplyBatch $batch,
        WhatsAppAiAgentSetting $setting
    ): bool {
        $relations = [
            'contact',
            'lead.client',
            'lead.representative',
            'lead.leadFollowups',
            'assignedUser',
        ];

        if (Schema::hasTable('lead_rides')) {
            $relations[] = 'lead.rideSegments';
        }

        $conversation = WhatsAppConversation::query()
            ->with($relations)
            ->find($batch->conversation_id);

        if (!$conversation) {
            $this->closeBatch($batch, 'failed', 'WhatsApp conversation was not found.');

            return false;
        }

        if (!$this->aiEligibility->canAiOwn($conversation)) {
            $this->skipBatch($batch);

            return false;
        }

        $messages = $this->pendingIncomingMessages($conversation, $batch);

        if ($messages->isEmpty()) {
            $batch->update([
                'status' => 'skipped',
                'processed_at' => now(),
                'message_ids' => [],
            ]);

            return false;
        }

        // Customer opt-out (disabled by default): handled before any AI call,
        // so an opt-out request never reaches the sales model.
        $optOutResult = $this->handleOptOut($conversation, $messages, $batch);

        if ($optOutResult !== null) {
            return $optOutResult;
        }

        $contextMessages = $this->contextMessages($conversation, $setting, $messages);

        try {
            $aiResult = $this->openAi->generateReply(
                $setting,
                $conversation,
                $messages,
                Product::query()
                    ->where('status', 1)
                    ->orderBy('product')
                    ->get(array_merge([
                        'id',
                        'product',
                        'website_service_type_id',
                        'is_private',
                        'is_airambulance',
                    ], app(\App\Services\WhatsApp\ProductServiceFamilyService::class)->selectColumns())),
                $contextMessages
            );
        } catch (\Throwable $exception) {
            app(\App\Services\WhatsApp\WhatsAppAiUsageRecorder::class)->record('reply', [
                'usage' => ['reported' => false],
                'outcome' => 'failed',
            ], $batch->id, $conversation->id);

            // AI unavailable: never lose the enquiry. Close the batch as failed
            // and route the customer to the existing human workflow.
            $this->closeBatch($batch, 'failed', \App\Support\SecretRedactor::message($exception));
            $this->handoffWithoutReply($conversation, $messages, $batch, 'ai_processing_failed', 'P3', 'failed');

            throw $exception;
        }

        app(\App\Services\WhatsApp\WhatsAppAiUsageRecorder::class)->record(
            'reply',
            (array) ($aiResult['_usage'] ?? ['usage' => ['reported' => false], 'outcome' => 'completed']),
            $batch->id,
            $conversation->id
        );

        $batch->refresh();

        if ($batch->status !== 'processing') {
            return false;
        }

        $conversation->refresh();

        if (!$this->aiEligibility->canAiOwn($conversation)) {
            $this->skipBatch($batch);

            return false;
        }

        if (!($aiResult['output_valid'] ?? true)) {
            return $this->handoffWithoutReply($conversation, $messages, $batch, 'ai_output_invalid', 'P3');
        }

        $photo = $this->productPhoto($conversation, $aiResult, $messages)
            ?? $this->mediaAcknowledgement($conversation, $aiResult, $messages);
        $withoutPhoto = $aiResult;

        if ($photo !== null) {
            // The CRM answers itself: the AI can neither send a photo nor see an attachment.
            $aiResult['reply'] = $photo['text'];
            $aiResult['reply_guard'] = ['valid' => true, 'reason' => null];
            $aiResult['catalog_products'] = [];
        }

        if (!data_get($aiResult, 'reply_guard.valid', true)) {
            Log::warning('whatsapp.ai.reply_rejected', [
                'batch_id' => $batch->id,
                'conversation_id' => $conversation->id,
                'reason' => data_get($aiResult, 'reply_guard.reason'),
            ]);

            $this->updateAiState($conversation, $aiResult);

            return $this->handoffWithoutReply(
                $conversation,
                $messages,
                $batch,
                'ai_reply_rejected_' . (data_get($aiResult, 'reply_guard.reason') ?: 'unknown'),
                'P3'
            );
        }

        $state = $this->updateAiState($conversation, $aiResult);

        // An availability or budget question alone is not a handoff: the AI
        // keeps the conversation (mandatory triggers keep priority).
        $aiResult = $this->keepNonMandatoryHandoffWithAi($state, $aiResult, (string) optional($messages->last())->body, (string) $conversation->id);

        if ($photo !== null) {
            if (\App\Services\WhatsApp\WhatsAppSafeReplies::handoffCategory($this->canonicalHandoffReason($state, $aiResult)) === 'general') {
                $aiResult['needs_human'] = false;
            } else {
                // A booking, payment, complaint or human request comes first.
                $aiResult['reply'] = data_get($withoutPhoto, 'reply_guard.valid', true) ? ($withoutPhoto['reply'] ?? '') : '';
            }
        }

        if ($this->shouldHandoff($state, $aiResult)) {
            // One canonical reason for both the state and the AI's own signal,
            // so a booking/payment request is never treated as something else.
            $reason = $this->canonicalHandoffReason($state, $aiResult);
            $category = \App\Services\WhatsApp\WhatsAppSafeReplies::handoffCategory($reason);
            $customerText = (string) optional($messages->last())->body;

            // One closing reply before the handoff, through the same guarded
            // send gate. Flag off (default): only for a CRM-qualified booking or
            // payment, exactly as before. Flag on: every non-urgent handoff, with
            // a fixed text when the AI has none. Urgent cases are handed over
            // first (below).
            $closingDue = $this->handoffAcknowledgementEnabled()
                ? $category !== 'urgent'
                : in_array($this->handoffReason($state), ['ready_to_book', 'ready_to_pay'], true);

            if ($closingDue) {
                $closing = trim((string) ($aiResult['reply'] ?? ''));
                $delivery = $this->claimAndDeliver(
                    $batch,
                    $closing !== '' || !$this->handoffAcknowledgementEnabled() ? (string) ($aiResult['reply'] ?? '') : \App\Services\WhatsApp\WhatsAppSafeReplies::handoffAcknowledgement($reason, $this->customerLanguage((string) $conversation->id, $customerText, $state))
                );

                if ($delivery === 'accepted') {
                    $this->markAiResponseActivity($conversation);
                }
            }

            $knownOutgoing = $category === 'urgent' ? $this->outgoingMessageIdsThisSecond((string) $conversation->id) : [];

            app(WhatsAppPreLeadHandoffService::class)
                ->handoff(
                    $conversation,
                    $this->handoffData($conversation, $aiResult),
                    $reason,
                    $this->handoffPriority($state, $aiResult, $reason),
                    $this->handoffSummary($state, $reason, (string) ($aiResult['needs_human_reason'] ?? ''))
                );

            if ($category === 'urgent') {
                $this->sendHandoffAcknowledgement((string) $conversation->id, $reason, $customerText, $knownOutgoing);
            }

            $this->markMessagesProcessed($messages, $batch);

            WhatsAppAiReplyBatch::query()
                ->whereKey($batch->id)
                ->whereIn('status', ['processing'])
                ->update([
                    'status' => 'handoff',
                    'processed_at' => now(),
                    'assigned_user_id' => null,
                    'detected_product' => $state['product_name'] ?? ($aiResult['product'] ?? null),
                    'message_ids' => json_encode($messages->pluck('id')->values()->all()),
                    'updated_at' => now(),
                ]);

            return true;
        }

        $latestText = (string) optional($messages->last())->body;
        $this->resendRefused = false;
        $this->resendPreviousConfirmed = false;
        $plan = $this->catalogPlan($aiResult, $state, $conversation, $latestText);
        $replyText = (string) $aiResult['reply'];

        if ($plan === null && $this->resendRefused) {
            // The AI's text may announce cards that will not follow: a fixed
            // line pointing to the options already in the chat goes instead.
            // "Shared above" only when the provider confirmed the last set;
            // after an uncertain send the line claims no delivery.
            $replyText = \App\Services\WhatsApp\WhatsAppSafeReplies::resendRefused(
                $this->customerLanguage((string) $conversation->id, $latestText, $state),
                $this->resendPreviousConfirmed
            );
        }

        $delivery = $this->claimAndDeliver(
            $batch,
            $replyText,
            null,
            $photo === null ? $plan : null,
            null,
            $photo['image'] ?? null
        );

        if ($delivery === 'rejected') {
            return $this->handoffWithoutReply($conversation, $messages, $batch, 'ai_reply_rejected_unresolved_placeholder', 'P3');
        }

        if ($delivery === 'blocked') {
            $this->skipBatch($batch);

            return false;
        }

        if ($delivery === 'uncertain') {
            // The customer may or may not have received the reply. It is never
            // resent; a human checks WhatsApp and continues the conversation.
            $this->handoffWithoutReply($conversation, $messages, $batch, 'ai_delivery_uncertain', 'P2', 'failed');

            return false;
        }

        if ($delivery !== 'accepted') {
            return false;
        }

        $this->markMessagesProcessed($messages, $batch);

        $batch->update([
            'status' => 'sent',
            'processed_at' => now(),
            'assigned_user_id' => null,
            'detected_product' => $state['product_name'] ?? ($aiResult['product'] ?? null),
            'message_ids' => $messages->pluck('id')->values()->all(),
        ]);

        $this->markAiResponseActivity($conversation);

        return true;
    }

    /**
     * Guarded outbound delivery shared by replies, closing replies and the
     * inactivity follow-up.
     *
     * The last check before the provider: a text, caption or acknowledgement
     * that still holds an internal token is never sent ('rejected').
     *
     * @param array{url: string, name: string}|null $image a verified photo; $body becomes its caption
     * @return string accepted|blocked|not_sent|uncertain|rejected
     */
    public function claimAndDeliver(
        WhatsAppAiReplyBatch $batch,
        string $body,
        ?int $expectedActivityVersion = null,
        ?array $catalogPlan = null,
        ?callable $sendPermitted = null,
        ?array $image = null
    ): string {
        if (\App\Services\WhatsApp\WhatsAppAiReplyGuardService::hasUnresolvedPlaceholder($body)) {
            Log::error('whatsapp.ai.unresolved_placeholder_blocked', [
                'batch_id' => $batch->id,
                'conversation_id' => $batch->conversation_id,
                'batch_type' => $batch->batch_type,
            ]);

            return 'rejected';
        }

        if (!$this->claimSend($batch, $body, $expectedActivityVersion, $sendPermitted)) {
            return 'blocked';
        }

        $conversation = WhatsAppConversation::query()
            ->with('contact')
            ->find($batch->conversation_id);

        if ($catalogPlan !== null && $conversation) {
            // Same claim, same logical reply: the AI text becomes the body of
            // the native catalog message instead of a second message.
            $catalogDelivery = $this->deliverCatalog($batch, $conversation, $body, $catalogPlan);

            if ($catalogDelivery !== null) {
                return $catalogDelivery;
            }
            // null: Meta definitely did not send it. Fall through to the
            // normal text reply under the same claim (not a resend).
            // Never claim cards that were not delivered: a reply presenting
            // options names them in the text instead.
            $fallbackBody = self::catalogTextFallbackBody($body, $catalogPlan['items']);

            if ($fallbackBody !== $body && !\App\Services\WhatsApp\WhatsAppAiReplyGuardService::hasUnresolvedPlaceholder($fallbackBody)) {
                $body = $fallbackBody;
                WhatsAppAiReplyBatch::query()->whereKey($batch->id)->update(['outbound_body' => $body, 'updated_at' => now()]);
            }
        }

        try {
            $message = [
                'number' =>
                    optional($conversation->contact)->normalized_phone
                    ?: optional($conversation->contact)->raw_phone,
                'name' => optional($conversation->contact)->name,
                'message' => $body,
                'chat_id' => $conversation->whatcrm_chat_id,
                'conversation_id' => $conversation->id,
                'agent_user_id' => null,
                'assigned_agent_user_id' => null,
                'assigned_agent' => null,
            ];
            $outboundResult = $image === null
                ? $this->outbound->sendText($message)
                : $this->outbound->sendMessage(['message_type' => 'image', 'media_url' => $image['url'], 'caption' => $body] + $message);
        } catch (\Throwable $exception) {
            // The request may or may not have reached the provider: never resend.
            $this->closeBatch(
                $batch,
                'failed',
                \App\Support\SecretRedactor::message($exception),
                'uncertain'
            );

            return 'uncertain';
        }

        if (($outboundResult['code'] ?? null) === 'CUSTOMER_WINDOW_CLOSED') {
            $this->closeBatch(
                $batch,
                'skipped',
                'Customer 24-hour window closed before AI reply.',
                'not_sent'
            );

            return 'not_sent';
        }

        if (
            ($outboundResult['success'] ?? false) !== true
            || (
                empty($outboundResult['provider_message_id'])
                && data_get($outboundResult, 'whatcrm_response.success') !== true
            )
        ) {
            $this->closeBatch(
                $batch,
                'failed',
                'WhatsApp provider acceptance could not be verified.',
                'uncertain'
            );

            return 'uncertain';
        }

        WhatsAppAiReplyBatch::query()
            ->whereKey($batch->id)
            ->update([
                'delivery_status' => 'accepted',
                'provider_message_id' => $outboundResult['provider_message_id'] ?? null,
                'response_message_id' => $outboundResult['crm_message_id'] ?? null,
                'send_accepted_at' => now(),
                'updated_at' => now(),
            ]);

        $this->flagInFlightOverride($batch);

        $batch->refresh();

        return 'accepted';
    }

    /**
     * Text fallback after a definitely rejected catalog message: if the reply
     * presents options but names none of them, list the verified option names.
     */
    public static function catalogTextFallbackBody(string $body, $items): string
    {
        $names = collect($items)->pluck('name')->map(fn ($name) => trim((string) $name))->filter()->values();
        $text = mb_strtolower($body);

        if ($names->isEmpty() || !\App\Services\WhatsAppOpenAiClient::presentsOptions($body)
            || $names->contains(fn ($name) => mb_strpos($text, mb_strtolower(explode(',', $name)[0])) !== false)) {
            return $body;
        }

        return rtrim($body)."\n\n".$names->map(fn ($name) => '• '.$name)->implode("\n");
    }

    /**
     * Native catalog delivery under an already-held send claim.
     *
     * @return string|null accepted|uncertain|not_sent, or null when Meta
     *                     definitely did not send it and the text reply may go instead
     */
    private function deliverCatalog(
        WhatsAppAiReplyBatch $batch,
        WhatsAppConversation $conversation,
        string $body,
        array $catalogPlan
    ): ?string {
        $result = app(\App\Services\WhatsApp\MetaCloud\MetaCatalogMessageSender::class)
            ->send($conversation, $catalogPlan['items'], $body);

        $catalogColumns = [
            'delivery_channel' => 'meta_catalog',
            'catalog_message_type' => $result['message_type'],
            'catalog_retailer_ids' => json_encode($catalogPlan['retailer_ids']),
            'catalog_error_code' => $result['error_code'],
            'updated_at' => now(),
        ];

        if ($result['outcome'] === 'accepted') {
            WhatsAppAiReplyBatch::query()
                ->whereKey($batch->id)
                ->update($catalogColumns + [
                    'catalog_delivery_status' => 'accepted',
                    'delivery_status' => 'accepted',
                    'provider_message_id' => $result['message_id'],
                    'response_message_id' => $result['crm_message_id'],
                    'send_accepted_at' => now(),
                ]);

            $this->flagInFlightOverride($batch);
            $batch->refresh();

            return 'accepted';
        }

        if ($result['outcome'] === 'uncertain') {
            WhatsAppAiReplyBatch::query()->whereKey($batch->id)
                ->update($catalogColumns + ['catalog_delivery_status' => 'uncertain']);
            $this->closeBatch($batch, 'failed', 'Catalog message acceptance could not be verified ('.$result['error_code'].').', 'uncertain');

            return 'uncertain';
        }

        if ($result['error_category'] === 'customer_window_closed') {
            WhatsAppAiReplyBatch::query()->whereKey($batch->id)
                ->update($catalogColumns + ['catalog_delivery_status' => 'rejected']);
            $this->closeBatch($batch, 'skipped', 'Customer 24-hour window closed before AI reply.', 'not_sent');

            return 'not_sent';
        }

        // Rejected by Meta or blocked before any request: nothing reached the
        // customer, so the same reply goes out as normal text.
        WhatsAppAiReplyBatch::query()->whereKey($batch->id)
            ->update(array_merge($catalogColumns, [
                'delivery_channel' => 'whatcrm_text',
                'catalog_delivery_status' => 'rejected',
            ]));

        if ($result['error_category'] === 'token_invalid' || $result['error_category'] === 'permission_denied') {
            Log::error('crm.whatsapp.catalog_send_credentials', [
                'batch_id' => $batch->id,
                'error_category' => $result['error_category'],
            ]);
        }

        return null;
    }

    /**
     * Catalog items the backend authorizes for this reply, or null.
     */
    private function catalogPlan(array $aiResult, array $state, WhatsAppConversation $conversation, ?string $latestCustomerText = null): ?array
    {
        // Native delivery, including explicit resends, is independently gated.
        if (!app(\App\Services\MetaCatalog\CatalogEligibilityService::class)->sendingEnabled()) {
            return null;
        }

        $selected = (array) ($aiResult['catalog_products'] ?? []);
        $candidates = (array) ($aiResult['_catalog_candidates'] ?? []);

        if (
            $selected === []
            && \App\Services\WhatsApp\MetaCloud\CatalogSelectionService::isExplicitResendRequest($latestCustomerText)
            && Schema::hasTable('meta_catalog_products')
        ) {
            // The customer asked to see the options again but the AI returned
            // no cards: the server resends the last set itself, under the same
            // gap, daily cap, uncertainty and eligibility rules.
            try {
                $last = app(\App\Services\WhatsApp\MetaCloud\CatalogSelectionService::class)->lastSetForResend((string) $conversation->id);
                [$selected, $candidates] = [$last['refs'], $last['map']];
            } catch (\Throwable $exception) {
                $selected = [];
            }
        }

        if ($selected === [] || mb_strlen(trim((string) ($aiResult['reply'] ?? ''))) > \App\Services\WhatsApp\MetaCloud\CatalogMessageBuilder::MAX_BODY) {
            return null;
        }

        if (data_get($aiResult, '_catalog_meta.excluded.budget_strict') === true) {
            // Nothing fits a strict budget: no cards until the customer agrees
            // to see options above it (the reply asks).
            Log::info('crm.whatsapp.catalog_not_sent', [
                'conversation_id' => $conversation->id,
                'reason' => 'strict_budget_none_within',
            ]);

            return null;
        }

        try {
            $selection = app(\App\Services\WhatsApp\MetaCloud\CatalogSelectionService::class)->resolve(
                $selected,
                $candidates,
                $state,
                (string) $conversation->id,
                // Only the newest customer message can ask for a resend.
                $latestCustomerText,
                (array) ($aiResult['_catalog_locations'] ?? [])
            );
        } catch (\Throwable $exception) {
            Log::warning('crm.whatsapp.catalog_selection_failed', [
                'conversation_id' => $conversation->id,
                'exception' => get_class($exception),
            ]);

            return null;
        }

        if ($selection['retailer_ids'] === []) {
            if (
                in_array($selection['reason'], ['resent_too_soon', 'previous_delivery_uncertain', 'resend_limit_reached', 'recently_sent'], true)
                && \App\Services\WhatsApp\MetaCloud\CatalogSelectionService::isExplicitResendRequest($latestCustomerText)
            ) {
                $this->resendRefused = true;
                $this->resendPreviousConfirmed = $this->lastCatalogDeliveryConfirmed((string) $conversation->id);
            }

            if (!in_array($selection['reason'], ['none_selected', 'sending_disabled'], true)) {
                Log::info('crm.whatsapp.catalog_not_sent', [
                    'conversation_id' => $conversation->id,
                    'reason' => $selection['reason'],
                ]);
            }

            return null;
        }

        return $selection;
    }

    /**
     * Residual race boundary (documented, cannot be closed without provider
     * recall): a human takeover or kill switch committed AFTER claimSend() but
     * before the provider accepted the message. Detected here without locks so
     * the human sees it in the batch record and logs; nothing is resent.
     */
    private function flagInFlightOverride(WhatsAppAiReplyBatch $batch): void
    {
        $owner = WhatsAppConversation::query()
            ->whereKey($batch->conversation_id)
            ->value('conversation_owner');
        $killSwitch = !WhatsAppAiAgentSetting::active()->isReady();

        if (strtoupper((string) $owner) !== 'HUMAN' && !$killSwitch) {
            return;
        }

        $reason = $killSwitch ? 'kill switch' : 'human takeover';

        WhatsAppAiReplyBatch::query()
            ->whereKey($batch->id)
            ->update([
                'error' => 'In-flight AI message accepted by the provider after ' . $reason . ' (cannot be recalled).',
                'updated_at' => now(),
            ]);

        Log::warning('whatsapp.ai.accepted_after_override', [
            'batch_id' => $batch->id,
            'conversation_id' => $batch->conversation_id,
            'override' => $reason,
        ]);
    }

    /**
     * The send linearization point: everything that can forbid an AI message is
     * rechecked under the conversation row lock, and the batch is marked
     * "sending" in the same transaction. Returns false when the send must not
     * happen (human ownership, kill switch, stale worker, new customer activity
     * for a follow-up, or a delivery already attempted).
     */
    private function claimSend(
        WhatsAppAiReplyBatch $batch,
        string $body,
        ?int $expectedActivityVersion = null,
        ?callable $sendPermitted = null
    ): bool {
        return DB::transaction(function () use ($batch, $body, $expectedActivityVersion, $sendPermitted) {
            $locked = WhatsAppConversation::query()
                ->whereKey($batch->conversation_id)
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                return false;
            }

            if (!WhatsAppAiAgentSetting::active()->isReady()) {
                return false;
            }

            // Ownership authority is conversation_owner + active lead (canAiOwn).
            // human_handoff_at is NOT used: legacy re-entered conversations keep
            // a stale value while legitimately AI-owned.
            // The handoff acknowledgement replaces AI ownership with its own
            // narrower check (see sendHandoffAcknowledgement); everything else
            // in this gate still applies.
            if ($sendPermitted !== null ? !$sendPermitted($locked) : !$this->aiEligibility->canAiOwn($locked)) {
                return false;
            }

            // An opted-out customer receives no AI message of any kind: replies,
            // follow-ups, catalog cards and acknowledgements, including batches
            // queued before the opt-out. Checked under the conversation lock.
            if (!app(\App\Services\WhatsApp\WhatsAppOptOutService::class)->allows(
                $locked->contact_id ? (string) $locked->contact_id : null,
                \App\Services\WhatsApp\WhatsAppOptOutService::PURPOSE_AI_SALES
            )) {
                return false;
            }

            if (
                $expectedActivityVersion !== null
                && (int) $locked->activity_version !== $expectedActivityVersion
            ) {
                return false;
            }

            return WhatsAppAiReplyBatch::query()
                ->whereKey($batch->id)
                ->where('status', 'processing')
                ->whereNull('delivery_status')
                ->update([
                    'delivery_status' => 'sending',
                    'outbound_body' => $body,
                    'send_started_at' => now(),
                    'updated_at' => now(),
                ]) === 1;
        }, 3);
    }

    /**
     * @return bool|null null when the batch is not about opt-out
     */
    private function handleOptOut(WhatsAppConversation $conversation, Collection $messages, WhatsAppAiReplyBatch $batch): ?bool
    {
        $optOut = app(\App\Services\WhatsApp\WhatsAppOptOutService::class);

        if (!$optOut->active() || !$conversation->contact_id) {
            return null;
        }

        $contactId = (string) $conversation->contact_id;
        $latest = $messages->last();

        if ($optOut->isOptOutRequest((string) optional($latest)->body)) {
            if ($optOut->isOptedOut($contactId)) {
                // Repeated request: the single confirmation was already sent (D2).
                $this->markMessagesProcessed($messages, $batch);
                $this->closeBatch($batch, 'skipped', 'Customer already opted out.');

                return false;
            }

            $delivery = 'disabled';

            if (\App\Services\WhatsApp\WhatsAppOptOutService::policy('send_confirmation')) {
                $delivery = $this->claimAndDeliver(
                    $batch,
                    \App\Services\WhatsApp\WhatsAppSafeReplies::optOutConfirmation(
                        $this->customerLanguage((string) $conversation->id, (string) optional($latest)->body, $this->aiState->get($conversation))
                    )
                );
            }

            // Honoured even when the confirmation could not be delivered.
            $optOut->recordOptOut($contactId, 'customer_message', optional($latest)->id ? (string) $latest->id : null);
            $this->markMessagesProcessed($messages, $batch);

            if ($delivery === 'accepted') {
                $batch->update(['status' => 'sent', 'processed_at' => now(), 'message_ids' => $messages->pluck('id')->values()->all()]);
                $this->markAiResponseActivity($conversation);
            } else {
                $this->closeBatch($batch, 'skipped', 'Customer opted out (confirmation: '.$delivery.').');
            }

            Log::info('whatsapp.ai.customer_opted_out', ['conversation_id' => $conversation->id, 'confirmation' => $delivery]);

            return $delivery === 'accepted';
        }

        if ($optOut->isOptedOut($contactId)) {
            // The customer wrote again after opting out: no AI selling. A human
            // handles the message; the send gate also blocks any AI acknowledgement.
            return $this->handoffWithoutReply($conversation, $messages, $batch, 'customer_opted_out', 'P3');
        }

        return null;
    }

    private function handoffWithoutReply(
        WhatsAppConversation $conversation,
        Collection $messages,
        WhatsAppAiReplyBatch $batch,
        string $reason,
        string $priority,
        string $finalStatus = 'handoff'
    ): bool {
        try {
            $state = $this->aiState->get($conversation->fresh() ?: $conversation);
            $knownOutgoing = $this->outgoingMessageIdsThisSecond((string) $conversation->id);

            app(WhatsAppPreLeadHandoffService::class)->handoff(
                $conversation,
                [],
                Str::limit($reason, 100, ''),
                $priority,
                $this->handoffSummary($state, $reason)
            );

            $this->markMessagesProcessed($messages, $batch);

            // Never after a send that may have reached the customer.
            $batch->refresh();

            if (!str_contains($reason, 'uncertain') && $batch->delivery_status === null) {
                $this->sendHandoffAcknowledgement(
                    (string) $conversation->id,
                    Str::limit($reason, 100, ''),
                    (string) optional($messages->last())->body,
                    $knownOutgoing
                );
            }
        } catch (\Throwable $exception) {
            Log::error('whatsapp.ai.handoff_failed', [
                'batch_id' => $batch->id,
                'conversation_id' => $conversation->id,
                'reason' => $reason,
                'error' => \App\Support\SecretRedactor::message($exception),
            ]);
        }

        if ($finalStatus === 'handoff') {
            $this->closeBatch($batch, 'handoff', null);
        }

        return $finalStatus === 'handoff';
    }

    private function markMessagesProcessed(Collection $messages, WhatsAppAiReplyBatch $batch): void
    {
        WhatsAppMessage::query()
            ->whereIn('id', $messages->pluck('id')->all())
            ->update([
                'ai_reply_batch_id' => $batch->id,
                'ai_processed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function closeBatch(
        WhatsAppAiReplyBatch $batch,
        string $status,
        ?string $error,
        ?string $deliveryStatus = null
    ): void {
        $attributes = [
            'status' => $status,
            'processed_at' => now(),
            'error' => $error,
            'updated_at' => now(),
        ];

        if ($deliveryStatus !== null) {
            $attributes['delivery_status'] = $deliveryStatus;
        }

        WhatsAppAiReplyBatch::query()
            ->whereKey($batch->id)
            ->where('status', 'processing')
            ->update($attributes);

        $batch->refresh();
    }

    /**
     * Deterministic, zero-token handoff context for the human agent.
     */
    private function handoffSummary(array $state, string $reason, string $aiNote = ''): string
    {
        $route = trim(implode(' to ', array_filter([
            $state['origin'] ?? null,
            $state['destination'] ?? null,
        ])));

        $fields = [
            'Handoff reason' => $reason,
            'AI note' => trim($aiNote) !== '' && trim($aiNote) !== $reason ? $aiNote : null,
            'Service' => $state['service'] ?? ($state['service_family'] ?? null),
            'Product' => $state['product_name'] ?? null,
            'City' => $state['city'] ?? null,
            'Route' => $route !== '' ? $route : null,
            'Date' => $state['date'] ?? ($state['date_or_urgency'] ?? null),
            'Preferred time' => $state['departure_time'] ?? null,
            'Passengers' => $state['passengers'] ?? null,
            'Occasion' => $state['occasion'] ?? null,
            'Budget' => $state['budget'] ?? null,
            'Patient location' => $state['patient_location'] ?? null,
            'Customer type' => $state['customer_type'] ?? null,
            'Language' => $state['language'] ?? null,
            'Buying stage' => $state['conversation_stage'] ?? null,
            'Objection' => $state['main_objection'] ?? null,
            'Recommended' => is_array($state['recommended_products'] ?? null)
                ? implode(', ', $state['recommended_products'])
                : null,
            'Open question' => $state['unresolved_question'] ?? null,
            'Selected catalog option' => data_get($state, 'catalog_selection.status') === 'selected'
                ? data_get($state, 'catalog_selection.name') . ' (retailer ' . data_get($state, 'catalog_selection.retailer_id') . ')'
                : null,
            'Choice unclear between' => data_get($state, 'catalog_selection.status') === 'ambiguous'
                ? implode(' / ', (array) data_get($state, 'catalog_selection.options', []))
                : null,
        ];

        $lines = [];

        foreach ($fields as $label => $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                $lines[] = $label . ': ' . Str::limit(trim((string) $value), 200);
            }
        }

        return implode(PHP_EOL, $lines);
    }

    private function skipDueBatchesWithoutDeliveryTracking(?string $batchId = null): void
    {
        WhatsAppAiReplyBatch::query()
            ->when($batchId !== null, fn ($query) => $query->whereKey($batchId))
            ->where('status', 'pending')
            ->where('process_after', '<=', now())
            ->update([
                'status' => 'skipped',
                'processed_at' => now(),
                'error' => 'WhatsApp AI delivery tracking migration is not applied.',
                'updated_at' => now(),
            ]);
    }

    private function supportsDeliveryTracking(): bool
    {
        return Schema::hasTable('whatsapp_ai_reply_batches')
            && Schema::hasColumn('whatsapp_ai_reply_batches', 'delivery_status')
            && Schema::hasColumn('whatsapp_ai_reply_batches', 'outbound_body');
    }

    /**
     * The customer's choice of a catalog option they were actually shown
     * (CatalogChoiceResolver) becomes the selected product through the item's
     * verified CRM mapping. A recommendation alone selects nothing; an
     * ambiguous choice is kept for the AI to clarify and for the human handoff.
     */
    private function withConfirmedCatalogChoice(array $aiResult, WhatsAppConversation $conversation): array
    {
        if (!Schema::hasTable('meta_catalog_products')) {
            return $aiResult;
        }

        $map = (array) ($aiResult['_catalog_candidates'] ?? []);
        $ref = $aiResult['selected_catalog_option'] ?? null;
        $aiItemId = is_string($ref) && isset($map[$ref]) ? (string) $map[$ref] : null;
        $aiName = (string) (data_get($aiResult, 'extracted_fields.preferred_option') ?? ($aiResult['preferred_option'] ?? ''));

        try {
            $resolution = app(\App\Services\WhatsApp\MetaCloud\CatalogChoiceResolver::class)->resolve(
                (string) $conversation->id,
                $this->latestCustomerText($conversation),
                $aiItemId,
                $aiName !== '' ? $aiName : null
            );
            $product = $resolution['item']
                ? Product::query()->whereKey($resolution['item']->product_id)->first()
                : null;
        } catch (\Throwable $exception) {
            return $aiResult;
        }

        if (($resolution['offered'] ?? 0) === 0) {
            // No catalog options were shown: nothing to resolve or override.
            return $aiResult;
        }

        // Options were shown: the model's own choice fields are never trusted
        // on their own.
        unset($aiResult['preferred_option']);

        if (is_array($aiResult['extracted_fields'] ?? null)) {
            unset($aiResult['extracted_fields']['preferred_option']);
        }

        if ($resolution['status'] === 'ambiguous') {
            $aiResult['catalog_selection'] = [
                'status' => 'ambiguous',
                'options' => array_slice($resolution['options'], 0, 5),
                'at' => now()->toIso8601String(),
            ];

            return $aiResult;
        }

        if ($resolution['status'] !== 'selected' || !$product) {
            return $aiResult;
        }

        $item = $resolution['item'];
        $choice = [
            'product_id' => (string) $product->id,
            'product_name' => (string) $product->product,
            'product' => (string) $product->product,
            'preferred_option' => (string) $item->name,
        ];

        // extracted_fields are merged over top-level values by the state
        // service, so the choice is written there too.
        if (is_array($aiResult['extracted_fields'] ?? null)) {
            $aiResult['extracted_fields'] = array_merge($aiResult['extracted_fields'], $choice);
        }

        return array_merge($aiResult, $choice, [
            'catalog_selection' => [
                'status' => 'selected',
                'name' => (string) $item->name,
                'retailer_id' => (string) $item->retailer_id,
                'crm_product_id' => (string) $product->id,
                'basis' => $resolution['basis'],
                'at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * The language of a fixed text: the customer's latest message that shows
     * one, so a phone number or an attachment does not switch to English.
     */
    private function customerLanguage(string $conversationId, string $customerText, array $state): string
    {
        $earlier = WhatsAppMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('direction', 'incoming')
            ->orderByDesc('message_at')
            ->orderByDesc('created_at')
            ->limit(15)
            ->pluck('body')
            ->all();

        return \App\Services\WhatsApp\WhatsAppSafeReplies::supported(
            \App\Services\WhatsApp\CustomerLanguage::effective(array_merge([$customerText], $earlier), (string) ($state['language'] ?? ''))
        );
    }

    /**
     * The verified photo (or an honest "no photo") for a photo request in the
     * new messages; null when no photo was asked for.
     *
     * @return array{text: string, image: ?array}|null
     */
    private function productPhoto(WhatsAppConversation $conversation, array $aiResult, Collection $messages): ?array
    {
        $photos = \App\Services\WhatsApp\ProductPhotoService::class;
        $text = $messages->pluck('body')->filter()->implode("\n");

        if (!Schema::hasTable('meta_catalog_products') || (!$photos::isRequest($text) && !$photos::acceptsOffer($conversation, $text))) {
            return null;
        }

        try {
            $state = $this->aiState->get($conversation);

            return app($photos)->plan(
                $conversation,
                (array) ($aiResult['_catalog_meta'] ?? []),
                $state,
                $text,
                $this->customerLanguage((string) $conversation->id, $text, $state)
            );
        } catch (\Throwable $exception) {
            Log::warning('crm.whatsapp.product_photo_failed', [
                'conversation_id' => $conversation->id,
                'exception' => get_class($exception),
            ]);

            return null;
        }
    }

    /**
     * Only attachments without a caption arrived and the draft does not ask
     * for their content in words: the customer is told it was not read.
     */
    private function mediaAcknowledgement(WhatsAppConversation $conversation, array $aiResult, Collection $messages): ?array
    {
        $contents = $messages->map(fn ($message) => \App\Services\WhatsApp\InboundMessageContent::of($message));

        if (
            $contents->isEmpty()
            || $contents->contains(fn ($content) => $content['body'] !== null || !in_array($content['type'], ['image', 'video', 'audio', 'voice', 'document'], true))
            || (data_get($aiResult, 'reply_guard.valid', true)
                && preg_match('/\b(?:type|typing|write|text|likh\w*)\b|लिख|टाइप/iu', (string) ($aiResult['reply'] ?? '')) === 1)
        ) {
            return null;
        }

        return [
            'text' => \App\Services\WhatsApp\WhatsAppSafeReplies::mediaReceived(
                $this->customerLanguage((string) $conversation->id, '', $this->aiState->get($conversation))
            ),
            'image' => null,
        ];
    }

    private function latestCustomerText(WhatsAppConversation $conversation): string
    {
        return (string) WhatsAppMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'incoming')
            ->orderByDesc('message_at')
            ->orderByDesc('created_at')
            ->value('body');
    }

    private function updateAiState(
        WhatsAppConversation $conversation,
        array $aiResult
    ): array {
        $confirmed = $this->withConfirmedCatalogChoice($aiResult, $conversation);
        $this->selectedThisTurn = data_get($confirmed, 'catalog_selection.status') === 'selected';
        $state = $this->aiState->merge($conversation, $confirmed);
        $qualified = $this->requiredFields->isQualified($state);

        if (!$qualified) {
            $state['customer_ready_to_book'] = false;
            $state['customer_ready_to_pay'] = false;
        } elseif ($state['initial_payment_intent'] ?? false) {
            $state['customer_ready_to_book'] = true;
            $state['customer_ready_to_pay'] = true;
        } elseif ($state['initial_booking_intent'] ?? false) {
            $state['customer_ready_to_book'] = true;
        }

        if (
            Schema::hasTable('whatsapp_conversations')
            && Schema::hasColumn('whatsapp_conversations', 'ai_state')
        ) {
            $conversation->ai_state = $state;
            $conversation->save();
        }

        return $state;
    }

    /**
     * The newest catalog message of this conversation (last day) was accepted
     * by the provider (accepted, sent, delivered or read). Uncertain, failed,
     * rejected or none: false.
     */
    private function lastCatalogDeliveryConfirmed(string $conversationId): bool
    {
        try {
            $status = WhatsAppAiReplyBatch::query()
                ->where('conversation_id', $conversationId)
                ->where('delivery_channel', 'meta_catalog')
                ->whereNotNull('catalog_delivery_status')
                ->where('send_started_at', '>=', now()->subDay())
                ->orderByDesc('send_started_at')
                ->value('catalog_delivery_status');
        } catch (\Throwable $exception) {
            return false;
        }

        return in_array($status, ['accepted', 'sent', 'delivered', 'read'], true);
    }

    /**
     * Finding F: the AI asked for a person only because of an availability
     * or budget question. The CRM cannot confirm availability and a budget is
     * answered from the catalog, so the AI keeps the conversation. Never for
     * a CRM-qualified booking or payment, an explicit selection, air
     * ambulance, or any reason that maps to a mandatory category (urgent,
     * booking, payment, discount, cancellation, complaint, human request).
     */
    private function keepNonMandatoryHandoffWithAi(array $state, array $aiResult, string $customerText, string $conversationId): array
    {
        $raw = mb_strtolower(trim((string) ($aiResult['needs_human_reason'] ?? '')));

        if (
            !($aiResult['needs_human'] ?? false)
            || ($state['customer_ready_to_book'] ?? false)
            || ($state['customer_ready_to_pay'] ?? false)
            || ($aiResult['customer_ready_to_book'] ?? false)
            || ($aiResult['customer_ready_to_pay'] ?? false)
            || $this->selectedThisTurn
            || ($state['service_family'] ?? null) === 'air_ambulance'
        ) {
            return $aiResult;
        }

        $reason = $this->canonicalHandoffReason($state, $aiResult);

        if (\App\Services\WhatsApp\WhatsAppSafeReplies::handoffCategory($reason) !== 'general' || $reason === 'complaint') {
            return $aiResult;
        }

        // Keep genuine customized quotes and verified conflicts on the human path.
        // Only narrow informational price reasons are eligible for this correction.
        // No reason at all counts as a price reason only for a price question.
        $priceOnly = $raw === ''
            ? \App\Services\WhatsApp\WhatsAppSafeReplies::asksPrice($customerText)
            : \App\Services\WhatsApp\WhatsAppSafeReplies::isOrdinaryPriceReason($raw);

        if (preg_match('/conflict|charter|\\bcustom(?!er)|corporate|group_?booking|bulk/u', $raw) === 1
            || (!$priceOnly && preg_match('/quot/u', $raw) === 1)) {
            return $aiResult;
        }

        // Do not suppress a true deterministic handoff or positive booking intent.
        if ($priceOnly) {
            $routing = app(WhatsAppDeterministicRouterService::class)->route($customerText, $state);
            if (
                !\App\Services\WhatsApp\WhatsAppSafeReplies::asksPrice($customerText)
                || $routing['handoff']
                || !empty($routing['updates']['initial_booking_intent'])
                || !empty($routing['updates']['initial_payment_intent'])
                || preg_match('/\\bcustom(?:ized|ised)?\\b|\\bcharter\\b|\\bcorporate\\b|\\bbulk\\b|\\bnet rates?\\b|\\bcommission\\b|\\bcomplaint\\b|\\brefund\\b|\\bcancel\\b/iu', $customerText) === 1
            ) {
                return $aiResult;
            }
        }

        $topic = match (true) {
            $priceOnly => 'price',
            (bool) preg_match('/availab|slot|seat|schedul|timing|weather/u', $raw) => 'availability',
            (bool) preg_match('/budget|afford|expensive/u', $raw) => 'budget',
            default => null,
        };

        if ($topic === null) {
            return $aiResult;
        }

        $reply = trim((string) ($aiResult['reply'] ?? ''));

        $priced = array_filter((array) data_get($aiResult, '_catalog_meta.refs', []), fn ($ref) => is_numeric($ref['price_minor'] ?? null) && (int) $ref['price_minor'] > 0);

        if ($topic === 'price' && $priced !== [] && !str_contains($reply, '₹') && data_get($aiResult, '_catalog_meta.excluded.budget_strict') !== true) {
            // "Our team will share the price" while verified prices exist.
            $aiResult['reply'] = \App\Services\WhatsApp\WhatsAppSafeReplies::verifiedPrices(
                $this->customerLanguage($conversationId, $customerText, $state),
                WhatsAppOpenAiClient::priceList($priced)
            );
            $aiResult['catalog_products'] = [];
        } elseif ($reply === '' || \App\Services\WhatsApp\WhatsAppSafeReplies::announcesHandoff($reply)) {
            // The draft was written as a handoff closing: a fixed reply that
            // keeps helping goes instead.
            $language = $this->customerLanguage($conversationId, $customerText, $state);
            $aiResult['reply'] = match ($topic) {
                'availability' => \App\Services\WhatsApp\WhatsAppSafeReplies::availabilityFallback($language, !empty($aiResult['catalog_products'])),
                'price' => \App\Services\WhatsApp\WhatsAppSafeReplies::priceKeepHelping($language),
                default => \App\Services\WhatsApp\WhatsAppSafeReplies::budgetKeepHelping($language),
            };
            $aiResult['catalog_products'] = $topic === 'availability' ? ($aiResult['catalog_products'] ?? []) : [];
        }

        Log::info('whatsapp.ai.handoff_kept_with_ai', [
            'conversation_id' => $conversationId,
            'topic' => $topic,
        ]);

        $aiResult['needs_human'] = false;
        $aiResult['_handoff_kept'] = ['topic' => $topic, 'ai_reason' => mb_substr($raw, 0, 60)];
        $aiResult['needs_human_reason'] = null;

        return $aiResult;
    }

    private function shouldHandoff(array $state, array $aiResult): bool
    {
        return (bool) ($aiResult['needs_human'] ?? false)
            || (bool) ($state['customer_ready_to_book'] ?? false)
            || (bool) ($state['customer_ready_to_pay'] ?? false);
    }

    /**
     * The handoff reason recorded for the lead: the qualified state first,
     * then the AI's own signal mapped to a canonical code (its free text is
     * kept in the handoff summary as "AI note").
     */
    private function canonicalHandoffReason(array $state, array $aiResult): string
    {
        $stateReason = $this->handoffReason($state);

        if ($stateReason !== 'ai_requested_handoff') {
            return $stateReason;
        }

        $ai = mb_strtolower(trim((string) ($aiResult['needs_human_reason'] ?? '')));

        if ($ai === '') {
            return ($aiResult['customer_ready_to_pay'] ?? false) ? 'payment_intent'
                : (($aiResult['customer_ready_to_book'] ?? false) || $this->selectedThisTurn ? 'booking_intent' : $stateReason);
        }

        if (preg_match('/^(?:ready_to_book|ready_to_pay|urgent_air_ambulance|urgent_medical_transport|catalog_order_intent|customer_requested_human|discount_approval_request|cancellation_request)$/', $ai) === 1) {
            return $ai === 'ready_to_book' ? 'booking_intent' : ($ai === 'ready_to_pay' ? 'payment_intent' : $ai);
        }

        return match (true) {
            (bool) preg_match('/\b(?:urgent|emergency|critical|icu|ventilator)\b/', $ai) => 'urgent_assistance',
            (bool) preg_match('/\b(?:pay|payment|upi|invoice|advance)\b/', $ai) => 'payment_intent',
            (bool) preg_match('/\b(?:book|booking|reserve|reservation|ready)\b/', $ai) => 'booking_intent',
            (bool) preg_match('/\b(?:discount|offer|cheaper|negotiat\w*|best price)\b/', $ai) => 'discount_approval_request',
            (bool) preg_match('/\b(?:cancel\w*|refund)\b/', $ai) => 'cancellation_request',
            (bool) preg_match('/\b(?:complain\w*|unhappy|angry)\b/', $ai) => 'complaint',
            (bool) preg_match('/\b(?:human|agent|person|executive|call me|callback)\b/', $ai) => 'customer_requested_human',
            (bool) preg_match('/^[a-z][a-z_]{2,60}$/', $ai) && $ai !== 'ai_requested_handoff' => $ai,
            default => $this->selectedThisTurn ? 'booking_intent' : 'ai_requested_handoff',
        };
    }

    private function handoffAcknowledgementEnabled(): bool
    {
        return filter_var(config('whatcrm.ai_handoff_ack_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Outgoing messages already stored in the current second. Message and
     * handoff timestamps have whole-second precision, so a reply sent just
     * before a handoff can carry the handoff's second; capture these before
     * handing off and pass them to sendHandoffAcknowledgement.
     */
    public function outgoingMessageIdsThisSecond(string $conversationId): array
    {
        return WhatsAppMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('direction', 'outgoing')
            ->where('created_at', '>=', now()->startOfSecond())
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * One fixed acknowledgement right after a handoff that sent the customer
     * nothing: urgent cases (handoff first), deterministic router handoffs and
     * AI failures. It goes through the normal send gate (kill switch, 24-hour
     * window, provider acceptance) with ownership replaced by a narrower rule:
     * the conversation was just handed to a person, no outgoing message
     * (human reply, assignment template, earlier acknowledgement) exists since
     * the handoff, and none is in flight. Never retried.
     *
     * $knownOutgoingIds: outgoing messages stored before the handoff in the
     * same second (see outgoingMessageIdsThisSecond); they are not a reply
     * written after the handoff.
     *
     * @return string accepted|blocked|not_sent|uncertain|disabled|skipped
     */
    public function sendHandoffAcknowledgement(string $conversationId, string $reason, string $customerText = '', array $knownOutgoingIds = []): string
    {
        if (
            !$this->handoffAcknowledgementEnabled()
            || !$this->supportsDeliveryTracking()
            || !Schema::hasColumn('whatsapp_ai_reply_batches', 'batch_type')
            || !Schema::hasColumn('whatsapp_conversations', 'human_handoff_at')
        ) {
            return 'disabled';
        }

        try {
            $knownOutgoingIds = array_values(array_filter(array_map('strval', $knownOutgoingIds)));

            $permitted = function (WhatsAppConversation $locked) use ($knownOutgoingIds): bool {
                if (strtoupper((string) $locked->conversation_owner) !== 'HUMAN' || !$locked->human_handoff_at) {
                    return false;
                }

                $since = \Illuminate\Support\Carbon::parse($locked->human_handoff_at);

                if ($since->lt(now()->subMinutes(10))) {
                    return false;
                }

                $outgoingSince = WhatsAppMessage::query()
                    ->where('conversation_id', $locked->id)
                    ->where('direction', 'outgoing')
                    ->where('created_at', '>=', $since)
                    ->when($knownOutgoingIds !== [], fn ($query) => $query->whereNotIn('id', $knownOutgoingIds))
                    ->exists();

                $acknowledged = WhatsAppAiReplyBatch::query()
                    ->where('conversation_id', $locked->id)
                    ->where('batch_type', 'handoff_ack')
                    ->whereNotNull('delivery_status')
                    ->where('created_at', '>=', $since)
                    ->exists();

                return !$outgoingSince && !$acknowledged;
            };

            $batch = DB::transaction(function () use ($conversationId, $permitted) {
                $locked = WhatsAppConversation::query()->whereKey($conversationId)->lockForUpdate()->first();

                if (!$locked || !$permitted($locked)) {
                    return null;
                }

                return WhatsAppAiReplyBatch::create([
                    'conversation_id' => $locked->id,
                    'status' => 'processing',
                    'batch_type' => 'handoff_ack',
                    'process_after' => now(),
                    'locked_at' => now(),
                    'message_ids' => [],
                ]);
            }, 3);

            if (!$batch) {
                return 'skipped';
            }

            $conversation = WhatsAppConversation::query()->find($conversationId);
            $state = $conversation ? $this->aiState->get($conversation) : [];
            $text = \App\Services\WhatsApp\WhatsAppSafeReplies::handoffAcknowledgement(
                $reason,
                $this->customerLanguage($conversationId, $customerText, $state)
            );

            $delivery = $this->claimAndDeliver($batch, $text, null, null, $permitted);

            if ($delivery === 'accepted') {
                $this->closeBatch($batch, 'sent', null);
            } elseif (in_array($delivery, ['blocked', 'rejected'], true)) {
                $this->closeBatch($batch, 'skipped', 'Handoff acknowledgement not permitted.');
            }

            return $delivery;
        } catch (\Throwable $exception) {
            Log::warning('whatsapp.ai.handoff_ack_failed', [
                'conversation_id' => $conversationId,
                'exception' => get_class($exception),
            ]);

            return 'skipped';
        }
    }

    private function handoffReason(array $state): string
    {
        if ($state['customer_ready_to_pay'] ?? false) {
            return 'ready_to_pay';
        }

        if ($state['customer_ready_to_book'] ?? false) {
            return 'ready_to_book';
        }

        return 'ai_requested_handoff';
    }

    private function handoffPriority(array $state, array $aiResult, ?string $reason = null): string
    {
        if (
            ($state['customer_ready_to_pay'] ?? false)
            || ($state['customer_ready_to_book'] ?? false)
            || \App\Services\WhatsApp\WhatsAppSafeReplies::handoffCategory((string) $reason) === 'urgent'
        ) {
            return 'P1';
        }

        // Booking/payment intent before every detail is known.
        if (in_array($reason, ['booking_intent', 'payment_intent'], true)) {
            return 'P2';
        }

        if (($aiResult['needs_human_reason'] ?? null) === 'customer_requested_human') {
            return 'P2';
        }

        return 'P3';
    }

    private function handoffData(
        WhatsAppConversation $conversation,
        array $aiResult
    ): array {
        return [
            'service' => $aiResult['service']
                ?? $aiResult['product_name']
                ?? $aiResult['product']
                ?? null,
            'product_name' => $aiResult['product_name']
                ?? $aiResult['product']
                ?? null,
            'service_url' => $aiResult['service_url'] ?? null,
            'website_service_product_id' =>
                $aiResult['website_service_product_id'] ?? null,
            'date' => $aiResult['date']
                ?? $aiResult['service_date']
                ?? null,
            'guest' => $aiResult['passengers']
                ?? $aiResult['guests']
                ?? null,
            'route' => $aiResult['route'] ?? null,
            'origin' => $aiResult['origin'] ?? null,
            'destination' => $aiResult['destination'] ?? null,
            'city' => $aiResult['city'] ?? null,
            'occasion' => $aiResult['occasion'] ?? null,
        ];
    }

    private function skipBatch(WhatsAppAiReplyBatch $batch): void
    {
        $batch->update([
            'status' => 'skipped',
            'processed_at' => now(),
            'error' => null,
        ]);
    }



private function recoverStaleProcessingBatches(): void
{
    $cutoff = now()->subMinutes(
        max(
            5,
            (int) config(
                'whatcrm.ai_processing_stale_minutes',
                30
            )
        )
    );

    $batches = WhatsAppAiReplyBatch::query()
        ->where('status', 'processing')
        ->where('locked_at', '<', $cutoff)
        ->orderBy('locked_at')
        ->limit(100)
        ->get();

    foreach ($batches as $candidate) {
        $lock = Cache::lock(
            'whatsapp-ai-batch:' . $candidate->id,
            3600
        );

        if (!$lock->get()) {
            continue;
        }

        try {
            DB::transaction(function () use (
                $candidate,
                $cutoff
            ) {
                $conversation = WhatsAppConversation::query()
                    ->whereKey($candidate->conversation_id)
                    ->lockForUpdate()
                    ->first();

                if (!$conversation) {
                    return;
                }

                $batch = WhatsAppAiReplyBatch::query()
                    ->whereKey($candidate->id)
                    ->where('status', 'processing')
                    ->where('locked_at', '<', $cutoff)
                    ->lockForUpdate()
                    ->first();

                if (!$batch) {
                    return;
                }

                if ($batch->delivery_status === 'accepted') {
                    WhatsAppMessage::query()
                        ->where(
                            'conversation_id',
                            $batch->conversation_id
                        )
                        ->whereIn(
                            'id',
                            $batch->message_ids ?: []
                        )
                        ->where('direction', 'incoming')
                        ->whereNull('ai_processed_at')
                        ->update([
                            'ai_reply_batch_id' => $batch->id,
                            'ai_processed_at' => now(),
                            'updated_at' => now(),
                        ]);

                    $batch->update([
                        'status' => 'sent',
                        'processed_at' => now(),
                        'error' => null,
                    ]);

                    return;
                }

                $batch->update([
                    'status' => 'failed',
                    'delivery_status' =>
                        $batch->delivery_status === 'not_sent'
                            ? 'not_sent'
                            : 'uncertain',
                    'processed_at' => now(),
                    'error' =>
                        'Interrupted AI processing. Manual review required. Automatic resend disabled.',
                ]);

                Log::warning(
                    'WhatsApp AI interrupted batch recovered',
                    [
                        'batch_id' => $batch->id,
                        'conversation_id' =>
                            $batch->conversation_id,
                        'delivery_status' =>
                            $batch->delivery_status,
                    ]
                );
            }, 3);
        } finally {
            $lock->release();
        }
    }
}

    private function expireStalePendingBatches(): void
    {
        $cutoff = now()->subMinutes(
            max(
                5,
                (int) config('whatcrm.ai_reply_max_age_minutes', 30)
            )
        );

        WhatsAppAiReplyBatch::query()
            ->where('status', 'pending')
            ->where('process_after', '<', $cutoff)
            ->update([
                'status' => 'skipped',
                'processed_at' => now(),
                'error' => 'Skipped stale WhatsApp AI batch before processing.',
                'updated_at' => now(),
            ]);
    }

    private function isStaleBatch(WhatsAppAiReplyBatch $batch): bool
    {
        $cutoff = now()->subMinutes(
            max(
                5,
                (int) config('whatcrm.ai_reply_max_age_minutes', 30)
            )
        );

        return $batch->process_after
            && $batch->process_after->lt($cutoff);
    }

    private function markAiResponseActivity(
        WhatsAppConversation $conversation
    ): void {
        $conversation->refresh();

        if (
            Schema::hasTable('whatsapp_conversations')
            && Schema::hasColumn('whatsapp_conversations', 'last_ai_message_at')
        ) {
            $conversation->last_ai_message_at = now();
        }

        // Deliberately NOT touching last_conversation_activity_at or
        // activity_version: the inactivity deadline measures meaningful
        // customer activity only, so AI output must never reset it.

        $conversation->save();
    }

   
private function pendingIncomingMessages(
    WhatsAppConversation $conversation,
    WhatsAppAiReplyBatch $batch
): Collection {
    $messageIds = array_values(
        array_unique(
            array_filter(
                array_map(
                    'strval',
                    $batch->message_ids ?: []
                )
            )
        )
    );

    if (empty($messageIds)) {
        return collect();
    }

    return WhatsAppMessage::query()
        ->where('conversation_id', $conversation->id)
        ->whereIn('id', $messageIds)
        ->where('direction', 'incoming')
        ->whereNull('ai_processed_at')
        ->orderBy('message_at')
        ->orderBy('created_at')
        ->orderBy('id')
        ->get();
}

  
private function contextMessages(
    WhatsAppConversation $conversation,
    WhatsAppAiAgentSetting $setting,
    Collection $messages
): Collection {
    $cutoff = $messages->max('created_at');

    // The configured limit covers the whole window sent to the model, new
    // messages included (original semantics), so prior context gets the rest.
    $windowLimit = min(
        $setting->contextMessageLimit(),
        max(1, (int) config('whatcrm.ai_context_max_messages', 30))
    );
    $priorLimit = $windowLimit - $messages->count();

    if (!$cutoff || $priorLimit <= 0) {
        return collect();
    }

    return WhatsAppMessage::query()
        ->where('conversation_id', $conversation->id)
        ->where('created_at', '<=', $cutoff)
        ->whereNotIn('id', $messages->pluck('id')->all())
        ->where(function ($query) {
            $query->where('direction', 'outgoing')
                ->orWhere(function ($incoming) {
                    $incoming->where('direction', 'incoming')
                        ->whereNotNull('ai_processed_at');
                });
        })
        ->orderByDesc('message_at')
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->limit($priorLimit)
        ->get()
        ->reverse()
        ->values();
}

    private function applyProductAssignment(
        WhatsAppConversation $conversation,
        array $aiResult,
        Collection $messages,
        Collection $contextMessages
    ): ?User {
        $detectedProduct = $aiResult['product'] ?? null;
        $assignmentText = $this->assignmentText(
            $aiResult,
            $messages,
            $contextMessages
        );

        $product =
            $this->productRouter
                ->resolveProduct($detectedProduct);

        if (!$product) {
            $product =
                $this->productRouter
                    ->resolveProduct($assignmentText);
        }

        $lead = $conversation->lead;
        $user = null;

        if (
            $product
            || !$conversation->assigned_user_id
            || $this->allocator
                ->assignmentRoute(
                    $product,
                    $assignmentText
                ) === 'charter'
        ) {
            $user = $this->allocator
                ->findUserForAssignment(
                    $product,
                    $assignmentText
                );
        }

        if (!$user && $conversation->assignedUser) {
            $user = $conversation->assignedUser;
        }

        if (!$user && $lead && $lead->representative) {
            $user = $lead->representative;
        }

        if ($lead) {
            $this->updateLeadAssignment(
                $lead,
                $conversation,
                $product,
                $user,
                $detectedProduct,
                $aiResult,
                $contextMessages
            );

            $lead->refresh();

            foreach ($messages as $message) {
                $this->followupService
                    ->createForIncomingMessage(
                        $lead,
                        $message,
                        $this->followupData(
                            $conversation,
                            $message
                        ),
                        $conversation
                    );
            }
        } elseif ($user) {
            $conversation->assigned_user_id = $user->id;
            $conversation->save();
        }

        return $user;
    }

    private function updateLeadAssignment(
        Lead $lead,
        WhatsAppConversation $conversation,
        ?Product $product,
        ?User $user,
        ?string $detectedProduct,
        array $aiResult,
        Collection $contextMessages
    ): void {
        $service = $this->resolveService(
            $aiResult,
            $product,
            $contextMessages
        );
        $guestCount = $this->guestCountFromAi($aiResult);
        $occasion = $this->occasionText(
            $aiResult['occasion'] ?? null
        );
        $hydrationData = $this->hydrationData(
            $aiResult,
            $service
        );

        DB::transaction(function () use (
            $lead,
            $conversation,
            $product,
            $service,
            $user,
            $detectedProduct,
            $aiResult,
            $contextMessages,
            $guestCount,
            $occasion,
            $hydrationData
        ) {
            if ($product) {
                $lead->product_ids = [
                    $product->id,
                ];
            }

            if (
                $service
                && empty($lead->service_ids_array)
            ) {
                $lead->service_ids = [
                    $service->id,
                ];
            }

            if (
                $guestCount
                && (
                    empty($lead->number_of_passengers)
                    || (int) $lead->number_of_passengers <= 1
                )
            ) {
                $lead->number_of_passengers = $guestCount;
            }

            if (
                $occasion
                && trim((string) $lead->occasion) === ''
            ) {
                $lead->occasion = $occasion;
            }

            if ($user) {
                $lead->representative_user_id = $user->id;
            }

            if ($this->shouldRefreshWhatsAppDescription($lead)) {
                $lead->description =
                    $this->leadDescription(
                        $lead,
                        $conversation,
                        $aiResult,
                        $product,
                        $service,
                        $contextMessages
                    );
            }

            $lead->save();

            $this->sourceDataHydrator->hydrate(
                $lead,
                $hydrationData
            );

            if ($user) {
                $conversation->assigned_user_id = $user->id;
            }

            $conversation->lead_id = $lead->id;
            $conversation->save();

            if ($user) {
                LeadAllocationLog::create([
                    'lead_id' => $lead->id,
                    'salesperson_id' => $user->id,
                    'action' => 'whatsapp_ai_assigned',
                    'result' => 'success',
                    'details' => $product
                        ? 'Assigned from WhatsApp AI product detection.'
                        : 'Assigned from WhatsApp AI empty-product routing: '
                            . ($detectedProduct ?: 'N/A'),
                ]);
            }
        });
    }

    private function assignmentText(
        array $aiResult,
        Collection $messages,
        Collection $contextMessages
    ): string {
        return collect([
            $aiResult['product'] ?? null,
            $aiResult['service'] ?? null,
            $aiResult['route'] ?? null,
            $aiResult['origin'] ?? null,
            $aiResult['destination'] ?? null,
            $aiResult['city'] ?? null,
            $messages
                ->pluck('body')
                ->filter()
                ->implode(' '),
            $contextMessages
                ->pluck('body')
                ->filter()
                ->implode(' '),
        ])
            ->filter(fn ($value) =>
                trim((string) $value) !== ''
            )
            ->implode(' ');
    }

    private function resolveService(
        array $aiResult,
        ?Product $product,
        Collection $contextMessages
    ): ?Service {
        if (!Schema::hasTable('services')) {
            return null;
        }

        $services = Service::query()
            ->where('status', 1)
            ->orderBy('service')
            ->get();

        if ($services->isEmpty()) {
            return null;
        }

        $productServices = $product
            ? $services
                ->filter(fn (Service $service) =>
                    $this->serviceBelongsToProduct(
                        $service,
                        $product
                    )
                )
                ->values()
            : collect();

        $candidateServices = $productServices->isNotEmpty()
            ? $productServices
            : $services;

        $serviceText = $this->cleanText(
            $aiResult['service'] ?? null
        );
        $contextText = $this->normalize(
            collect([
                $serviceText,
                $aiResult['product'] ?? null,
                $aiResult['route'] ?? null,
                $aiResult['origin'] ?? null,
                $aiResult['destination'] ?? null,
                $aiResult['city'] ?? null,
                $contextMessages
                    ->pluck('body')
                    ->filter()
                    ->implode(' '),
            ])
                ->filter(fn ($value) =>
                    trim((string) $value) !== ''
                )
                ->implode(' ')
        );

        if ($serviceText) {
            $normalizedServiceText = $this->normalize($serviceText);
            $exact = $candidateServices
                ->first(fn (Service $service) =>
                    $this->normalize($service->service)
                        === $normalizedServiceText
                );

            if ($exact) {
                return $exact;
            }

            $phrase = $candidateServices
                ->first(function (Service $service) use (
                    $normalizedServiceText
                ) {
                    $serviceName =
                        $this->normalize($service->service);

                    return $serviceName !== ''
                        && (
                            Str::contains(
                                $normalizedServiceText,
                                $serviceName
                            )
                            || (
                                mb_strlen(
                                    $normalizedServiceText
                                ) >= 4
                                && Str::contains(
                                    $serviceName,
                                    $normalizedServiceText
                                )
                            )
                        );
                });

            if ($phrase) {
                return $phrase;
            }
        }

        $scored = $candidateServices
            ->map(function (Service $service) use ($contextText) {
                $serviceName = $this->normalize($service->service);

                return [
                    'service' => $service,
                    'score' =>
                        $this->matchScore(
                            $serviceName,
                            $contextText
                        ),
                ];
            })
            ->filter(fn ($item) => $item['score'] >= 2)
            ->sortByDesc('score')
            ->values();

        if ($scored->isNotEmpty()) {
            return $scored->first()['service'];
        }

        if (
            !$serviceText
            && $productServices->count() === 1
        ) {
            return $productServices->first();
        }

        return null;
    }

    private function serviceBelongsToProduct(
        Service $service,
        Product $product
    ): bool {
        $productIds = $service->product_ids;

        if (is_string($productIds)) {
            $productIds =
                json_decode($productIds, true) ?: [];
        }

        return in_array(
            (string) $product->id,
            array_map('strval', (array) $productIds),
            true
        );
    }

    private function matchScore(
        string $serviceName,
        string $contextText
    ): int {
        if ($serviceName === '' || $contextText === '') {
            return 0;
        }

        if (
            Str::contains($contextText, $serviceName)
            || Str::contains($serviceName, $contextText)
        ) {
            return 10;
        }

        $ignored = [
            'a',
            'an',
            'and',
            'by',
            'for',
            'from',
            'in',
            'of',
            'ride',
            'service',
            'the',
            'to',
        ];

        return collect(explode(' ', $serviceName))
            ->filter(fn ($word) =>
                mb_strlen($word) >= 3
                && !in_array($word, $ignored, true)
            )
            ->unique()
            ->filter(fn ($word) =>
                Str::contains($contextText, $word)
            )
            ->count();
    }

    private function hydrationData(
        array $aiResult,
        ?Service $service
    ): array {
        return [
            'service' =>
                optional($service)->service
                ?: ($aiResult['service'] ?? null),
            'service_date' =>
                $aiResult['service_date'] ?? null,
            'date' =>
                $aiResult['service_date']
                ?? ($aiResult['date'] ?? null),
            'guest' =>
                $aiResult['guests'] ?? null,
            'occasion' =>
                $aiResult['occasion'] ?? null,
            'route' =>
                $aiResult['route'] ?? null,
            'origin' =>
                $aiResult['origin'] ?? null,
            'destination' =>
                $aiResult['destination'] ?? null,
            'city' =>
                $aiResult['city'] ?? null,
        ];
    }

    private function guestCountFromAi(array $aiResult): ?int
    {
        $value = $aiResult['guests'] ?? null;

        if (!is_scalar($value)) {
            return null;
        }

        if (
            preg_match(
                '/\d+/',
                (string) $value,
                $matches
            )
        ) {
            return max(1, (int) $matches[0]);
        }

        return null;
    }

    private function shouldRefreshWhatsAppDescription(
        Lead $lead
    ): bool {
        $description = trim((string) $lead->description);

        return $description === ''
            || Str::startsWith(
                $description,
                [
                    'Lead received automatically from WhatsApp / WhatCRM',
                    'WhatsApp / WhatCRM lead qualification',
                ]
            );
    }

    private function leadDescription(
        Lead $lead,
        WhatsAppConversation $conversation,
        array $aiResult,
        ?Product $product,
        ?Service $service,
        Collection $contextMessages
    ): string {
        $contact = $conversation->contact;
        $lines = [
            'Lead received automatically from WhatsApp / WhatCRM message.',
            'Customer: ' . (
                optional($contact)->name
                ?: optional($lead->client)->name
                ?: '-'
            ),
            'Phone: ' . (
                optional($contact)->normalized_phone
                ?: optional($contact)->raw_phone
                ?: optional($lead->client)->contact_number
                ?: '-'
            ),
        ];

        $detailLines = [
            'Product' => optional($product)->product
                ?: ($aiResult['product'] ?? null),
            'Service' => optional($service)->service
                ?: ($aiResult['service'] ?? null),
            'Date' => $aiResult['service_date'] ?? null,
            'Guests' => $aiResult['guests'] ?? null,
            'Route' => $aiResult['route'] ?? null,
            'From' => $aiResult['origin'] ?? null,
            'To' => $aiResult['destination'] ?? null,
            'City' => $aiResult['city'] ?? null,
            'Occasion' => $aiResult['occasion'] ?? null,
        ];

        foreach ($detailLines as $label => $value) {
            $value = $this->cleanText($value);

            if ($value) {
                $lines[] = $label . ': ' . $value;
            }
        }

        $conversationLines = $contextMessages
            ->take(-50)
            ->map(function (WhatsAppMessage $message) {
                $body = $this->cleanText($message->body)
                    ?: '[' . ($message->message_type ?: 'message') . ']';

                $date = $message->message_at
                    ? $message->message_at->format('d-m-Y h:i A')
                    : '-';

                return sprintf(
                    '[%s] %s: %s',
                    $date,
                    strtoupper((string) $message->direction),
                    $body
                );
            })
            ->filter()
            ->values();

        if ($conversationLines->isNotEmpty()) {
            $lines[] = 'Conversation:';
            $lines = array_merge(
                $lines,
                $conversationLines->all()
            );
        }

        return $this->limitText(
            implode(PHP_EOL, $lines),
            60000
        );
    }

    private function cleanText($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        if (
            $value === ''
            || in_array(
                strtolower($value),
                [
                    'n/a',
                    'na',
                    'none',
                    'null',
                    'not provided',
                    'not available',
                ],
                true
            )
        ) {
            return null;
        }

        return preg_replace('/\s+/', ' ', $value) ?: null;
    }

    private function occasionText($value): ?string
    {
        $value = $this->cleanText($value);

        if ($value === null) {
            return null;
        }

        return Str::limit(
            $value,
            240,
            ''
        );
    }

    private function normalize($value): string
    {
        $value = Str::lower(trim((string) $value));

        if ($value === '') {
            return '';
        }

        $value = preg_replace('/[^a-z0-9]+/', ' ', $value)
            ?: '';

        return trim(
            preg_replace('/\s+/', ' ', $value) ?: ''
        );
    }

    private function limitText(string $value, int $limit): string
    {
        if (mb_strlen($value) <= $limit) {
            return $value;
        }

        return mb_substr($value, 0, $limit - 3) . '...';
    }

    private function followupData(
        WhatsAppConversation $conversation,
        WhatsAppMessage $message
    ): array {
        return [
            'customer_name' =>
                optional($conversation->contact)->name,
            'normalized_phone' =>
                optional($conversation->contact)->normalized_phone,
            'raw_phone' =>
                optional($conversation->contact)->raw_phone,
            'body' => $message->body,
            'message_at' => $message->message_at ?: now(),
        ];
    }
}
