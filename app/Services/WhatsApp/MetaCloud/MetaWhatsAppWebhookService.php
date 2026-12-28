<?php

namespace App\Services\WhatsApp\MetaCloud;

use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppMessage;
use App\Services\WhatCrmMessageIngestionService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Applies Meta WhatsApp Cloud API webhook events for the Sales number.
 *
 * - Only events for the configured Sales phone number ID are processed, so
 *   the Operations number and any other number are never touched.
 * - Every event is recorded once (unique event key): redeliveries do nothing.
 * - Status callbacks only update delivery state. They never create an AI
 *   reply, a follow-up or a lead.
 * - Inbound customer messages keep arriving through WhatCRM. They are
 *   ingested from Meta only when webhook_inbound_enabled is on, and then
 *   de-duplicated by wamid against the WhatCRM copy.
 */
class MetaWhatsAppWebhookService
{
    /** Higher rank wins; failed is terminal unless already delivered/read. */
    private const STATUS_RANK = ['accepted' => 1, 'sent' => 2, 'delivered' => 3, 'read' => 4];

    private WhatCrmMessageIngestionService $ingestion;

    private CatalogOrderSummary $orderSummary;

    public function __construct(WhatCrmMessageIngestionService $ingestion, CatalogOrderSummary $orderSummary)
    {
        $this->ingestion = $ingestion;
        $this->orderSummary = $orderSummary;
    }

    /**
     * @return array<string, int> outcome counts
     */
    public function handle(array $payload): array
    {
        $counts = [];
        $salesPhoneNumberId = trim((string) config('meta_whatsapp.sales_phone_number_id'));

        if (($payload['object'] ?? null) !== 'whatsapp_business_account' || $salesPhoneNumberId === '') {
            return ['ignored' => 1];
        }

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) data_get($entry, 'changes', []) as $change) {
                if (data_get($change, 'field') !== 'messages') {
                    continue;
                }

                $value = (array) data_get($change, 'value', []);

                if ((string) data_get($value, 'metadata.phone_number_id') !== $salesPhoneNumberId) {
                    $counts['other_number'] = ($counts['other_number'] ?? 0) + 1;

                    continue;
                }

                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    $outcome = is_array($status) ? $this->status($status) : 'ignored';
                    $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
                }

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $outcome = is_array($message) ? $this->message($message, (array) ($value['contacts'] ?? [])) : 'ignored';
                    $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    private function status(array $status): string
    {
        $messageId = is_string($status['id'] ?? null) ? $status['id'] : null;
        $value = strtolower((string) ($status['status'] ?? ''));

        if ($messageId === null || !in_array($value, ['sent', 'delivered', 'read', 'failed'], true)) {
            return 'ignored';
        }

        $key = hash('sha256', implode('|', ['status', $messageId, $value, (string) ($status['timestamp'] ?? '')]));
        $errorCode = data_get($status, 'errors.0.code');

        if (!$this->record($key, 'status', $messageId, $value, [
            'error_code' => is_scalar($errorCode) ? (string) $errorCode : null,
        ])) {
            return 'duplicate';
        }

        $outcome = DB::transaction(function () use ($messageId, $value) {
            $message = WhatsAppMessage::query()->where('provider_message_id', $messageId)->lockForUpdate()->first();

            if (!$message) {
                // Most likely a message sent through WhatCRM: not ours to track.
                return 'unknown_message';
            }

            $next = $this->nextStatus((string) $message->provider_status, $value);

            if ($next !== $message->provider_status) {
                $message->forceFill(['provider_status' => $next])->save();
            }

            $batch = WhatsAppAiReplyBatch::query()
                ->where('provider_message_id', $messageId)
                ->where('delivery_channel', 'meta_catalog')
                ->lockForUpdate()
                ->first();

            if ($batch) {
                $batchNext = $this->nextStatus((string) $batch->catalog_delivery_status, $value);

                if ($batchNext !== $batch->catalog_delivery_status) {
                    WhatsAppAiReplyBatch::query()->whereKey($batch->id)->update([
                        'catalog_delivery_status' => $batchNext,
                        'updated_at' => now(),
                    ]);
                }
            }

            return 'applied';
        });

        $this->finish($key, $outcome);

        return $outcome;
    }

    private function message(array $message, array $contacts): string
    {
        $messageId = is_string($message['id'] ?? null) ? $message['id'] : null;
        $type = strtolower((string) ($message['type'] ?? ''));

        if ($messageId === null || $type === '') {
            return 'ignored';
        }

        $kind = $type === 'order' ? 'order' : 'message';
        $key = hash('sha256', 'message|'.$messageId);

        if (!filter_var(config('meta_whatsapp.webhook_inbound_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            // WhatCRM remains the inbound source: record only that it arrived.
            $this->record($key, $kind, $messageId, null, ['type' => $type], 'ignored');

            return 'ignored';
        }

        if (!$this->record($key, $kind, $messageId, null, ['type' => $type])) {
            return 'duplicate';
        }

        $from = preg_replace('/\D+/', '', (string) ($message['from'] ?? ''));

        if ($from === '') {
            $this->finish($key, 'ignored');

            return 'ignored';
        }

        try {
            $result = $this->ingestion->process([
                'message_id' => $messageId,
                'number' => $from,
                'customer_name' => data_get($contacts, '0.profile.name'),
                'message' => $this->body($type, $message),
                'message_type' => $type,
                'direction' => 'incoming',
                'message_at' => isset($message['timestamp']) && is_numeric($message['timestamp'])
                    ? Carbon::createFromTimestamp((int) $message['timestamp'])->setTimezone(config('app.timezone'))->toIso8601String()
                    : now()->toIso8601String(),
                'raw_payload' => ['transport' => 'meta_cloud_api_webhook', 'type' => $type],
            ]);
        } catch (Throwable $exception) {
            $this->finish($key, 'failed');

            throw $exception;
        }

        $outcome = ($result['duplicate'] ?? false) ? 'duplicate_inbound' : 'ingested';
        $this->finish($key, $outcome);

        return $outcome;
    }

    private function body(string $type, array $message): string
    {
        if ($type === 'text') {
            return mb_substr((string) data_get($message, 'text.body', ''), 0, 4096);
        }

        if ($type === 'order') {
            return $this->orderSummary->fromOrder((array) ($message['order'] ?? []));
        }

        if ($type === 'interactive') {
            return mb_substr((string) (data_get($message, 'interactive.button_reply.title') ?? data_get($message, 'interactive.list_reply.title') ?? '[interactive]'), 0, 1000);
        }

        return '['.$type.']';
    }

    private function nextStatus(string $current, string $incoming): string
    {
        $current = strtolower($current);

        if ($incoming === 'failed') {
            return in_array($current, ['delivered', 'read'], true) ? $current : 'failed';
        }

        if ($current === 'failed') {
            return $current;
        }

        return (self::STATUS_RANK[$incoming] ?? 0) > (self::STATUS_RANK[$current] ?? 0) ? $incoming : ($current !== '' ? $current : $incoming);
    }

    /**
     * Inserts the event once; false when it was already recorded.
     *
     * ON CONFLICT DO NOTHING on PostgreSQL: a concurrent redelivery waits for
     * the first insert and then inserts nothing, without aborting an
     * enclosing transaction the way a caught unique violation would.
     */
    private function record(string $key, string $kind, ?string $messageId, ?string $status, array $payload, ?string $outcome = null): bool
    {
        return DB::table('meta_whatsapp_webhook_events')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'event_key' => $key,
            'kind' => $kind,
            'provider_message_id' => $messageId,
            'status' => $status,
            'outcome' => $outcome,
            'payload' => json_encode($payload),
            'received_at' => now(),
            'processed_at' => $outcome !== null ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]) > 0;
    }

    private function finish(string $key, string $outcome): void
    {
        DB::table('meta_whatsapp_webhook_events')->where('event_key', $key)->update([
            'outcome' => $outcome,
            'processed_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
