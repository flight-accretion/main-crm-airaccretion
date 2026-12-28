<?php

namespace App\Jobs;

use App\Models\WhatsAppAiReplyBatch;
use App\Services\WhatsAppAiEligibilityService;
use App\Services\WhatsAppAiReplyService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessWhatsAppAiReply implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public string $batchId
    ) {
    }

    public function handle(
        WhatsAppAiReplyService $service,
        WhatsAppAiEligibilityService $eligibility
    ): void {
        $batch = WhatsAppAiReplyBatch::query()
            ->with('conversation')
            ->find($this->batchId);

       
        if (!$batch || $batch->status !== 'pending') {
            return;
        }

       if ($batch->process_after && $batch->process_after->isFuture()) {
    $this->release(
        max(
            1,
            (int) ceil(
                $batch->process_after->getTimestamp()
                - now()->getTimestamp()
            )
        )
    );

    return;
}

        if (
            !$batch->conversation
            || !$eligibility->canAiOwn($batch->conversation)
        ) {
            WhatsAppAiReplyBatch::query()
                ->whereKey($batch->id)
                ->where('status', 'pending')
                ->where('process_after', '<=', now())
                ->update([
                    'status' => 'skipped',
                    'processed_at' => now(),
                    'error' => null,
                    'updated_at' => now(),
                ]);

            return;
        }

        
$processed = $service->processBatch($this->batchId);

if (!$processed) {
    $batch->refresh();

    if ($batch->status === 'pending') {
        $this->release(2);
    }
}

    }
}
