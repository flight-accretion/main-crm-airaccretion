<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\WhatsAppAiInactivityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class HandoffInactiveWhatsAppAiConversations extends Command
{
    protected $signature =
        'whatsapp:handoff-inactive-ai-conversations {--limit=50}';

    protected $description =
        'Send the single inactivity follow-up, then hand off inactive WhatsApp AI pre-lead conversations to CRM sales.';

    public function handle(
        WhatsAppAiInactivityService $inactivity
    ): int {
        if (
            !Schema::hasTable('whatsapp_conversations')
            || !Schema::hasColumn('whatsapp_conversations', 'conversation_owner')
            || !Schema::hasColumn('whatsapp_conversations', 'last_conversation_activity_at')
            || !Schema::hasColumn('whatsapp_conversations', 'human_handoff_at')
        ) {
            $this->info(json_encode([
                'processed' => 0,
                'skipped' => 'prelead_columns_missing',
            ]));

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));

        // Handoffs first: a conversation past the deadline must never receive a
        // late follow-up instead of being handed to a human.
        $handoffs = $inactivity->handoffDue($limit);
        $followups = $inactivity->sendDueFollowups($limit);

        $this->info(json_encode(array_merge($handoffs, $followups)));

        return self::SUCCESS;
    }
}
