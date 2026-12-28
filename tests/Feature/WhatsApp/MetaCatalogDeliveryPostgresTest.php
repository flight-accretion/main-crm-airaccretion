<?php

namespace Tests\Feature\WhatsApp;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * PostgreSQL acceptance for direct Meta catalog messaging, inside disposable
 * schemas of the isolated QA database (the QA public schema is never
 * migrated): the 2026_12_27 migration up/down/up, exactly-once catalog
 * delivery across separate processes under the existing send gate, the
 * in-flight takeover boundary without a text fallback, and webhook status
 * de-duplication under concurrent redelivery. Meta and WhatCRM are faked.
 */
class MetaCatalogDeliveryPostgresTest extends IsolatedWave2PostgresTestCase
{
    private const SCHEMA_PATTERN = '/^wa_cat_qa_[a-f0-9]{12}$/';

    private const CATALOG_COLUMNS = ['delivery_channel', 'catalog_message_type', 'catalog_retailer_ids', 'catalog_delivery_status', 'catalog_error_code'];

    /** @var Process[] */
    private array $processes = [];

    public function test_catalog_messaging_migration_up_down_up_on_postgresql(): void
    {
        $this->scenario(function (Connection $db, array $ids, string $schema) {
            foreach (self::CATALOG_COLUMNS as $column) {
                $this->assertTrue(Schema::hasColumn('whatsapp_ai_reply_batches', $column), $column);
            }
            $this->assertNotNull($db->selectOne("select 1 from pg_indexes where schemaname = ? and tablename = 'meta_whatsapp_webhook_events' and indexdef ilike '%unique%event_key%'", [$schema]));
            $this->assertContains($db->selectOne("select data_type from information_schema.columns where table_schema = ? and table_name = 'whatsapp_ai_reply_batches' and column_name = 'catalog_retailer_ids'", [$schema])->data_type, ['json', 'jsonb']);

            $migration = new \AddMetaCatalogMessaging();
            $migration->down();
            $this->assertFalse(Schema::hasTable('meta_whatsapp_webhook_events'));
            foreach (self::CATALOG_COLUMNS as $column) {
                $this->assertFalse(Schema::hasColumn('whatsapp_ai_reply_batches', $column), $column);
            }
            $this->assertTrue(Schema::hasColumn('whatsapp_ai_reply_batches', 'delivery_status'), 'Earlier delivery tracking survives the rollback.');
            $this->assertSame(1, $db->table('whatsapp_ai_reply_batches')->where('id', $ids['batch'])->count(), 'Existing rows survive the rollback.');

            $migration->up();
            $this->assertTrue(Schema::hasTable('meta_whatsapp_webhook_events'));
            $this->assertTrue(Schema::hasColumn('whatsapp_ai_reply_batches', 'catalog_delivery_status'));

            // The QA public schema is untouched.
            $this->assertNull($db->selectOne("select to_regclass('public.meta_whatsapp_webhook_events') as r")->r);
            $this->assertNull($db->selectOne("select 1 from information_schema.columns where table_schema = 'public' and table_name = 'whatsapp_ai_reply_batches' and column_name = 'catalog_delivery_status'"));

            return ['catalog_migration' => 'up_down_up_ok'];
        });
    }

    public function test_two_catalog_senders_at_the_gate_send_exactly_one_message(): void
    {
        $this->scenario(function (Connection $db, array $ids) {
            $db->beginTransaction();
            $db->table('whatsapp_conversations')->where('id', $ids['conversation'])->lockForUpdate()->first();
            $workers = [$this->worker($ids['schema'], 'catalog', $ids['batch']), $this->worker($ids['schema'], 'catalog', $ids['batch'])];
            $waiters = $this->waitForLockWaiters($db, 2);
            $db->commit();

            $results = array_map(fn ($worker) => $this->result($worker), $workers);
            $outcomes = array_column($results, 'outcome');
            sort($outcomes);

            $this->assertGreaterThanOrEqual(2, $waiters, 'Both senders must overlap at the database lock.');
            $this->assertSame(['accepted', 'blocked'], $outcomes);
            $this->assertSame(1, array_sum(array_column($results, 'meta_calls')), 'Exactly one Meta request.');
            $this->assertSame(0, array_sum(array_column($results, 'text_calls')), 'No WhatCRM text in addition to the catalog message.');

            $batch = $db->table('whatsapp_ai_reply_batches')->where('id', $ids['batch'])->first();
            $this->assertSame(['accepted', 'meta_catalog', 'accepted'], [$batch->delivery_status, $batch->delivery_channel, $batch->catalog_delivery_status]);
            $this->assertStringStartsWith('wamid.CATALOG-', $batch->provider_message_id);
            $this->assertSame(['bay-star-goa-yacht'], json_decode($batch->catalog_retailer_ids, true));

            return ['two_catalog_senders' => $outcomes, 'waiters' => $waiters];
        });
    }

    public function test_takeover_during_in_flight_catalog_send_is_flagged_and_never_followed_by_text(): void
    {
        $this->scenario(function (Connection $db, array $ids) {
            $worker = $this->worker($ids['schema'], 'catalog', $ids['batch']);

            $deadline = microtime(true) + 20;
            do {
                $status = $db->table('whatsapp_ai_reply_batches')->where('id', $ids['batch'])->value('delivery_status');
                if ($status === 'sending') {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);

            $this->assertSame('sending', $status, 'The sender must pass the gate first.');
            $db->table('whatsapp_conversations')->where('id', $ids['conversation'])->update(['conversation_owner' => 'HUMAN']);

            $result = $this->result($worker);
            $this->assertSame('accepted', $result['outcome']);
            $this->assertSame([1, 0], [$result['meta_calls'], $result['text_calls']]);
            $this->assertStringContainsString('after human takeover (cannot be recalled)', (string) $result['error']);

            return ['catalog_takeover_in_flight' => 'accepted_and_flagged'];
        });
    }

    public function test_concurrent_status_redelivery_is_applied_exactly_once(): void
    {
        $this->scenario(function (Connection $db, array $ids) {
            $wamid = 'wamid.CATALOG-RACE';
            $db->table('whatsapp_messages')->insert([
                'id' => (string) Str::uuid(), 'conversation_id' => $ids['conversation'], 'provider_message_id' => $wamid,
                'direction' => 'outgoing', 'sender_type' => 'agent', 'message_type' => 'product', 'body' => 'Synthetic catalog message',
                'provider_status' => 'accepted', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $db->table('whatsapp_ai_reply_batches')->where('id', $ids['batch'])->update([
                'status' => 'sent', 'delivery_status' => 'accepted', 'provider_message_id' => $wamid,
                'delivery_channel' => 'meta_catalog', 'catalog_delivery_status' => 'accepted',
            ]);

            // Hold the event's idempotency key uncommitted so both workers
            // reach ON CONFLICT on it at the same time, then release it.
            $key = hash('sha256', implode('|', ['status', $wamid, 'delivered', '1750000002']));
            $db->beginTransaction();
            $db->table('meta_whatsapp_webhook_events')->insert([
                'id' => (string) Str::uuid(), 'event_key' => $key, 'kind' => 'status', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $workers = [$this->worker($ids['schema'], 'webhook', $wamid), $this->worker($ids['schema'], 'webhook', $wamid)];
            $waiters = $this->waitForLockWaiters($db, 2);
            $db->rollBack();

            $counts = array_map(fn ($worker) => $this->result($worker)['counts'], $workers);
            $applied = array_sum(array_column($counts, 'applied'));
            $duplicates = array_sum(array_column($counts, 'duplicate'));

            $this->assertGreaterThanOrEqual(2, $waiters, 'Both deliveries must overlap at the unique key.');
            $this->assertSame([1, 1], [$applied, $duplicates]);
            $this->assertSame(1, $db->table('meta_whatsapp_webhook_events')->where('event_key', $key)->count());
            $this->assertSame('delivered', $db->table('whatsapp_messages')->where('provider_message_id', $wamid)->value('provider_status'));
            $this->assertSame('delivered', $db->table('whatsapp_ai_reply_batches')->where('id', $ids['batch'])->value('catalog_delivery_status'));

            return ['status_redelivery' => ['applied' => $applied, 'duplicate' => $duplicates, 'waiters' => $waiters]];
        });
    }

    // ------------------------------------------------------------------

    private function scenario(callable $body): void
    {
        $original = DB::getDefaultConnection();
        $schema = 'wa_cat_qa_'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
        config(['database.connections.wa_cat' => config('database.connections.pgsql')]);
        $db = DB::connection('wa_cat');
        $identity = $db->selectOne('select current_database() db, current_user as role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);

        $tables = ['whatsapp_contacts', 'whatsapp_conversations', 'whatsapp_messages', 'whatsapp_ai_reply_batches', 'whatsapp_ai_agent_settings', 'leads', 'clients'];
        foreach ($tables as $table) {
            if (!$db->getSchemaBuilder()->hasTable($table)) {
                $this->markTestSkipped('QA database lacks '.$table.'.');
            }
        }

        $db->statement('CREATE SCHEMA '.$schema);
        $this->processes = [];

        try {
            foreach ($tables as $table) {
                $db->statement('CREATE TABLE '.$schema.'.'.$table.' (LIKE public.'.$table.' INCLUDING ALL)');
            }

            config(['database.connections.wa_cat.schema' => $schema]);
            DB::purge('wa_cat');
            $db = DB::connection('wa_cat');
            $this->assertSame($schema, $db->selectOne('select current_schema() as schema')->schema);

            // Pending WhatsApp AI migrations, applied only inside this disposable schema.
            DB::setDefaultConnection('wa_cat');
            foreach ([
                '2026_12_15_182225_add_delivery_tracking_to_whatsapp_ai_reply_batches_table' => 'AddDeliveryTrackingToWhatsappAiReplyBatchesTable',
                '2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables' => 'AddAiFollowupTrackingToWhatsappAiTables',
                '2026_12_27_100000_add_meta_catalog_messaging' => 'AddMetaCatalogMessaging',
            ] as $file => $class) {
                require_once database_path('migrations/'.$file.'.php');
                (new $class())->up();
            }

            $ids = $this->seedScenario($db);
            $ids['schema'] = $schema;
            $evidence = $body($db, $ids, $schema);
            DB::setDefaultConnection($original);

            fwrite(STDOUT, json_encode(['meta_catalog_delivery_pg' => $evidence]).PHP_EOL);
        } finally {
            foreach ($this->processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }

            while ($db->transactionLevel() > 0) {
                $db->rollBack();
            }

            DB::setDefaultConnection($original);

            if (!preg_match(self::SCHEMA_PATTERN, $schema)) {
                throw new \RuntimeException('Unsafe cleanup.');
            }

            $db->statement('DROP SCHEMA IF EXISTS '.$schema.' CASCADE');
            DB::purge('wa_cat');
        }
    }

    private function seedScenario(Connection $db): array
    {
        $contact = (string) Str::uuid();
        $conversation = (string) Str::uuid();
        $batch = (string) Str::uuid();

        $db->table('whatsapp_ai_agent_settings')->insert([
            'id' => (string) Str::uuid(), 'enabled' => true, 'auto_reply_enabled' => true, 'provider' => 'openai',
            'model' => 'gpt-4o-mini', 'prompt' => 'Synthetic prompt', 'buffer_seconds' => 2,
            'api_key_encrypted' => Crypt::encryptString('synthetic-test-key'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $db->table('whatsapp_contacts')->insert([
            'id' => $contact, 'normalized_phone' => '9000000003', 'raw_phone' => '+919000000003',
            'name' => 'Synthetic catalog contact', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $db->table('whatsapp_conversations')->insert([
            'id' => $conversation, 'contact_id' => $contact, 'channel' => 'sales', 'conversation_owner' => 'AI',
            'activity_version' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $db->table('whatsapp_ai_reply_batches')->insert([
            'id' => $batch, 'conversation_id' => $conversation, 'status' => 'processing', 'locked_at' => now(),
            'process_after' => now()->subSecond(), 'message_ids' => json_encode([]),
            'created_at' => now()->subSeconds(3), 'updated_at' => now()->subSeconds(3),
        ]);

        return ['conversation' => $conversation, 'batch' => $batch];
    }

    private function worker(string $schema, string $mode, string $target): Process
    {
        $process = new Process([PHP_BINARY, base_path('tests/Support/whatsapp_catalog_race_worker.php'), $schema, $mode, $target], base_path());
        $process->setTimeout(60);
        $process->start();
        $this->processes[] = $process;

        return $process;
    }

    private function waitForLockWaiters(Connection $db, int $expected): int
    {
        $waiters = 0;
        $deadline = microtime(true) + 20;

        do {
            $db->select('SELECT pg_stat_clear_snapshot()');
            $waiters = (int) $db->selectOne(
                "select count(*) as n from pg_stat_activity where application_name='whatsapp-catalog-race-worker' and wait_event_type='Lock'"
            )->n;

            if ($waiters >= $expected) {
                break;
            }

            usleep(50000);
        } while (microtime(true) < $deadline);

        return $waiters;
    }

    private function result(Process $process): array
    {
        $process->wait();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
        $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
        $result = json_decode((string) end($lines), true);
        $this->assertIsArray($result, $process->getOutput());

        return $result;
    }
}
