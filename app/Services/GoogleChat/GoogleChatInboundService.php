<?php

namespace App\Services\GoogleChat;

use App\Models\GoogleChatIdentity;
use App\Models\LeadChatConversation;
use App\Models\LeadChatMessage;
use App\Models\User;
use App\Services\LeadChat\LeadChatNotificationService;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GoogleChatInboundService
{
    private const MESSAGE_NAME_PATTERN = '~^(spaces/[A-Za-z0-9_-]+)/messages/[A-Za-z0-9_.-]+$~D';

    /** Google error reasons/statuses that mean "slow down", whatever the HTTP code. */
    private const RATE_LIMIT_MARKERS = [
        'RESOURCE_EXHAUSTED', 'RATE_LIMIT_EXCEEDED', 'RATELIMITEXCEEDED',
        'USERRATELIMITEXCEEDED', 'QUOTAEXCEEDED', 'QUOTA_EXCEEDED',
    ];

    /** HTTP statuses that cannot succeed by retrying the same request. */
    private const PERMANENT_HTTP_STATUSES = [400, 405, 410, 413, 414, 422];

    private GoogleChatClient $client;
    private LeadChatNotificationService $notifications;

    /** Upper bound for reusing a member list inside one job / reconciliation run. */
    private const MEMBERSHIP_MEMO_SECONDS = 60;

    /** @var array<string, array{joined: array<int, string>, at: float, refreshed: bool}> */
    private array $memberships = [];

    public function __construct(
        GoogleChatClient $client,
        LeadChatNotificationService $notifications
    ) {
        $this->client = $client;
        $this->notifications = $notifications;
    }

    /**
     * Handle Google Workspace Events / PubSub message events.
     *
     * Supported: created, updated, deleted, batchCreated, batchUpdated, batchDeleted.
     *
     * Returns one outcome per message name. Transient Google/lock failures raise
     * GoogleChatRetryableException so the caller can retry; permanent Google
     * rejections are returned as ignored:rejected instead of being retried forever.
     *
     * No native return type: the job tolerates partial mocks that return nothing.
     *
     * @return array<int, GoogleChatIngestOutcome>
     */
    public function handle(
        string $eventType,
        array $eventData,
        ?string $eventTime = null,
        bool $trustedResource = false
    ) {
        $prefix = 'google.workspace.chat.message.v1.';
        $actions = [
            'created' => 'create',
            'updated' => 'update',
            'deleted' => 'delete',
            'batchCreated' => 'create',
            'batchUpdated' => 'update',
            'batchDeleted' => 'delete',
        ];
        $eventSuffix = str_starts_with($eventType, $prefix) ? substr($eventType, strlen($prefix)) : null;
        $action = $eventSuffix ? ($actions[$eventSuffix] ?? null) : null;

        $outcomes = [];
        foreach ($this->messageNames($eventData) as $name) {
            if (!$action) {
                $outcomes[] = GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_UNSUPPORTED_EVENT);
                continue;
            }
            $resource = $trustedResource ? self::messageResource($eventData, $name) : null;
            $outcomes[] = $this->handleOne($name, $action, $eventTime, $resource);
        }

        return $outcomes;
    }

    private function handleOne(string $name, string $action, ?string $eventTime, ?array $resource = null): GoogleChatIngestOutcome
    {
        /*
         * Only accept valid Google Chat message resource names.
         */
        if (!preg_match(self::MESSAGE_NAME_PATTERN, $name, $match)) {
            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_INVALID_NAME);
        }

        /*
         * Never ingest messages from a Space that has not explicitly
         * been approved in CRM configuration.
         */
        if (!in_array($match[1], config('services.google_chat.allowed_spaces', []), true)) {
            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_SPACE_NOT_ALLOWED);
        }

        /*
         * Prevent the PubSub worker and reconciliation worker from
         * processing the same Google message at the same time.
         */
        try {
            return $this->withMessageLock($name, function () use ($name, $action, $eventTime, $resource, $match) {
                if ($action === 'delete') {
                    return $this->deleted($name, $eventTime);
                }

                /*
                 * Once Google reports a message as deleted, do not
                 * resurrect it because of an older/stale event.
                 */
                if ($this->isTombstoned($name)) {
                    return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_TOMBSTONED);
                }

                /*
                 * A complete resource from an authenticated, matched subscription
                 * avoids the extra message GET. Name-only or partial events retain
                 * the existing canonical read. All ingestion checks still run.
                 */
                if ($resource && $this->completeResource($resource, $name, $match[1], $action)) {
                    return $this->ingest($resource);
                }

                try {
                    $google = $this->client->getMessage($name);
                } catch (RequestException $exception) {
                    [$kind, $detail] = $this->classifyGoogleError($exception);
                    /*
                     * not_found: deleted after the event was published, or not yet
                     * readable (eventual consistency). The job retries it during the
                     * grace window, then records it as ignored.
                     * permanent: malformed/unsupported request (400, 410 ...).
                     */
                    if ($kind === 'not_found' || $kind === 'permanent') {
                        Log::warning('google_chat.inbound.message_unavailable', [
                            'message' => $this->safeName($name),
                            'http_status' => $exception->response->status(),
                            'google_error' => $detail,
                        ]);

                        return GoogleChatIngestOutcome::ignored(
                            $name,
                            $kind === 'not_found'
                                ? GoogleChatIngestOutcome::REASON_NOT_FOUND
                                : GoogleChatIngestOutcome::REASON_REJECTED
                        );
                    }
                    throw $exception;
                }

                return $this->ingest($google);
            });
        } catch (LockTimeoutException $exception) {
            throw GoogleChatRetryableException::wrap($exception, 'message_lock_timeout');
        } catch (RequestException $exception) {
            // Rate limits, permission denials, auth, 5xx ... from getMessage or the membership lookup.
            [, $detail] = $this->classifyGoogleError($exception);

            throw GoogleChatRetryableException::wrap(
                $exception,
                'google_http_'.$exception->response->status().($detail ? ':'.$detail : '')
            );
        } catch (ConnectionException $exception) {
            throw GoogleChatRetryableException::wrap($exception, 'google_connection');
        }
    }

    /**
     * Classify a Google Chat API error by Google's error status/reason, not
     * only by HTTP code.
     *
     * - retry:     429, 5xx, 408, 409, 401, any rate/quota reason (Google also
     *              reports these as 403), and PERMISSION_DENIED (app/Space access
     *              can be restored; retries stay bounded by the job's attempt cap).
     * - not_found: 404 - deleted or not yet readable; retried in the grace window.
     * - permanent: invalid request parameters (400 INVALID_ARGUMENT /
     *              FAILED_PRECONDITION), 410 and other non-retryable 4xx.
     *
     * @return array{0: string, 1: string} [kind, short detail safe to log]
     */
    public function classifyGoogleError(RequestException $exception): array
    {
        $response = $exception->response;
        $status = $response->status();
        $error = (array) ($response->json('error') ?? []);
        $googleStatus = strtoupper((string) ($error['status'] ?? ''));
        $reasons = collect((array) ($error['details'] ?? []))
            ->merge((array) ($error['errors'] ?? []))
            ->map(fn ($item) => strtoupper((string) data_get($item, 'reason', '')))
            ->filter()
            ->values()
            ->all();
        $markers = array_filter(array_merge([$googleStatus], $reasons));
        $detail = strtolower(implode('/', array_slice(array_unique($markers), 0, 3)));

        if ($status === 429 || array_intersect($markers, self::RATE_LIMIT_MARKERS)) {
            return ['retry', $detail ?: 'rate_limited'];
        }
        if ($status === 404) {
            return ['not_found', $detail];
        }
        if ($status >= 500 || in_array($status, [401, 403, 408, 409], true)) {
            return ['retry', $detail];
        }
        if (in_array($status, self::PERMANENT_HTTP_STATUSES, true) || $status >= 400) {
            return ['permanent', $detail];
        }

        return ['retry', $detail];
    }

    /**
     * Run $callback while holding the per-message lock shared with reconciliation.
     *
     * @throws LockTimeoutException when another worker holds the lock for too long
     */
    public function withMessageLock(string $name, callable $callback)
    {
        return Cache::lock('google-chat:incoming:'.sha1($name), 180)->block(5, $callback);
    }

    /**
     * Import a Google Chat message into the CRM lead conversation.
     *
     * IMPORTANT:
     *
     * Google Chat parent messages and every reply in the same thread have
     * different message names but share the same thread.name.
     *
     * Therefore we map google_space_name + google_thread_name back to one
     * LeadChatConversation. This is what allows replies made by Operations in
     * Google Chat to appear inside the correct CRM lead chat.
     *
     * Already-imported, unchanged messages are recognised before the space
     * membership lookup so reconciliation does not call Google for them.
     */
    public function ingest(
        array $google
    ): GoogleChatIngestOutcome {
        $name = (string) ($google['name'] ?? '');

        /*
         * Validate message resource and extract Space.
         */
        if (!preg_match(self::MESSAGE_NAME_PATTERN, $name, $match)) {
            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_INVALID_NAME);
        }
        $space = $match[1];

        /*
         * Security boundary: only approved Google Spaces may feed CRM.
         */
        if (!in_array($space, config('services.google_chat.allowed_spaces', []), true)) {
            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_SPACE_NOT_ALLOWED);
        }

        /*
         * Google can return deleted resources during reconciliation.
         */
        if (!empty($google['deleteTime'])) {
            return $this->deleted($name, $google['deleteTime']);
        }

        /*
         * Never resurrect a message after deletion.
         */
        if ($this->isTombstoned($name)) {
            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_TOMBSTONED);
        }

        /*
         * CRM outbound messages use deterministic Google client IDs:
         *
         * client-{lead_chat_message_uuid}
         *
         * If Google later sends that same CRM-originated message back through
         * PubSub/reconciliation, ignore it. Otherwise CRM would display its
         * own outbound message twice.
         */
        $clientId = (string) ($google['clientAssignedMessageId'] ?? basename($name));
        if (str_starts_with($clientId, 'client-')) {
            $crmMessageId = substr($clientId, 7);
            if (
                $crmMessageId !== ''
                && LeadChatMessage::query()->whereKey($crmMessageId)->where('source', 'crm')->exists()
            ) {
                return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_CRM_ECHO);
            }
        }

        /*
         * A thread is mandatory. Every human reply in the CRM-created Google
         * thread carries the same thread.name and therefore maps back to the same lead.
         */
        $threadName = trim((string) data_get($google, 'thread.name', ''));
        if ($threadName === '') {
            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_NO_THREAD);
        }

        /*
         * We import human messages only, so Google system/bot resources are
         * never inserted as Operations chat messages.
         */
        if (data_get($google, 'sender.type') !== 'HUMAN') {
            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_NOT_HUMAN);
        }

        /*
         * Find the exact CRM conversation associated with this Google Space +
         * Google thread. Do not guess which Lead owns an unknown thread.
         */
        $conversation = LeadChatConversation::query()
            ->where('google_space_name', $space)
            ->where('google_thread_name', $threadName)
            ->first();
        if (!$conversation) {
            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_UNMAPPED_THREAD);
        }

        /*
         * Canonical Google identity, e.g. users/123456789...
         */
        $canonicalSender = trim((string) data_get($google, 'sender.name', ''));
        if ($canonicalSender === '') {
            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_NO_SENDER);
        }

        $version = GoogleChatTime::parse($google['lastUpdateTime'] ?? $google['createTime'] ?? now());

        /*
         * Idempotency pre-check (repeated under lock in the transaction below).
         * An unchanged or older copy of a message we already hold needs no
         * membership lookup and no write.
         */
        $known = LeadChatMessage::query()->where('google_message_name', $name)->first();
        if ($known && $this->isStale($known, $version)) {
            return new GoogleChatIngestOutcome(GoogleChatIngestOutcome::DUPLICATE, $name);
        }

        /*
         * Confirm that the sender is currently a joined member of the
         * configured Google Space. Part of the existing identity/security flow.
         */
        if (!$this->senderIsJoined($space, $canonicalSender)) {
            Log::info('google_chat.inbound.sender_not_member', ['message' => $this->safeName($name)]);

            return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_SENDER_NOT_MEMBER);
        }

        /*
         * A verified mapping gives the Google sender its CRM User ID. Without
         * one we still store the message with sender_user_id NULL and keep
         * google_sender_name (existing behaviour).
         */
        $identity = GoogleChatIdentity::query()
            ->where('google_user_name', $canonicalSender)
            ->whereNotNull('verified_at')
            ->first();

        $sender = trim((string) data_get($google, 'sender.displayName', ''));
        if ($sender === '' && $identity?->user_id) {
            // The Chat API can omit displayName. A verified CRM mapping is a
            // reliable fallback, including when the integration user replies manually.
            $sender = trim((string) User::whereKey($identity->user_id)->value('name'));
        }
        if ($sender === '') {
            $sender = $canonicalSender;
        }

        $created = GoogleChatTime::parse($google['createTime'] ?? now());

        /*
         * Process message atomically.
         */
        return DB::transaction(function () use ($conversation, $google, $name, $identity, $sender, $created, $version) {
            /*
             * Serialize updates for this lead conversation. Continue with the
             * locked row: the copy read before the lock may hold an older
             * last_message_at written by a concurrent ingest.
             */
            $conversation = LeadChatConversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            /*
             * Check tombstone again inside transaction to avoid a race
             * where deletion arrives while this message is being fetched.
             */
            if ($this->isTombstoned($name)) {
                return GoogleChatIngestOutcome::ignored($name, GoogleChatIngestOutcome::REASON_TOMBSTONED);
            }

            /*
             * Each Google reply has its own unique message resource name. This
             * gives idempotency between PubSub, reconciliation and duplicate
             * Workspace Events.
             */
            $existing = LeadChatMessage::query()
                ->where('google_message_name', $name)
                ->lockForUpdate()
                ->first();

            /*
             * Never overwrite a CRM-originated message, a deleted Google
             * message, or a same/newer Google version.
             */
            if ($existing && $this->isStale($existing, $version)) {
                return new GoogleChatIngestOutcome(GoogleChatIngestOutcome::DUPLICATE, $name);
            }

            $body = trim((string) ($google['text'] ?? $google['argumentText'] ?? ''));
            if ($body === '') {
                $body = '[Google Chat message]';
            }

            $attributes = [
                'body' => $body,
                'google_sender_name' => $sender,
                'google_update_time' => $version,
                'google_event_version' => $version->copy()->utc()->format('Y-m-d\TH:i:s.u\Z'),
            ];

            /*
             * Google message already exists: treat it as an edit/update.
             */
            if ($existing) {
                LeadChatMessage::withoutEvents(function () use ($existing, $attributes, $version) {
                    $existing->update($attributes + ['edited_at' => $version]);
                });

                return new GoogleChatIngestOutcome(GoogleChatIngestOutcome::UPDATED, $name);
            }

            // Link replies to the original CRM connection task,
            // only when the template message belongs to this conversation.
            $rootTaskMessage = $conversation->google_template_message_id
                ? LeadChatMessage::query()
                    ->whereKey($conversation->google_template_message_id)
                    ->where('conversation_id', $conversation->id)
                    ->where('message_type', LeadChatMessage::TYPE_TASK)
                    ->first()
                : null;

            /*
             * New Google Chat message/reply. Every reply in the matching Google
             * thread becomes an independent LeadChatMessage under the SAME CRM conversation.
             */
            $message = LeadChatMessage::withoutEvents(function () use ($attributes, $conversation, $identity, $name, $created, $rootTaskMessage) {
                return LeadChatMessage::create($attributes + [
                    'id' => (string) Str::uuid(),
                    'conversation_id' => $conversation->id,
                    'lead_id' => $conversation->lead_id,
                    'sender_user_id' => $identity?->user_id,
                    'source' => 'google_chat',
                    'message_type' => LeadChatMessage::TYPE_TEXT,
                    'google_message_name' => $name,
                    'google_create_time' => $created,
                    'google_sync_status' => 'not_required',
                    'reply_to_message_id' => $rootTaskMessage?->id,
                    'task_id' => $rootTaskMessage?->task_id,
                ]);
            });

            /*
             * Keep conversation activity timestamp accurate. Do not move
             * last_message_at backwards if reconciliation imports an older reply.
             */
            $lastMessageAt = $conversation->last_message_at;
            $conversation->update([
                'google_synced_at' => now(),
                'last_message_at' => $lastMessageAt && $lastMessageAt->gt($created) ? $lastMessageAt : $created,
            ]);

            /*
             * Preserve the existing CRM notification flow. Runs only for a
             * newly inserted message, so duplicates never notify twice.
             */
            $this->notifications->notifyGoogleMessage($conversation->lead, $conversation, $message, $sender);

            Log::info('google_chat.inbound.imported', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
            ]);

            return new GoogleChatIngestOutcome(GoogleChatIngestOutcome::IMPORTED, $name);
        });
    }

    /**
     * True when the stored copy must not be overwritten by $version:
     * CRM-originated, deleted, or already at the same/newer Google version.
     */
    private function isStale(LeadChatMessage $existing, Carbon $version): bool
    {
        if ($existing->source === 'crm' || $existing->deleted_at) {
            return true;
        }
        $existingVersion = $existing->google_event_version
            ? GoogleChatTime::parse($existing->google_event_version)
            : $existing->google_update_time;

        return $existingVersion && $existingVersion->gte($version);
    }

    /**
     * Space membership check for a message that is new or changed.
     *
     * Security: membership is NOT shared across requests or workers, so a
     * user removed from the Space is re-checked against Google by the next
     * job. The member list is reused only inside this service instance
     * (one queue job or one reconciliation run) for at most
     * MEMBERSHIP_MEMO_SECONDS. A miss on a reused list is re-fetched once, so
     * a member who has just joined is not rejected.
     *
     * Unchanged messages never reach this method (idempotency pre-check),
     * which is where the API saving comes from.
     */
    private function senderIsJoined(string $space, string $sender): bool
    {
        $memo = $this->memberships[$space] ?? null;
        if ($memo && microtime(true) - $memo['at'] <= self::MEMBERSHIP_MEMO_SECONDS) {
            if (in_array($sender, $memo['joined'], true)) {
                return true;
            }
            if ($memo['refreshed']) {
                return false;
            }
        }

        $joined = $this->fetchJoinedMembers($space);
        $this->memberships[$space] = [
            'joined' => $joined,
            'at' => microtime(true),
            // A list fetched because of a miss is not re-fetched again for the same space.
            'refreshed' => $memo !== null,
        ];

        return in_array($sender, $joined, true);
    }

    /**
     * @return array<int, string> canonical member names in JOINED state
     */
    private function fetchJoinedMembers(string $space): array
    {
        return collect($this->client->listSpaceMembers($space))
            ->filter(fn ($membership) => ($membership['state'] ?? '') === 'JOINED')
            ->map(fn ($membership) => data_get($membership, 'member.name'))
            ->filter(fn ($memberName) => is_string($memberName) && $memberName !== '')
            ->values()
            ->all();
    }

    private function isTombstoned(string $name): bool
    {
        return DB::table('google_chat_tombstones')->where('message_name', $name)->exists();
    }

    /**
     * Mark a Google message deleted.
     *
     * Tombstones prevent stale PubSub/reconciliation data from
     * recreating a deleted Google message.
     */
    private function deleted(
        string $name,
        ?string $eventTime
    ): GoogleChatIngestOutcome {
        /*
         * Reconciliation lists deleted messages on every run (showDeleted).
         * Skip the write when the tombstone and the CRM copy are already settled.
         */
        if (
            $this->isTombstoned($name)
            && !LeadChatMessage::query()
                ->where('google_message_name', $name)
                ->where('source', 'google_chat')
                ->whereNull('deleted_at')
                ->exists()
        ) {
            return new GoogleChatIngestOutcome(GoogleChatIngestOutcome::DUPLICATE, $name);
        }

        DB::transaction(function () use ($name, $eventTime) {
            $deletedAt = GoogleChatTime::parse($eventTime ?? now());

            DB::table('google_chat_tombstones')->insertOrIgnore([
                'message_name' => $name,
                'deleted_at' => $deletedAt,
            ]);

            LeadChatMessage::query()
                ->where('google_message_name', $name)
                ->where('source', 'google_chat')
                ->update([
                    'body' => null,
                    'deleted_at' => $deletedAt,
                    'google_update_time' => now(),
                ]);
        });

        return new GoogleChatIngestOutcome(GoogleChatIngestOutcome::DELETED, $name);
    }

    /**
     * Message resource names are logged hashed: they identify a Space.
     */
    private function safeName(string $name): string
    {
        return substr(sha1($name), 0, 12);
    }

    /**
     * Select the exact message resource without losing batch position or fields.
     */
    public static function messageResource(array $data, string $name): array
    {
        $resources = [$data['message'] ?? null];
        foreach ((array) ($data['messages'] ?? []) as $item) {
            $resources[] = is_array($item) ? ($item['message'] ?? $item) : null;
        }
        foreach ($resources as $resource) {
            if (is_array($resource) && ($resource['name'] ?? null) === $name) {
                return $resource;
            }
        }

        return ['name' => $name];
    }

    private function completeResource(array $resource, string $name, string $space, string $action): bool
    {
        if (($resource['name'] ?? null) !== $name
            || !is_string(data_get($resource, 'thread.name'))
            || !str_starts_with(data_get($resource, 'thread.name'), $space.'/threads/')
            || data_get($resource, 'sender.type') !== 'HUMAN'
            || !is_string(data_get($resource, 'sender.name'))
            || !str_starts_with(data_get($resource, 'sender.name'), 'users/')
            // CRM outbound echoes may require the canonical client-assigned ID.
            || data_get($resource, 'sender.name') === config('services.google_chat.integration_user')
            || (isset($resource['space']['name']) && $resource['space']['name'] !== $space)
            || (!is_string($resource['text'] ?? null) && !is_string($resource['argumentText'] ?? null))) {
            return false;
        }

        // A partial update must not replace text with stale data or a guessed timestamp.
        $times = [$resource['createTime'] ?? null];
        if ($action === 'update' || array_key_exists('lastUpdateTime', $resource)) {
            $times[] = $resource['lastUpdateTime'] ?? null;
        }
        foreach ($times as $time) {
            if (!is_string($time)
                || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $time)) {
                return false;
            }
            try {
                GoogleChatTime::parse($time);
            } catch (\Throwable $e) {
                return false;
            }
        }

        return true;
    }

    /**
     * Extract Google message resource names from both single and
     * batch Workspace Event payload formats.
     *
     * @return array<int, string>
     */
    public function messageNames(
        array $data
    ): array {
        $names = [data_get($data, 'message.name')];

        foreach ($data['messages'] ?? [] as $item) {
            $name = data_get($item, 'message.name') ?: data_get($item, 'name');
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique(array_filter(
            $names,
            static fn ($name) => is_string($name) && $name !== ''
        )));
    }
}
