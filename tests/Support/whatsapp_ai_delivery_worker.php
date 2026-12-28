<?php
require __DIR__.'/../../vendor/autoload.php';

/**
 * Disposable-schema worker for WhatsAppAiDeliveryRacePostgresTest.
 * Runs the real WhatsAppAiReplyService send gate (claimSend, the delivery
 * linearization point) or a full claimAndDeliver with a faked provider
 * against a synthetic schema inside accretion_wave1_qa. No real message is
 * ever sent: the WhatCRM outbound service is replaced by an in-process fake.
 */
class WhatsAppAiDeliveryWorker extends \Tests\TestCase
{
    public function createApplication()
    {
        $app = require __DIR__.'/wave1_qa_bootstrap.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    public function execute(string $schema, string $batchId, string $mode, ?string $expectedVersion): void
    {
        if (!preg_match('/^wa_ai_send_qa_[a-f0-9]{12}$/', $schema)) {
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

            $db->statement("SET application_name = 'whatsapp-ai-send-worker'");

            if ($mode === 'deliver') {
                // Fake provider (bound before the reply service is resolved): it
                // accepts after a delay so a takeover can commit mid-flight.
                // Nothing leaves this process.
                app()->instance(\App\Services\WhatCrmOutboundMessageService::class, new class extends \App\Services\WhatCrmOutboundMessageService {
                    public function __construct()
                    {
                    }

                    public function sendText(array $data): array
                    {
                        usleep(1500000);

                        return ['success' => true, 'provider_message_id' => 'wamid.FAKE-'.getmypid()];
                    }
                });
            }

            $service = app(\App\Services\WhatsAppAiReplyService::class);
            $batch = \App\Models\WhatsAppAiReplyBatch::query()->findOrFail($batchId);

            if ($mode === 'deliver') {
                $outcome = $service->claimAndDeliver($batch, 'Synthetic reply');
                $batch->refresh();
                echo json_encode([
                    'pid' => getmypid(),
                    'outcome' => $outcome,
                    'delivery_status' => $batch->delivery_status,
                    'error' => $batch->error,
                ]).PHP_EOL;

                return;
            }

            $claimSend = new ReflectionMethod($service, 'claimSend');
            $claimSend->setAccessible(true);
            $claimed = $claimSend->invoke(
                $service,
                $batch,
                'Synthetic reply',
                $expectedVersion === null || $expectedVersion === '' ? null : (int) $expectedVersion
            );

            echo json_encode(['pid' => getmypid(), 'claimed' => (bool) $claimed]).PHP_EOL;
        } finally {
            $this->tearDown();
        }
    }
}

(new WhatsAppAiDeliveryWorker())->execute($argv[1], $argv[2], $argv[3] ?? 'claim', $argv[4] ?? null);
