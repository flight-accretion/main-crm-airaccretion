<?php
require __DIR__.'/../../vendor/autoload.php';

/**
 * Disposable-schema worker for MetaCatalogDeliveryPostgresTest.
 *
 * catalog: runs the real WhatsAppAiReplyService::claimAndDeliver with a
 *          catalog plan; the Meta sender and WhatCRM are in-process fakes.
 * webhook: runs the real MetaWhatsAppWebhookService on a synthetic status.
 * Nothing ever leaves this process.
 */
class WhatsAppCatalogRaceWorker extends \Tests\TestCase
{
    public function createApplication()
    {
        $app = require __DIR__.'/wave1_qa_bootstrap.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    public function execute(string $schema, string $mode, string $target): void
    {
        if (!preg_match('/^wa_cat_qa_[a-f0-9]{12}$/', $schema)) {
            throw new RuntimeException('Invalid disposable schema.');
        }

        $this->setUp();

        try {
            config(['database.connections.pgsql.schema' => $schema]);
            \Illuminate\Support\Facades\DB::purge('pgsql');
            $db = \Illuminate\Support\Facades\DB::connection('pgsql');
            $identity = $db->selectOne('select current_database() db, current_user as role, current_schema() as schema');

            if ($identity->db !== 'accretion_wave1_qa' || $identity->role !== 'accretion_wave1_qa_role' || $identity->schema !== $schema) {
                throw new RuntimeException('Isolation failed.');
            }

            $db->statement("SET application_name = 'whatsapp-catalog-race-worker'");
            \Illuminate\Support\Facades\Http::fake(fn () => throw new RuntimeException('No outbound HTTP in the race worker.'));

            if ($mode === 'webhook') {
                config(['meta_whatsapp.sales_phone_number_id' => '109876543210987']);
                $counts = app(\App\Services\WhatsApp\MetaCloud\MetaWhatsAppWebhookService::class)->handle([
                    'object' => 'whatsapp_business_account',
                    'entry' => [['id' => '200000000000001', 'changes' => [['field' => 'messages', 'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => '109876543210987'],
                        'statuses' => [['id' => $target, 'status' => 'delivered', 'timestamp' => '1750000002', 'recipient_id' => '919000000003']],
                    ]]]]],
                ]);
                echo json_encode(['pid' => getmypid(), 'counts' => $counts]).PHP_EOL;

                return;
            }

            $calls = (object) ['meta' => 0, 'text' => 0];

            app()->instance(\App\Services\WhatsApp\MetaCloud\MetaCatalogMessageSender::class, new class($calls) extends \App\Services\WhatsApp\MetaCloud\MetaCatalogMessageSender {
                private object $calls;

                public function __construct(object $calls)
                {
                    $this->calls = $calls;
                }

                public function send(\App\Models\WhatsAppConversation $conversation, \Illuminate\Support\Collection $items, string $body): array
                {
                    $this->calls->meta++;
                    usleep(1500000);

                    return [
                        'outcome' => 'accepted', 'message_id' => 'wamid.CATALOG-'.getmypid(), 'http_status' => 200,
                        'error_code' => null, 'error_category' => null, 'message_type' => 'product',
                        'retailer_ids' => ['bay-star-goa-yacht'], 'crm_message_id' => null,
                    ];
                }
            });
            app()->instance(\App\Services\WhatCrmOutboundMessageService::class, new class($calls) extends \App\Services\WhatCrmOutboundMessageService {
                private object $calls;

                public function __construct(object $calls)
                {
                    $this->calls = $calls;
                }

                public function sendText(array $data): array
                {
                    $this->calls->text++;

                    return ['success' => true, 'provider_message_id' => 'wamid.TEXT-'.getmypid()];
                }
            });

            $batch = \App\Models\WhatsAppAiReplyBatch::query()->findOrFail($target);
            $outcome = app(\App\Services\WhatsAppAiReplyService::class)->claimAndDeliver($batch, 'Here is the yacht we recommend.', null, [
                'items' => collect([(object) ['retailer_id' => 'bay-star-goa-yacht']]),
                'retailer_ids' => ['bay-star-goa-yacht'],
            ]);
            $batch->refresh();

            echo json_encode([
                'pid' => getmypid(),
                'outcome' => $outcome,
                'meta_calls' => $calls->meta,
                'text_calls' => $calls->text,
                'delivery_status' => $batch->delivery_status,
                'error' => $batch->error,
            ]).PHP_EOL;
        } finally {
            $this->tearDown();
        }
    }
}

(new WhatsAppCatalogRaceWorker())->execute($argv[1], $argv[2], $argv[3]);
