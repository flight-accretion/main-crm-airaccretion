<?php

namespace App\Console\Commands;

use App\Models\AiKnowledgeItem;
use App\Services\AiWebsiteKnowledgeSyncService;
use Illuminate\Console\Command;

class RollbackAiKnowledge extends Command
{
    protected $signature = 'ai:knowledge-rollback {item_key : ai_knowledge_items.item_key} {version : Revision version to restore}';

    protected $description = 'Restore a previous valid revision of a WhatsApp AI knowledge item (recorded as a new revision).';

    public function handle(AiWebsiteKnowledgeSyncService $service): int
    {
        $item = AiKnowledgeItem::query()
            ->where('item_key', (string) $this->argument('item_key'))
            ->first();

        if (!$item) {
            $this->error('Knowledge item not found.');

            return self::FAILURE;
        }

        if (!$service->rollback($item, (int) $this->argument('version'))) {
            $this->error('Revision not found or not restorable.');

            return self::FAILURE;
        }

        $this->info('Restored. New version: ' . $item->fresh()->version);

        return self::SUCCESS;
    }
}
