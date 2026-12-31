<?php

namespace App\Console\Commands;

use App\Models\LeadChatConversation;
use App\Services\GoogleChat\{GoogleChatClient, GoogleChatInboundService};
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\{Cache, Log};

/**
 * Recovers Google thread replies that Pub/Sub did not deliver.
 *
 * Fair scheduling: conversations are taken stalest-first, but a conversation
 * that failed is put on an exponential cache-held backoff (1 to 60 minutes)
 * and skipped while backing off, so a few broken threads can never occupy
 * every slot. google_reconciled_at is only written after a complete pass.
 */
class ReconcileGoogleChatMessages extends Command
{
    protected $signature = 'google-chat:reconcile {--limit=50} {--max-seconds=50} {--lead= : Recover only this mapped lead}';
    protected $description = 'Recover messages in mapped Google threads without exporting historical CRM messages';

    /** Google list pages read per thread per run (100 messages each). */
    public const MAX_PAGES_PER_THREAD = 20;

    /** Message-level errors tolerated before giving up on a conversation for this run. */
    public const MAX_MESSAGE_ERRORS = 3;

    /** Candidate rows read per selected slot, to look past conversations in backoff. */
    private const CANDIDATE_FACTOR = 10;

    private const BACKOFF_MAX_MINUTES = 60;

    public function handle(GoogleChatClient $client, GoogleChatInboundService $inbound): int
    {
        if (!$client->enabled()) {
            if ($this->option('lead') !== null) {
                $this->error('Google Chat is disabled.');
                return self::FAILURE;
            }
            return self::SUCCESS;
        }
        $limit = max(1, min(500, (int) $this->option('limit')));
        $deadline = microtime(true) + max(5, (int) $this->option('max-seconds'));
        $failed = false;
        $stats = ['reconciled' => 0, 'partial' => 0, 'failed' => 0, 'backoff_skipped' => 0, 'imported' => 0];

        $leadId = $this->option('lead');
        if ($leadId !== null) {
            if (!\Illuminate\Support\Str::isUuid($leadId)) {
                $this->error('Expected a CRM lead UUID.');
                return self::FAILURE;
            }
            $conversations = LeadChatConversation::where('lead_id', $leadId)
                ->whereNotNull('google_thread_name')
                ->whereIn('google_space_name', config('services.google_chat.allowed_spaces', []))->get();
            if ($conversations->count() !== 1) {
                $this->error('No unique approved Google Chat thread for this lead.');
                return self::FAILURE;
            }
        } else {
            $conversations = $this->dueConversations($limit, $stats);
        }

        foreach ($conversations as $conversation) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $result = $this->reconcile($client, $inbound, $conversation, $deadline);
            $stats['imported'] += $result['imported'];
            if ($result['status'] === 'ok') {
                $conversation->update(['google_reconciled_at' => now()]);
                Cache::forget($this->backoffKey($conversation->id));
                $stats['reconciled']++;
                continue;
            }
            if ($result['status'] === 'failed') {
                $failed = true;
                $stats['failed']++;
            } else {
                $stats['partial']++;
            }
            // A manual diagnostic must not penalize the normal scheduled recovery.
            if ($leadId === null) {
                $this->backOff($conversation->id, $result['status'] === 'partial');
            }
        }

        if ($stats['imported'] || $stats['failed'] || $stats['partial']) {
            Log::info('google_chat.reconcile.summary', $stats);
        }

        if ($leadId !== null) {
            $this->line(json_encode($stats, JSON_THROW_ON_ERROR));
            return $stats['reconciled'] === 1 ? self::SUCCESS : self::FAILURE;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Stalest-first candidates, excluding conversations still in backoff.
     */
    private function dueConversations(int $limit, array &$stats)
    {
        $candidates = LeadChatConversation::whereNotNull('google_thread_name')
            ->whereIn('google_space_name', config('services.google_chat.allowed_spaces', []))
            ->orderByRaw('CASE WHEN google_reconciled_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('google_reconciled_at')
            ->orderBy('id')
            ->limit(min(5000, $limit * self::CANDIDATE_FACTOR))
            ->get();

        $nowTs = now()->getTimestamp();

        return $candidates->filter(function (LeadChatConversation $conversation) use ($nowTs, &$stats) {
            $state = Cache::get($this->backoffKey($conversation->id));
            if (is_array($state) && ($state['next_at'] ?? 0) > $nowTs) {
                $stats['backoff_skipped']++;

                return false;
            }

            return true;
        })->take($limit)->values();
    }

    /**
     * @return array{status: string, imported: int} status ok|partial|failed
     */
    private function reconcile(GoogleChatClient $client, GoogleChatInboundService $inbound, LeadChatConversation $conversation, float $deadline): array
    {
        $imported = 0;
        $skipped = 0;
        $errors = 0;
        try {
            $page = null;
            $pages = 0;
            do {
                $result = $client->listThreadMessages($conversation->google_space_name, $conversation->google_thread_name, $page);
                foreach ($result['messages'] ?? [] as $message) {
                    if (microtime(true) >= $deadline) {
                        // Out of budget: stop here; the conversation is revisited next run (partial).
                        $skipped++;
                        break 2;
                    }
                    if (data_get($message, 'thread.name') !== $conversation->google_thread_name || empty($message['name'])) {
                        continue;
                    }
                    try {
                        $outcome = $inbound->withMessageLock($message['name'], fn () => $inbound->ingest($message));
                        if ($outcome->status === $outcome::IMPORTED) {
                            $imported++;
                        } elseif ($this->option('lead') !== null && !$outcome->delivered()) {
                            $this->line($outcome->label());
                            if ($outcome->isTransient()) {
                                $skipped++;
                            }
                        }
                    } catch (LockTimeoutException $e) {
                        // Another worker owns this message; keep going with later replies in the thread.
                        $skipped++;
                    } catch (\Throwable $e) {
                        $errors++;
                        Log::warning('google_chat.reconcile.message_failed', [
                            'conversation_id' => $conversation->id,
                            'exception' => get_class($e),
                        ]);
                        if ($errors >= self::MAX_MESSAGE_ERRORS) {
                            return ['status' => 'failed', 'imported' => $imported];
                        }
                    }
                }
                $page = $result['nextPageToken'] ?? null;
                $pages++;
            } while ($page && $pages < self::MAX_PAGES_PER_THREAD && microtime(true) < $deadline);
            if ($page && $pages >= self::MAX_PAGES_PER_THREAD) {
                // Bounded API use for unusually long threads; Pub/Sub remains the primary path.
                Log::warning('google_chat.reconcile.page_cap_reached', ['conversation_id' => $conversation->id]);
                if ($this->option('lead') !== null) {
                    $this->warn('Page cap reached; targeted recovery is incomplete.');
                    $skipped++;
                }
                $page = null;
            }
        } catch (\Throwable $e) {
            Log::warning('Google thread reconciliation failed.', ['conversation_id' => $conversation->id, 'exception' => get_class($e)]);

            return ['status' => 'failed', 'imported' => $imported];
        }

        if ($errors > 0) {
            return ['status' => 'failed', 'imported' => $imported];
        }
        // Lock contention or an unfinished page walk: retry soon without recording success.
        if ($skipped > 0 || $page) {
            return ['status' => 'partial', 'imported' => $imported];
        }

        return ['status' => 'ok', 'imported' => $imported];
    }

    /**
     * Exponential backoff: 1, 2, 4 ... 60 minutes. A partial pass waits one minute.
     */
    private function backOff(string $conversationId, bool $partial): void
    {
        $key = $this->backoffKey($conversationId);
        $state = Cache::get($key);
        $failures = $partial ? 0 : (is_array($state) ? (int) ($state['failures'] ?? 0) : 0) + 1;
        $minutes = $partial ? 1 : min(self::BACKOFF_MAX_MINUTES, 2 ** min(6, $failures - 1));
        Cache::put($key, [
            'failures' => $failures,
            'next_at' => now()->addMinutes($minutes)->getTimestamp(),
        ], now()->addMinutes(self::BACKOFF_MAX_MINUTES * 2));
    }

    private function backoffKey(string $conversationId): string
    {
        return 'google-chat:reconcile:backoff:'.$conversationId;
    }
}
