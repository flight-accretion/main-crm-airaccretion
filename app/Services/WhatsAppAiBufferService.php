<?php

namespace App\Services;

use App\Jobs\ProcessWhatsAppAiReply;
use App\Models\WhatsAppAiAgentSetting;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Support\CrmDebugLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WhatsAppAiBufferService
{
    private ?string $lastStatus = null;

    public function clearStatus(): void
    {
        $this->lastStatus = null;
    }

    public function lastStatus(): ?string
    {
        return $this->lastStatus;
    }

    public function queue(
        WhatsAppConversation $conversation,
        WhatsAppMessage $message
    ): ?WhatsAppAiReplyBatch {
        $this->lastStatus = null;

        if (!app(WhatsAppAiEligibilityService::class)->canAiOwn($conversation)) {
            return $this->skip(
                'ai_not_eligible',
                $conversation,
                $message
            );
        }

        if (
            !Schema::hasTable('whatsapp_ai_agent_settings')
            || !Schema::hasTable('whatsapp_ai_reply_batches')
        ) {
            return $this->skip(
                'ai_tables_missing',
                $conversation,
                $message
            );
        }

        $setting = WhatsAppAiAgentSetting::active();

        if (!$setting->isReady()) {
            return $this->skip(
                'ai_disabled_or_not_configured',
                $conversation,
                $message
            );
        }

        
$batch = DB::transaction(function () use (
    $conversation,
    $message
) {
    $lockedConversation = WhatsAppConversation::query()
        ->whereKey($conversation->id)
        ->lockForUpdate()
        ->first();

    if (
        !$lockedConversation
        || !app(WhatsAppAiEligibilityService::class)
            ->canAiOwn($lockedConversation)
    ) {
        return null;
    }

    $currentMessage = WhatsAppMessage::query()
        ->whereKey($message->id)
        ->where('conversation_id', $conversation->id)
        ->where('direction', 'incoming')
        ->whereNull('ai_processed_at')
        ->first();

    if (!$currentMessage) {
        return null;
    }

    $processingBatches = WhatsAppAiReplyBatch::query()
        ->where('conversation_id', $conversation->id)
        ->where('status', 'processing')
        ->get();

    foreach ($processingBatches as $processingBatch) {
        if (in_array(
            (string) $message->id,
            array_map(
                'strval',
                $processingBatch->message_ids ?: []
            ),
            true
        )) {
            return null;
        }
    }

    $now = now();

    $batch = WhatsAppAiReplyBatch::query()
        ->where('conversation_id', $conversation->id)
        ->where('status', 'pending')
        ->orderBy('created_at')
        ->lockForUpdate()
        ->first();

    if ($batch) {
        $messageIds = array_map(
            'strval',
            $batch->message_ids ?: []
        );

        if (in_array(
            (string) $message->id,
            $messageIds,
            true
        )) {
            return $batch;
        }

        $messageIds[] = (string) $message->id;

        $rollingDeadline = $now->copy()->addSeconds(2);

        $maximumDeadline = $batch->created_at
            ? $batch->created_at->copy()->addSeconds(10)
            : $now->copy()->addSeconds(10);

        $batch->update([
            'process_after' =>
                $rollingDeadline->gt($maximumDeadline)
                    ? $maximumDeadline
                    : $rollingDeadline,
            'message_ids' => array_values(
                array_unique($messageIds)
            ),
            'error' => null,
        ]);

        return $batch;
    }

    return WhatsAppAiReplyBatch::create([
        'conversation_id' => $conversation->id,
        'status' => 'pending',
        'process_after' => $now->copy()->addSeconds(2),
        'message_ids' => [
            (string) $message->id,
        ],
    ]);
}, 3);

if (!$batch) {
    return $this->skip(
        'ai_batch_not_required',
        $conversation,
        $message
    );
}

        $this->lastStatus = 'queued';
        $this->dispatchIfEnabled($batch);

        return $batch;
    }

    private function skip(
        string $status,
        WhatsAppConversation $conversation,
        WhatsAppMessage $message
    ): ?WhatsAppAiReplyBatch {
        $this->lastStatus = $status;

        CrmDebugLog::info(
            'WhatsApp AI buffer skipped',
            [
                'reason' => $status,
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
            ]
        );

        return null;
    }

    private function dispatchIfEnabled(
        WhatsAppAiReplyBatch $batch
    ): void {
        if (
            !filter_var(
                config('whatcrm.ai_auto_dispatch', true),
                FILTER_VALIDATE_BOOLEAN
            )
        ) {
            return;
        }

        if (!Schema::hasTable('jobs')) {
            return;
        }

        /*
         * A pending batch is updated while messages are still arriving.
         * Keep only the latest delayed job for that batch so old timers do
         * not create a large stale WhatsApp AI backlog.
         */
        DB::table('jobs')
        ->where('payload', 'like', '%ProcessWhatsAppAiReply%')
        ->where('payload', 'like', '%' . $batch->id . '%')
        ->whereNull('reserved_at')
        ->delete();

        ProcessWhatsAppAiReply::dispatch($batch->id)
            ->delay($batch->process_after)
            ->onConnection(
                config('whatcrm.ai_queue_connection', 'database')
            )
           ->onQueue(config('whatcrm.ai_queue', 'whatsapp-ai'))
        ->afterCommit();
    }
}
