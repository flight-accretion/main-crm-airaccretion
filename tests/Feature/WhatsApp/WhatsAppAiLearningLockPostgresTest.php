<?php

namespace Tests\Feature\WhatsApp;

use App\Services\WhatsApp\WhatsAppAiSalesLearningService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * FIX-05: weekly learning is exclusive across containers through a PostgreSQL
 * session advisory lock (not Laravel's local-cache withoutOverlapping). A
 * second database session stands in for another container. Runs in a
 * disposable schema of the isolated QA database; no AI call is made.
 */
class WhatsAppAiLearningLockPostgresTest extends IsolatedWave2PostgresTestCase
{
    public function test_a_run_held_by_another_session_is_skipped_and_the_lock_is_released_after_a_run(): void
    {
        Http::fake(fn () => Http::response(['error' => 'no AI call expected'], 599));
        $original = DB::getDefaultConnection();
        $schema = 'wa_ai_lrn_qa_'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
        config([
            'database.connections.wa_ai_lrn' => config('database.connections.pgsql'),
            'database.connections.wa_ai_lrn_holder' => config('database.connections.pgsql'),
        ]);
        $db = DB::connection('wa_ai_lrn');
        $holder = DB::connection('wa_ai_lrn_holder');
        $identity = $db->selectOne('select current_database() db, current_user as role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);
        $db->statement('CREATE SCHEMA '.$schema);
        $held = false;

        try {
            foreach (['whatsapp_ai_agent_settings', 'whatsapp_contacts', 'whatsapp_conversations', 'whatsapp_messages', 'leads', 'clients', 'lead_followups'] as $table) {
                $db->statement('CREATE TABLE '.$schema.'.'.$table.' (LIKE public.'.$table.' INCLUDING ALL)');
            }

            config(['database.connections.wa_ai_lrn.schema' => $schema]);
            DB::purge('wa_ai_lrn');
            $db = DB::connection('wa_ai_lrn');
            $this->assertSame($schema, $db->selectOne('select current_schema() as schema')->schema);
            DB::setDefaultConnection('wa_ai_lrn');

            foreach ([
                '2026_12_16_134620_create_ai_knowledge_tables' => 'CreateAiKnowledgeTables',
                '2026_12_17_100000_create_whatsapp_ai_usage_and_learning_tables' => 'CreateWhatsappAiUsageAndLearningTables',
            ] as $file => $class) {
                require_once database_path('migrations/'.$file.'.php');
                (new $class())->up();
            }

            $db->table('whatsapp_ai_agent_settings')->insert([
                'id' => (string) Str::uuid(), 'enabled' => true, 'auto_reply_enabled' => true, 'provider' => 'openai',
                'model' => 'gpt-4o-mini', 'prompt' => 'Synthetic prompt', 'buffer_seconds' => 2,
                'api_key_encrypted' => Crypt::encryptString('synthetic-test-key'),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // Learning is flag-gated inside run(); the lock is checked after the flag.
            config(["whatcrm.ai_sales_learning_enabled" => true]);

            // "Another container" holds the run lock.
            $holder->selectOne('SELECT pg_advisory_lock(CAST(? AS bigint))', [WhatsAppAiSalesLearningService::RUN_LOCK_KEY]);
            $held = true;

            $skipped = app(WhatsAppAiSalesLearningService::class)->run();
            $this->assertSame(['status' => 'skipped', 'reason' => 'already_running'], $skipped);

            $holder->selectOne('SELECT pg_advisory_unlock(CAST(? AS bigint))', [WhatsAppAiSalesLearningService::RUN_LOCK_KEY]);
            $held = false;

            $ran = app(WhatsAppAiSalesLearningService::class)->run();
            $this->assertSame('success', $ran['status']);
            $this->assertSame(0, $ran['conversations']);

            // The finished run released its session lock: another session can take it.
            $this->assertSame(1, (int) $holder->selectOne(
                'SELECT CASE WHEN pg_try_advisory_lock(CAST(? AS bigint)) THEN 1 ELSE 0 END AS acquired',
                [WhatsAppAiSalesLearningService::RUN_LOCK_KEY]
            )->acquired);
            $holder->selectOne('SELECT pg_advisory_unlock(CAST(? AS bigint))', [WhatsAppAiSalesLearningService::RUN_LOCK_KEY]);
            Http::assertNothingSent();

            fwrite(STDOUT, json_encode(['whatsapp_ai_learning_lock' => ['held_elsewhere' => 'skipped', 'after_release' => 'ran', 'released_after_run' => true]]).PHP_EOL);
        } finally {
            if ($held) {
                $holder->selectOne('SELECT pg_advisory_unlock(CAST(? AS bigint))', [WhatsAppAiSalesLearningService::RUN_LOCK_KEY]);
            }

            DB::setDefaultConnection($original);

            if (!preg_match('/^wa_ai_lrn_qa_[a-f0-9]{12}$/', $schema)) {
                throw new \RuntimeException('Unsafe cleanup.');
            }

            $db->statement('DROP SCHEMA IF EXISTS '.$schema.' CASCADE');
            DB::purge('wa_ai_lrn');
            DB::purge('wa_ai_lrn_holder');
        }
    }
}
