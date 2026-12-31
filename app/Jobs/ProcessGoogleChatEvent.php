<?php

namespace App\Jobs;

use App\Models\GoogleChatEvent;
use App\Services\GoogleChat\{GoogleChatIngestOutcome, GoogleChatInboundService, GoogleChatRetryableException};
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};
use Illuminate\Support\Facades\{Bus, Cache, Log};

/**
 * Processes one durable Google Chat inbox event.
 *
 * Final statuses:
 * - processed: every message was imported, updated, deleted or was already present
 * - ignored:   at least one message was deliberately not imported (reason in last_error)
 * - rejected:  Google permanently refused a message (no further retries)
 * - failed:    retryable failure; queue backoff and google-chat:retry-pending retry it
 * - dead:      retry budget exhausted; left for investigation, never retried again
 */
class ProcessGoogleChatEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const STATUS_PROCESSED = 'processed';
    public const STATUS_IGNORED = 'ignored';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_FAILED = 'failed';
    public const STATUS_DEAD = 'dead';

    /** Total attempts across queue retries and retry-pending redispatches. */
    public const MAX_ATTEMPTS = 20;

    /** How long an unmapped thread / unknown sender is retried before it is accepted as ignored. */
    public const TRANSIENT_GRACE_MINUTES = 10;

    public int $tries = 5;
    public int $timeout = 120;

    public function __construct(public string $eventId)
    {
        $this->onConnection(config('services.google_chat.queue_connection', 'google_chat'));
        $this->onQueue(config('services.google_chat.queue', 'google-chat'));
    }

    public static function enqueue(string $id): void
    {
        try {
            $job = new self($id);
            if (config('queue.connections.'.$job->connection.'.driver') === 'sync') {
                throw new \RuntimeException('Google Chat requires an asynchronous queue connection.');
            }
            Bus::dispatch($job);
        } catch (\Throwable $e) {
            Log::warning('Google Chat inbox dispatch deferred.', ['event_id' => $id, 'exception' => get_class($e)]);
        }
    }

    public function backoff(): array
    {
        return [10, 30, 60, 120, 300];
    }

    public function handle(GoogleChatInboundService $inbound): void
    {
        if (!config('services.google_chat.enabled')) {
            return;
        }
        Cache::lock('google-chat:event:'.$this->eventId, 180)->block(5, function () use ($inbound) {
            $event = GoogleChatEvent::findOrFail($this->eventId);
            if (in_array($event->status, [self::STATUS_PROCESSED, self::STATUS_IGNORED, self::STATUS_REJECTED, self::STATUS_DEAD], true)) {
                return;
            }
            if ($event->attempts >= self::MAX_ATTEMPTS) {
                $event->update(['status' => self::STATUS_DEAD]);
                Log::error('google_chat.event.dead', ['event_id' => $event->id, 'attempts' => $event->attempts, 'last_error' => $event->last_error]);

                return;
            }
            $event->update(['status' => 'processing', 'attempted_at' => now(), 'attempts' => $event->attempts + 1]);

            // Reasons recorded by earlier attempts for messages already counted in processed_count.
            $notes = $this->previousNotes($event->last_error);
            try {
                $names = $inbound->messageNames($event->payload);
                foreach (array_slice($names, $event->processed_count) as $name) {
                    // Old inbox entries and name-only events keep the canonical GET path.
                    if (($event->payload['_crm_trusted_resource'] ?? false) === true) {
                        $resource = GoogleChatInboundService::messageResource($event->payload, $name);
                        $outcomes = $inbound->handle($event->event_type, ['message' => $resource],
                            $event->event_time?->toIso8601String(), true);
                    } else {
                        $outcomes = $inbound->handle($event->event_type, ['message' => ['name' => $name]], $event->event_time?->toIso8601String());
                    }
                    foreach (is_array($outcomes) ? $outcomes : [] as $outcome) {
                        if (!$outcome instanceof GoogleChatIngestOutcome || $outcome->delivered()) {
                            continue;
                        }
                        if ($outcome->isTransient() && $this->withinGrace($event)) {
                            // Thread mapping or membership may not be visible yet: retry this message.
                            throw new GoogleChatRetryableException($outcome->label());
                        }
                        $notes[] = $outcome->label();
                    }
                    $event->update([
                        'processed_count' => $event->processed_count + 1,
                        'last_error' => $notes ? $this->summarise($notes) : null,
                    ]);
                }
            } catch (\Throwable $e) {
                $error = $e instanceof GoogleChatRetryableException ? 'retryable:'.$e->getMessage() : get_class($e);
                // Keep notes for batch messages already counted in processed_count; the error goes last.
                $event->update([
                    'status' => self::STATUS_FAILED,
                    'last_error' => $notes ? $this->summarise($notes).','.$error : $error,
                ]);
                Log::warning('google_chat.event.failed', [
                    'event_id' => $event->id,
                    'attempt' => $event->attempts,
                    'processed_count' => $event->processed_count,
                    'error' => $error,
                ]);
                throw $e;
            }

            $status = self::STATUS_PROCESSED;
            if ($notes) {
                $status = collect($notes)->every(fn ($note) => $note === GoogleChatIngestOutcome::IGNORED.':'.GoogleChatIngestOutcome::REASON_REJECTED)
                    ? self::STATUS_REJECTED
                    : self::STATUS_IGNORED;
            }
            $event->update(['status' => $status, 'processed_at' => now(), 'last_error' => $notes ? $this->summarise($notes) : null]);
            if ($notes) {
                // Successful imports are already logged per message; only explain non-imports here.
                Log::info('google_chat.event.completed', ['event_id' => $event->id, 'status' => $status, 'notes' => $notes]);
            }
        });
    }

    private function withinGrace(GoogleChatEvent $event): bool
    {
        $receivedAt = $event->created_at ?? now();

        return $receivedAt->gt(now()->subMinutes(self::TRANSIENT_GRACE_MINUTES));
    }

    /**
     * @return array<int, string>
     */
    private function previousNotes(?string $lastError): array
    {
        if (!$lastError) {
            return [];
        }
        // Only outcome notes ("ignored:<reason>") carry over; exception class names do not.
        $prefix = GoogleChatIngestOutcome::IGNORED.':';

        return array_values(array_filter(
            explode(',', $lastError),
            fn ($note) => str_starts_with($note, $prefix)
        ));
    }

    private function summarise(array $notes): string
    {
        return implode(',', array_slice(array_values(array_unique($notes)), 0, 20));
    }
}
