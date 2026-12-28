<?php
require __DIR__.'/../../vendor/autoload.php';

/**
 * Disposable-schema worker for WhatsAppAiClaimRacePostgresTest.
 * Runs one real WhatsAppAiReplyService::claimBatch() against a freshly created
 * synthetic schema inside accretion_wave1_qa and prints the outcome as JSON.
 */
class WhatsAppAiClaimWorker extends \Tests\TestCase
{
    public function createApplication()
    {
        $app = require __DIR__.'/wave1_qa_bootstrap.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    public function execute(string $schema, string $batchId): void
    {
        if (!preg_match('/^wa_ai_claim_qa_[a-f0-9]{12}$/', $schema)) {
            throw new RuntimeException('Invalid disposable schema.');
        }

        $this->setUp();

        try {
            config(['database.connections.pgsql.schema' => $schema]);
            \Illuminate\Support\Facades\DB::purge('pgsql');
            $db = \Illuminate\Support\Facades\DB::connection('pgsql');
            $identity = $db->selectOne('select current_database() db, current_user as role, current_schema() as schema');

            if (
                $identity->db !== 'accretion_wave1_qa'
                || $identity->role !== 'accretion_wave1_qa_role'
                || $identity->schema !== $schema
            ) {
                throw new RuntimeException('Isolation failed.');
            }

            $db->statement("SET application_name = 'whatsapp-ai-claim-worker'");

            $claimed = app(\App\Services\WhatsAppAiReplyService::class)->claimBatch($batchId);

            echo json_encode([
                'pid' => getmypid(),
                'claimed' => $claimed !== null,
            ]).PHP_EOL;
        } finally {
            $this->tearDown();
        }
    }
}

(new WhatsAppAiClaimWorker())->execute($argv[1], $argv[2]);
