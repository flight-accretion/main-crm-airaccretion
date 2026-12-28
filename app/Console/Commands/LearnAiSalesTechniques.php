<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\WhatsAppAiSalesLearningService;
use Illuminate\Console\Command;

class LearnAiSalesTechniques extends Command
{
    protected $signature = 'ai:learn-sales-techniques
        {--max= : Maximum conversations to analyse this run}
        {--dry-run : Extract and validate only; write nothing to the database}';

    protected $description = 'Incrementally learn generic sales techniques from successful human WhatsApp sales conversations (requires WHATCRM_AI_SALES_LEARNING_ENABLED unless --dry-run).';

    public function handle(WhatsAppAiSalesLearningService $learning): int
    {
        $max = $this->option('max');
        $summary = $learning->run($max !== null ? (int) $max : null, (bool) $this->option('dry-run'));

        $this->info(json_encode($summary, JSON_UNESCAPED_UNICODE));

        if (($summary['reason'] ?? '') === 'learning_disabled') {
            $this->warn('Learning is disabled (WHATCRM_AI_SALES_LEARNING_ENABLED=false). Nothing was written. Use --dry-run to preview.');

            return self::FAILURE;
        }

        return ($summary['status'] ?? '') === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
