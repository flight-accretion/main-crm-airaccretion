<?php

namespace Tests\Feature\WhatsApp;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedWave2PostgresTestCase;

/**
 * Multi-process PostgreSQL proof of the WhatsApp AI send gate (claimSend, the
 * delivery linearization point). Workers are separate PHP processes sharing
 * nothing but PostgreSQL, as separate containers would. Each scenario runs in
 * its own disposable schema of the isolated QA database; the provider is an
 * in-process fake, so nothing is ever sent.
 *
 * Proven here: duplicate senders, human takeover, kill switch and new customer
 * activity committed while a sender waits at the gate all block the send.
 * Also proven (and documented as the residual boundary): a takeover committed
 * AFTER the gate, while the provider call is in flight, cannot stop that one
 * message; it is accepted, flagged on the batch, and never resent.
 */
class WhatsAppAiDeliveryRacePostgresTest extends IsolatedWave2PostgresTestCase
{
    private const SCHEMA_PATTERN = '/^wa_ai_send_qa_[a-f0-9]{12}$/';

    public function test_two_senders_at_the_gate_result_in_exactly_one_send(): void
    {
        $this->scenario(function (Connection $db, array $ids) {
            $db->beginTransaction();
            $db->table('whatsapp_conversations')->where('id', $ids['conversation'])->lockForUpdate()->first();
            $workers = [$this->worker($ids, 'claim'), $this->worker($ids, 'claim')];
            $waiters = $this->waitForLockWaiters($db, 2);
            $db->commit();

            $claims = array_map(fn ($worker) => $this->result($worker)['claimed'], $workers);
            sort($claims);

            $this->assertGreaterThanOrEqual(2, $waiters, 'Both senders must overlap at the database lock.');
            $this->assertSame([false, true], $claims, 'Exactly one sender may pass the gate.');
            $this->assertSame('sending', $db->table('whatsapp_ai_reply_batches')->where('id', $ids['batch'])->value('delivery_status'));

            return ['two_senders' => $claims, 'waiters' => $waiters];
        });
    }

    public function test_takeover_committed_while_sender_waits_blocks_the_send(): void
    {
        $this->scenario(function (Connection $db, array $ids) {
            $db->beginTransaction();
            $db->table('whatsapp_conversations')->where('id', $ids['conversation'])->lockForUpdate()->first();
            $worker = $this->worker($ids, 'claim');
            $waiters = $this->waitForLockWaiters($db, 1);
            $db->table('whatsapp_conversations')->where('id', $ids['conversation'])->update(['conversation_owner' => 'HUMAN']);
            $db->commit();

            $this->assertSame(1, $waiters);
            $this->assertFalse($this->result($worker)['claimed']);
            $this->assertNull($db->table('whatsapp_ai_reply_batches')->where('id', $ids['batch'])->value('delivery_status'));

            return ['takeover_while_waiting' => 'blocked'];
        });
    }

    public function test_kill_switch_committed_while_sender_waits_blocks_the_send(): void
    {
        $this->scenario(function (Connection $db, array $ids) {
            $db->beginTransaction();
            $db->table('whatsapp_conversations')->where('id', $ids['conversation'])->lockForUpdate()->first();
            $worker = $this->worker($ids, 'claim');
            $waiters = $this->waitForLockWaiters($db, 1);
            $db->table('whatsapp_ai_agent_settings')->update(['enabled' => false]);
            $db->commit();

            $this->assertSame(1, $waiters);
            $this->assertFalse($this->result($worker)['claimed']);
            $this->assertNull($db->table('whatsapp_ai_reply_batches')->where('id', $ids['batch'])->value('delivery_status'));

            return ['kill_switch_while_waiting' => 'blocked'];
        });
    }

    public function test_new_customer_activity_while_followup_waits_blocks_the_send(): void
    {
        $this->scenario(function (Connection $db, array $ids) {
            $db->beginTransaction();
            $db->table('whatsapp_conversations')->where('id', $ids['conversation'])->lockForUpdate()->first();
            $worker = $this->worker($ids, 'claim', 0);
            $waiters = $this->waitForLockWaiters($db, 1);
            $db->table('whatsapp_conversations')->where('id', $ids['conversation'])->update(['activity_version' => 1]);
            $db->commit();

            $this->assertSame(1, $waiters);
            $this->assertFalse($this->result($worker)['claimed']);

            return ['activity_version_while_waiting' => 'blocked'];
        });
    }

    public function test_takeover_during_in_flight_send_is_accepted_flagged_and_not_resent(): void
    {
        $this->scenario(function (Connection $db, array $ids) {
            $worker = $this->worker($ids, 'deliver');

            // Wait until the gate has been passed (status "sending"), then take over.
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
            $this->assertSame('accepted', $result['delivery_status']);
            $this->assertStringContainsString('after human takeover (cannot be recalled)', (string) $result['error']);

            return ['takeover_in_flight' => 'accepted_and_flagged'];
        });
    }

    private function scenario(callable $body): void
    {
        $original = DB::getDefaultConnection();
        $schema = 'wa_ai_send_qa_'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
        config(['database.connections.wa_ai_send' => config('database.connections.pgsql')]);
        $db = DB::connection('wa_ai_send');
        $identity = $db->selectOne('select current_database() db, current_user as role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);

        $tables = ['whatsapp_contacts', 'whatsapp_conversations', 'whatsapp_ai_reply_batches', 'whatsapp_ai_agent_settings', 'leads', 'clients'];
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

            config(['database.connections.wa_ai_send.schema' => $schema]);
            DB::purge('wa_ai_send');
            $db = DB::connection('wa_ai_send');
            $this->assertSame($schema, $db->selectOne('select current_schema() as schema')->schema);

            // Pending delivery/follow-up migrations, applied only inside this disposable schema.
            DB::setDefaultConnection('wa_ai_send');
            foreach ([
                '2026_12_15_182225_add_delivery_tracking_to_whatsapp_ai_reply_batches_table' => 'AddDeliveryTrackingToWhatsappAiReplyBatchesTable',
                '2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables' => 'AddAiFollowupTrackingToWhatsappAiTables',
            ] as $file => $class) {
                require_once database_path('migrations/'.$file.'.php');
                (new $class())->up();
            }
            DB::setDefaultConnection($original);

            $ids = $this->seedScenario($db);
            $ids['schema'] = $schema;
            $evidence = $body($db, $ids);

            fwrite(STDOUT, json_encode(['whatsapp_ai_delivery_race' => $evidence]).PHP_EOL);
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

            // Newly created synthetic schema only; never public or an existing schema.
            if (!preg_match(self::SCHEMA_PATTERN, $schema)) {
                throw new \RuntimeException('Unsafe cleanup.');
            }

            $db->statement('DROP SCHEMA IF EXISTS '.$schema.' CASCADE');
            DB::purge('wa_ai_send');
        }
    }

    /** @var Process[] */
    private array $processes = [];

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
            'id' => $contact, 'normalized_phone' => '9000000002', 'raw_phone' => '+919000000002',
            'name' => 'Synthetic send contact', 'created_at' => now(), 'updated_at' => now(),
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

    private function worker(array $ids, string $mode, ?int $expectedVersion = null): Process
    {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/whatsapp_ai_delivery_worker.php'), $ids['schema'], $ids['batch'], $mode, (string) ($expectedVersion ?? '')],
            base_path()
        );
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
                "select count(*) as n from pg_stat_activity where application_name='whatsapp-ai-send-worker' and wait_event_type='Lock'"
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
