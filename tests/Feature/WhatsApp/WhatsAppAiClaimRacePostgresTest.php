<?php

namespace Tests\Feature\WhatsApp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Genuine multi-process PostgreSQL proof that a WhatsApp AI batch is claimed by
 * exactly one worker. Workers are separate PHP processes (as separate Docker
 * containers would be) sharing nothing but PostgreSQL: no cache lock is relied on.
 */
class WhatsAppAiClaimRacePostgresTest extends IsolatedWave2PostgresTestCase
{
    public function test_two_worker_processes_claim_one_batch_exactly_once(): void
    {
        $original = DB::getDefaultConnection();
        $schema = 'wa_ai_claim_qa_'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
        config(['database.connections.wa_ai_race' => config('database.connections.pgsql')]);
        $race = DB::connection('wa_ai_race');
        $identity = $race->selectOne('select current_database() db, current_user as role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);

        foreach (['whatsapp_conversations', 'whatsapp_ai_reply_batches'] as $table) {
            if (!$race->getSchemaBuilder()->hasTable($table)) {
                $this->markTestSkipped('QA database lacks '.$table.'.');
            }
        }

        $race->statement('CREATE SCHEMA '.$schema);
        $processes = [];

        try {
            foreach (['whatsapp_contacts', 'whatsapp_conversations', 'whatsapp_ai_reply_batches'] as $table) {
                $race->statement('CREATE TABLE '.$schema.'.'.$table.' (LIKE public.'.$table.' INCLUDING ALL)');
            }

            config(['database.connections.wa_ai_race.schema' => $schema]);
            DB::purge('wa_ai_race');
            $race = DB::connection('wa_ai_race');
            $this->assertSame($schema, $race->selectOne('select current_schema() as schema')->schema);

            $contact = (string) Str::uuid();
            $conversation = (string) Str::uuid();
            $batch = (string) Str::uuid();
            $race->table('whatsapp_contacts')->insert([
                'id' => $contact, 'normalized_phone' => '9000000001', 'raw_phone' => '+919000000001',
                'name' => 'Synthetic race contact', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $race->table('whatsapp_conversations')->insert([
                'id' => $conversation, 'contact_id' => $contact, 'channel' => 'sales',
                'conversation_owner' => 'AI', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $race->table('whatsapp_ai_reply_batches')->insert([
                'id' => $batch, 'conversation_id' => $conversation, 'status' => 'pending',
                'process_after' => now()->subSecond(), 'message_ids' => json_encode([]),
                'created_at' => now()->subSeconds(3), 'updated_at' => now()->subSeconds(3),
            ]);

            // Hold the conversation row so both workers queue on the same PostgreSQL lock.
            $race->beginTransaction();
            $race->table('whatsapp_conversations')->where('id', $conversation)->lockForUpdate()->first();

            foreach ([1, 2] as $_) {
                $process = new Process(
                    [PHP_BINARY, base_path('tests/Support/whatsapp_ai_claim_worker.php'), $schema, $batch],
                    base_path()
                );
                $process->setTimeout(60);
                $process->start();
                $processes[] = $process;
            }

            $waiters = 0;
            $deadline = microtime(true) + 20;

            do {
                $race->select('SELECT pg_stat_clear_snapshot()');
                $waiters = (int) $race->selectOne(
                    "select count(*) as n from pg_stat_activity where application_name='whatsapp-ai-claim-worker' and wait_event_type='Lock'"
                )->n;

                if ($waiters >= 2) {
                    break;
                }

                usleep(50000);
            } while (microtime(true) < $deadline);

            $race->commit();

            $claims = [];

            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $result = json_decode(trim($process->getOutput()), true);
                $this->assertIsArray($result, $process->getOutput());
                $claims[] = $result['claimed'];
            }

            sort($claims);
            $this->assertSame([false, true], $claims, 'Exactly one worker may claim the batch.');
            $this->assertGreaterThanOrEqual(2, $waiters, 'Both workers must overlap at the database lock.');
            $row = $race->table('whatsapp_ai_reply_batches')->where('id', $batch)->first();
            $this->assertSame('processing', $row->status);
            $this->assertNotNull($row->locked_at);

            fwrite(STDOUT, json_encode(['whatsapp_ai_claim_race' => $claims, 'simultaneous_waiters' => $waiters]).PHP_EOL);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }

            while ($race->transactionLevel() > 0) {
                $race->rollBack();
            }

            DB::setDefaultConnection($original);

            // Newly created synthetic schema only; never public or an existing schema.
            if (!preg_match('/^wa_ai_claim_qa_[a-f0-9]{12}$/', $schema)) {
                throw new \RuntimeException('Unsafe cleanup.');
            }

            $race->statement('DROP SCHEMA IF EXISTS '.$schema.' CASCADE');
            DB::purge('wa_ai_race');
        }
    }
}
