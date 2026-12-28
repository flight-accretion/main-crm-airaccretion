<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\WhatsAppAiSalesLearningService;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Manual retirement of learned sales techniques: one item, or every technique
 * created by one learning run (rollback of that run). Each retirement writes a
 * "retired_manual" revision; nothing is deleted.
 */
class RetireAiSalesTechniques extends Command
{
    protected $signature = 'ai:learning-retire
        {--item= : Item key of one learned technique}
        {--run= : Learning run id: retire every technique it created}
        {--reason= : Why (required, stored in the revision)}
        {--dry-run : Show what would be retired without changing anything}';

    protected $description = 'Retire (roll back) learned WhatsApp sales techniques with an audited revision.';

    public function handle(WhatsAppAiSalesLearningService $learning): int
    {
        try {
            $result = $learning->retire(
                $this->option('item') ?: null,
                $this->option('run') ?: null,
                (string) $this->option('reason'),
                null,
                (bool) $this->option('dry-run')
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $this->info(json_encode($result));

        return self::SUCCESS;
    }
}
