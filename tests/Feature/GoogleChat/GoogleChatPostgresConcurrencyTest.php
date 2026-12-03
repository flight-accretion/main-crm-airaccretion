<?php

namespace Tests\Feature\GoogleChat;

use App\Models\{LeadChatConversation, LeadChatMessage, LeadChatNotification, UserType};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Real multi-process ingestion against the isolated PostgreSQL QA schema.
 * Skipped unless GOOGLE_CHAT_PG_QA_ROOT is set (see GoogleChatTestCase).
 */
class GoogleChatPostgresConcurrencyTest extends GoogleChatTestCase
{
    private const WORKERS = 4;

    protected function setUp(): void
    {
        if (!static::usesPostgres()) {
            $this->markTestSkipped('Requires GOOGLE_CHAT_PG_QA_ROOT (isolated PostgreSQL QA).');
        }
        parent::setUp();
        $this->harden();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
    }

    private function mappedConversation(): LeadChatConversation
    {
        $role = (string) Str::uuid();
        DB::table('user_types')->insert(['id' => $role, 'user_type' => UserType::SALES_EXECUTIVE]);
        $rep = (string) Str::uuid();
        DB::table('users')->insert(['id' => $rep, 'name' => 'Rep', 'user_type_id' => $role, 'status' => 1]);
        $lead = (string) Str::uuid();
        DB::table('leads')->insert(['id' => $lead, 'representative_user_id' => $rep]);

        return LeadChatConversation::create([
            'lead_id' => $lead, 'google_space_name' => 'spaces/one',
            'google_thread_name' => 'spaces/one/threads/t', 'google_connection_status' => 'ready',
        ]);
    }

    private function google(string $id, string $createTime = '2026-11-30T10:00:00Z'): string
    {
        return json_encode([
            'name' => 'spaces/one/messages/'.$id, 'thread' => ['name' => 'spaces/one/threads/t'],
            'sender' => ['type' => 'HUMAN', 'name' => 'users/ops', 'displayName' => 'Ops'],
            'text' => 'Reply '.$id, 'createTime' => $createTime,
        ]);
    }

    /**
     * @param array<int, array<int, string>> $messagesPerWorker
     * @return array<int, array<int, string>>
     */
    private function runWorkers(array $messagesPerWorker): array
    {
        $startAt = (string) (microtime(true) + 3.0); // all workers boot first, then start together
        $processes = [];
        foreach ($messagesPerWorker as $i => $messages) {
            $command = array_merge(
                [PHP_BINARY, base_path('tests/Support/google_chat_pg_ingest_worker.php'), $this->pgSchema, $startAt],
                $messages
            );
            $processes[$i] = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], base_path(), null);
            $this->assertIsResource($processes[$i]);
        }
        $results = [];
        foreach ($processes as $i => $process) {
            $out = stream_get_contents($pipes[$i][1]);
            $err = stream_get_contents($pipes[$i][2]);
            $code = proc_close($process);
            $this->assertSame(0, $code, "Worker {$i} failed: ".$err);
            $results[$i] = json_decode(trim($out), true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    public function test_same_reply_ingested_concurrently_is_stored_and_notified_once(): void
    {
        $conversation = $this->mappedConversation();
        $results = $this->runWorkers(array_fill(0, self::WORKERS, [$this->google('same')]));

        $flat = array_merge(...array_values($results));
        $this->assertSame(1, count(array_keys($flat, 'imported')), json_encode($flat));
        foreach ($flat as $label) {
            $this->assertContains($label, ['imported', 'duplicate', 'error:unique_violation']);
        }
        $this->assertSame(1, LeadChatMessage::where('google_message_name', 'spaces/one/messages/same')->count());
        $message = LeadChatMessage::where('google_message_name', 'spaces/one/messages/same')->sole();
        $this->assertSame(1, LeadChatNotification::where('message_id', $message->id)->count());
        $this->assertSame($conversation->id, $message->conversation_id);
    }

    public function test_different_replies_in_one_thread_ingested_concurrently_are_all_kept(): void
    {
        $conversation = $this->mappedConversation();
        $perWorker = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $perWorker[] = [$this->google('r'.$i, sprintf('2026-11-30T10:0%d:00Z', $i))];
        }
        $results = $this->runWorkers($perWorker);

        $this->assertSame(array_fill(0, self::WORKERS, ['imported']), array_values($results));
        $this->assertSame(self::WORKERS, LeadChatMessage::where('conversation_id', $conversation->id)->count());
        $this->assertSame(
            sprintf('2026-11-30 10:0%d:00', self::WORKERS - 1),
            $conversation->fresh()->last_message_at->utc()->format('Y-m-d H:i:s'),
            'last_message_at must end at the newest reply whatever the commit order.'
        );
    }

    public function test_replayed_batch_across_processes_stays_idempotent(): void
    {
        $this->mappedConversation();
        $batch = [$this->google('a'), $this->google('b'), $this->google('c')];
        $results = $this->runWorkers([$batch, array_reverse($batch), $batch]);

        $flat = array_merge(...array_values($results));
        $this->assertSame(3, count(array_keys($flat, 'imported')), json_encode($flat));
        $this->assertSame(3, LeadChatMessage::count());
        $this->assertSame(3, LeadChatNotification::count());
    }
}
