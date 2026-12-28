<?php

namespace Tests\Feature\WhatsApp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Runs the four pending WhatsApp AI migrations up and down on real
 * PostgreSQL inside a disposable schema of the isolated QA database. The QA
 * database's public schema is never migrated by this test.
 */
class WhatsAppAiMigrationsPostgresTest extends IsolatedWave2PostgresTestCase
{
    private const MIGRATIONS = [
        '2026_12_15_182225_add_delivery_tracking_to_whatsapp_ai_reply_batches_table' => 'AddDeliveryTrackingToWhatsappAiReplyBatchesTable',
        '2026_12_16_134620_create_ai_knowledge_tables' => 'CreateAiKnowledgeTables',
        '2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables' => 'AddAiFollowupTrackingToWhatsappAiTables',
        '2026_12_17_100000_create_whatsapp_ai_usage_and_learning_tables' => 'CreateWhatsappAiUsageAndLearningTables',
    ];

    public function test_pending_whatsapp_ai_migrations_apply_and_roll_back_on_postgresql(): void
    {
        $original = DB::getDefaultConnection();
        $schema = 'wa_ai_mig_qa_'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
        config(['database.connections.wa_ai_mig' => config('database.connections.pgsql')]);
        $db = DB::connection('wa_ai_mig');
        $identity = $db->selectOne('select current_database() db, current_user as role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);
        $db->statement('CREATE SCHEMA '.$schema);

        try {
            foreach (['whatsapp_conversations', 'whatsapp_ai_reply_batches'] as $table) {
                $db->statement('CREATE TABLE '.$schema.'.'.$table.' (LIKE public.'.$table.' INCLUDING ALL)');
            }

            config(['database.connections.wa_ai_mig.schema' => $schema]);
            DB::purge('wa_ai_mig');
            $db = DB::connection('wa_ai_mig');
            $this->assertSame($schema, $db->selectOne('select current_schema() as schema')->schema);
            DB::setDefaultConnection('wa_ai_mig');

            // Start from the pre-migration shape even if the QA public table was migrated earlier.
            foreach (['delivery_status', 'outbound_body', 'send_started_at', 'send_accepted_at', 'provider_message_id', 'batch_type'] as $column) {
                $db->statement('ALTER TABLE whatsapp_ai_reply_batches DROP COLUMN IF EXISTS '.$column);
            }
            foreach (['ai_followup_sent_at', 'ai_followup_activity_version'] as $column) {
                $db->statement('ALTER TABLE whatsapp_conversations DROP COLUMN IF EXISTS '.$column);
            }

            $instances = [];
            foreach (self::MIGRATIONS as $file => $class) {
                require_once database_path('migrations/'.$file.'.php');
                $instances[$file] = new $class();
                $instances[$file]->up();
            }

            foreach (['delivery_status', 'outbound_body', 'send_started_at', 'send_accepted_at', 'provider_message_id', 'batch_type'] as $column) {
                $this->assertTrue(Schema::hasColumn('whatsapp_ai_reply_batches', $column), $column);
            }
            $this->assertTrue(Schema::hasColumn('whatsapp_conversations', 'ai_followup_activity_version'));
            foreach (['ai_knowledge_sources', 'ai_knowledge_items', 'ai_knowledge_revisions'] as $table) {
                $this->assertTrue(Schema::hasTable($table), $table);
            }
            $this->assertMatchesRegularExpression(
                "/^'reply'(::character varying)?$/",
                (string) $db->selectOne(
                    "select column_default from information_schema.columns where table_schema = ? and table_name = 'whatsapp_ai_reply_batches' and column_name = 'batch_type'",
                    [$schema]
                )->column_default
            );

            foreach (['whatsapp_ai_usage_events', 'ai_sales_learning_examples'] as $table) {
                $this->assertTrue(Schema::hasTable($table), $table);
            }
            // Token columns stay nullable: unreported usage is unknown, not zero.
            $this->assertSame('YES', $db->selectOne(
                "select is_nullable from information_schema.columns where table_schema = ? and table_name = 'whatsapp_ai_usage_events' and column_name = 'total_tokens'",
                [$schema]
            )->is_nullable);
            $db->table('ai_sales_learning_examples')->insert(['id' => (string) Str::uuid(), 'conversation_id' => (string) Str::uuid(), 'fingerprint' => str_repeat('a', 64), 'outcome' => 'converted_full_payment', 'processed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $this->assertSame(0, $db->table('ai_sales_learning_examples')->insertOrIgnore(['id' => (string) Str::uuid(), 'conversation_id' => (string) Str::uuid(), 'fingerprint' => str_repeat('a', 64), 'outcome' => 'converted_full_payment', 'processed_at' => now(), 'created_at' => now(), 'updated_at' => now()]), 'Fingerprint is unique.');

            // Re-running the follow-up migration is a no-op (guarded), as on partially migrated servers.
            $instances['2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables']->up();

            foreach (array_reverse($instances) as $migration) {
                $migration->down();
            }

            $this->assertFalse(Schema::hasColumn('whatsapp_ai_reply_batches', 'delivery_status'));
            $this->assertFalse(Schema::hasColumn('whatsapp_ai_reply_batches', 'batch_type'));
            $this->assertFalse(Schema::hasColumn('whatsapp_conversations', 'ai_followup_activity_version'));
            $this->assertFalse(Schema::hasTable('ai_knowledge_items'));
            $this->assertFalse(Schema::hasTable('whatsapp_ai_usage_events'));
            $this->assertFalse(Schema::hasTable('ai_sales_learning_examples'));

            fwrite(STDOUT, json_encode(['whatsapp_ai_migrations_pg' => 'up_down_ok', 'schema' => 'disposable']).PHP_EOL);
        } finally {
            DB::setDefaultConnection($original);

            if (!preg_match('/^wa_ai_mig_qa_[a-f0-9]{12}$/', $schema)) {
                throw new \RuntimeException('Unsafe cleanup.');
            }

            $db->statement('DROP SCHEMA IF EXISTS '.$schema.' CASCADE');
            DB::purge('wa_ai_mig');
        }
    }
}
