<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Records one row per WhatsApp AI provider request (FIX-10/11/12).
 * Token counts are the provider-REPORTED values; when the provider does not
 * report usage they stay NULL (unknown), never zero. No prompt, reply or
 * customer text is stored. Recording never breaks the AI flow.
 */
class WhatsAppAiUsageRecorder
{
    public const PURPOSES = ['reply', 'followup', 'learning'];

    public function record(string $purpose, array $meta, ?string $batchId = null, ?string $conversationId = null): void
    {
        try {
            if (!Schema::hasTable('whatsapp_ai_usage_events')) {
                return;
            }

            $usage = (array) ($meta['usage'] ?? []);

            DB::table('whatsapp_ai_usage_events')->insert([
                'purpose' => in_array($purpose, self::PURPOSES, true) ? $purpose : 'reply',
                'batch_id' => $batchId,
                'conversation_id' => $conversationId,
                'provider' => isset($meta['provider']) ? substr((string) $meta['provider'], 0, 30) : null,
                'model' => isset($meta['model']) ? substr((string) $meta['model'], 0, 120) : null,
                'input_tokens' => $this->count($usage['input_tokens'] ?? null),
                'output_tokens' => $this->count($usage['output_tokens'] ?? null),
                'total_tokens' => $this->count($usage['total_tokens'] ?? null),
                'usage_reported' => (bool) ($usage['reported'] ?? false),
                'request_count' => max(1, (int) ($meta['request_count'] ?? 1)),
                'latency_ms' => isset($meta['latency_ms']) ? max(0, (int) $meta['latency_ms']) : null,
                'outcome' => substr((string) ($meta['outcome'] ?? 'completed'), 0, 30),
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('whatsapp.ai.usage_not_recorded', ['exception_type' => get_class($exception)]);
        }
    }

    private function count($value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }
}
