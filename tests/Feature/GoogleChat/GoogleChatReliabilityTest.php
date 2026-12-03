<?php

namespace Tests\Feature\GoogleChat;

use App\Jobs\ProcessGoogleChatEvent;
use App\Models\{GoogleChatEvent, LeadChatConversation, LeadChatMessage, LeadChatNotification, User, UserType};
use App\Services\GoogleChat\{GoogleChatClient, GoogleChatInboundService, GoogleChatIngestOutcome, GoogleChatRetryableException};
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\{RequestException, Response};
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Support\Str;
use Mockery\MockInterface;

/**
 * Regression coverage for Google Chat reply synchronisation reliability.
 * Runs on the isolated in-memory database from GoogleChatTestCase.
 */
class GoogleChatReliabilityTest extends GoogleChatTestCase
{
    private const SPACE = 'spaces/one';

    private array $roles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->harden();
        config(['services.google_chat.allowed_spaces' => [self::SPACE]]);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function user(string $role, string $name = 'User'): User
    {
        if (!isset($this->roles[$role])) {
            $this->roles[$role] = (string) Str::uuid();
            DB::table('user_types')->insert(['id' => $this->roles[$role], 'user_type' => $role]);
        }
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'user_type_id' => $this->roles[$role], 'status' => 1]);

        return User::findOrFail($id);
    }

    private function conversation(?string $representative = null, string $thread = 't'): LeadChatConversation
    {
        $lead = (string) Str::uuid();
        DB::table('leads')->insert(['id' => $lead, 'representative_user_id' => $representative]);

        return LeadChatConversation::create([
            'lead_id' => $lead,
            'google_space_name' => self::SPACE,
            'google_thread_name' => self::SPACE.'/threads/'.$thread,
            'google_connection_status' => 'ready',
        ]);
    }

    private function google(string $id, string $thread = 't', array $overrides = []): array
    {
        return array_merge([
            'name' => self::SPACE.'/messages/'.$id,
            'thread' => ['name' => self::SPACE.'/threads/'.$thread],
            'sender' => ['type' => 'HUMAN', 'name' => 'users/ops', 'displayName' => 'Ops Person'],
            'text' => 'Reply '.$id,
            'createTime' => '2026-11-30T10:00:00Z',
        ], $overrides);
    }

    /** @return MockInterface&GoogleChatClient */
    private function client(): MockInterface
    {
        $client = $this->mock(GoogleChatClient::class);
        $client->shouldReceive('enabled')->andReturn(true)->byDefault();

        return $client;
    }

    private function members(MockInterface $client): void
    {
        $client->shouldReceive('listSpaceMembers')->with(self::SPACE)->andReturn([
            ['state' => 'JOINED', 'member' => ['name' => 'users/ops', 'type' => 'HUMAN']],
        ])->byDefault();
    }

    private function event(array $names, string $type = 'google.workspace.chat.message.v1.batchCreated'): GoogleChatEvent
    {
        return GoogleChatEvent::create([
            'delivery_id' => (string) Str::uuid(),
            'event_type' => $type,
            'payload' => ['messages' => array_map(fn ($name) => ['name' => $name], $names)],
            'status' => 'pending',
        ]);
    }

    private function runJob(GoogleChatEvent $event): ?\Throwable
    {
        config(['services.google_chat.enabled' => true]);
        try {
            (new ProcessGoogleChatEvent($event->id))->handle(app(GoogleChatInboundService::class));
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    private function httpError(int $status, ?string $googleStatus = null, ?string $reason = null, bool $legacy = false): RequestException
    {
        $body = '';
        if ($googleStatus || $reason) {
            $error = ['code' => $status, 'message' => 'synthetic', 'status' => $googleStatus];
            if ($reason && $legacy) {
                $error['errors'] = [['reason' => $reason, 'domain' => 'usageLimits']];
            } elseif ($reason) {
                $error['details'] = [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => $reason]];
            }
            $body = json_encode(['error' => $error]);
        }

        return new RequestException(new Response(new Psr7Response($status, ['Content-Type' => 'application/json'], $body)));
    }

    // ------------------------------------------------------------------
    // 1. CRM -> CRM messaging and 10. Sales / Operations permissions
    // ------------------------------------------------------------------

    public function test_crm_to_crm_message_is_visible_to_operations_and_assigned_sales_only(): void
    {
        $sales = $this->user(UserType::SALES_EXECUTIVE, 'Sales');
        $otherSales = $this->user(UserType::SALES_EXECUTIVE, 'Other Sales');
        $ops = $this->user(UserType::OPERATIONS_EXECUTIVE, 'Ops');
        $conversation = $this->conversation($sales->id);

        $this->actingAs($sales)
            ->postJson(route('admin.lead-chat.store', $conversation->lead_id), ['message' => 'Need a pilot update'])
            ->assertSuccessful();

        $this->actingAs($ops)->getJson(route('admin.lead-chat.index', $conversation->lead_id))
            ->assertOk()
            ->assertJsonPath('messages.0.body', 'Need a pilot update')
            ->assertJsonPath('has_more', false);
        $this->actingAs($sales)->getJson(route('admin.lead-chat.index', $conversation->lead_id))->assertOk();
        $this->actingAs($otherSales)->getJson(route('admin.lead-chat.index', $conversation->lead_id))->assertForbidden();
        $this->actingAs($otherSales)
            ->postJson(route('admin.lead-chat.store', $conversation->lead_id), ['message' => 'x'])
            ->assertForbidden();
    }

    public function test_history_cursor_cannot_read_another_conversation(): void
    {
        $ops = $this->user(UserType::OPERATIONS_EXECUTIVE);
        $mine = $this->conversation();
        $other = $this->conversation(null, 'other');
        $foreign = LeadChatMessage::create(['conversation_id' => $other->id, 'lead_id' => $other->lead_id, 'body' => 'secret', 'source' => 'crm']);

        $this->actingAs($ops)
            ->getJson(route('admin.lead-chat.index', $mine->lead_id).'?before='.$foreign->id)
            ->assertNotFound();
        $this->actingAs($ops)
            ->getJson(route('admin.lead-chat.index', $mine->lead_id).'?before=not-a-uuid')
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // 3. Google -> CRM, 4. multiple replies in one thread
    // ------------------------------------------------------------------

    public function test_multiple_replies_in_one_thread_are_all_imported_and_event_is_processed(): void
    {
        $conversation = $this->conversation();
        $client = $this->client();
        $this->members($client);
        foreach (['a', 'b', 'c'] as $id) {
            $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/'.$id)->andReturn($this->google($id));
        }
        $this->mock(\App\Services\LeadChat\LeadChatNotificationService::class)->shouldReceive('notifyGoogleMessage')->times(3);

        $event = $this->event([self::SPACE.'/messages/a', self::SPACE.'/messages/b', self::SPACE.'/messages/c']);
        $this->assertNull($this->runJob($event));

        $event->refresh();
        $this->assertSame(ProcessGoogleChatEvent::STATUS_PROCESSED, $event->status);
        $this->assertSame(3, $event->processed_count);
        $this->assertNull($event->last_error);
        $this->assertSame(3, LeadChatMessage::where('conversation_id', $conversation->id)->where('source', 'google_chat')->count());
    }

    // ------------------------------------------------------------------
    // 5. Duplicate webhook events and 11. notification deduplication
    // ------------------------------------------------------------------

    public function test_duplicate_deliveries_and_reconciliation_create_one_message_and_one_notification(): void
    {
        $sales = $this->user(UserType::SALES_EXECUTIVE, 'Sales');
        $conversation = $this->conversation($sales->id);
        $client = $this->client();
        // Only the first import needs a membership lookup; repeats are recognised first.
        $client->shouldReceive('listSpaceMembers')->once()->andReturn([
            ['state' => 'JOINED', 'member' => ['name' => 'users/ops', 'type' => 'HUMAN']],
        ]);
        $client->shouldReceive('getMessage')->andReturn($this->google('a'));
        $client->shouldReceive('listThreadMessages')->andReturn(['messages' => [$this->google('a')]]);

        $first = $this->event([self::SPACE.'/messages/a']);
        $second = $this->event([self::SPACE.'/messages/a'], 'google.workspace.chat.message.v1.created');
        $this->assertNull($this->runJob($first));
        $this->assertNull($this->runJob($second));
        $this->assertNull($this->runJob($first));
        $this->artisan('google-chat:reconcile')->assertExitCode(0);
        $this->artisan('google-chat:reconcile')->assertExitCode(0);

        $this->assertSame(1, LeadChatMessage::where('google_message_name', self::SPACE.'/messages/a')->count());
        $this->assertSame(1, LeadChatNotification::where('user_id', $sales->id)->count());
        $this->assertSame('processed', $first->fresh()->status);
        $this->assertSame('processed', $second->fresh()->status);
        $this->assertNotNull($conversation->fresh()->google_reconciled_at);
    }

    // ------------------------------------------------------------------
    // 6. Temporary mapping / API failures and permanent rejections
    // ------------------------------------------------------------------

    public function test_temporary_google_error_is_retryable_and_recovers(): void
    {
        $this->conversation();
        $client = $this->client();
        $this->members($client);
        $client->shouldReceive('getMessage')->once()->andThrow($this->httpError(503));
        $client->shouldReceive('getMessage')->once()->andReturn($this->google('a'));

        $event = $this->event([self::SPACE.'/messages/a']);
        $error = $this->runJob($event);
        $this->assertInstanceOf(GoogleChatRetryableException::class, $error);
        $this->assertSame('failed', $event->fresh()->status);
        $this->assertSame('retryable:google_http_503', $event->fresh()->last_error);
        $this->assertSame(0, LeadChatMessage::count());

        $this->assertNull($this->runJob($event));
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(1, LeadChatMessage::count());
    }

    public function test_unmapped_thread_is_retried_during_grace_then_recorded_as_ignored(): void
    {
        $client = $this->client();
        $this->members($client);
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/a')->andReturn($this->google('a', 'not-yet-mapped'));

        $event = $this->event([self::SPACE.'/messages/a']);
        $this->assertInstanceOf(GoogleChatRetryableException::class, $this->runJob($event));
        $this->assertSame('retryable:ignored:unmapped_thread', $event->fresh()->last_error);

        // Mapping committed meanwhile: the retry imports the reply.
        $conversation = $this->conversation(null, 'not-yet-mapped');
        $this->assertNull($this->runJob($event));
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(1, LeadChatMessage::where('conversation_id', $conversation->id)->count());

        // A thread that never maps is accepted as ignored after the grace period, not "processed".
        $late = $this->event([self::SPACE.'/messages/z']);
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/z')->andReturn($this->google('z', 'unknown'));
        GoogleChatEvent::whereKey($late->id)->update(['created_at' => now()->subMinutes(ProcessGoogleChatEvent::TRANSIENT_GRACE_MINUTES + 1)]);
        $this->assertNull($this->runJob($late));
        $this->assertSame('ignored', $late->fresh()->status);
        $this->assertSame('ignored:unmapped_thread', $late->fresh()->last_error);
    }

    public function test_google_error_classification_uses_google_reason_not_only_http_code(): void
    {
        $this->client();
        $inbound = app(GoogleChatInboundService::class);
        $kind = fn (RequestException $e) => $inbound->classifyGoogleError($e)[0];

        $this->assertSame('retry', $kind($this->httpError(429, 'RESOURCE_EXHAUSTED')));
        $this->assertSame('retry', $kind($this->httpError(403, 'PERMISSION_DENIED', 'RATE_LIMIT_EXCEEDED')));
        $this->assertSame('retry', $kind($this->httpError(403, null, 'userRateLimitExceeded', true)));
        $this->assertSame('retry', $kind($this->httpError(403, 'PERMISSION_DENIED')));
        $this->assertSame('retry', $kind($this->httpError(401, 'UNAUTHENTICATED')));
        $this->assertSame('retry', $kind($this->httpError(503)));
        $this->assertSame('retry', $kind($this->httpError(500, 'INTERNAL')));
        $this->assertSame('not_found', $kind($this->httpError(404, 'NOT_FOUND')));
        $this->assertSame('permanent', $kind($this->httpError(400, 'INVALID_ARGUMENT')));
        $this->assertSame('permanent', $kind($this->httpError(400, 'FAILED_PRECONDITION')));
        $this->assertSame('permanent', $kind($this->httpError(410)));
        $this->assertSame('rate_limit_exceeded', strtolower(explode('/', $inbound->classifyGoogleError(
            $this->httpError(403, null, 'RATE_LIMIT_EXCEEDED')
        )[1])[0]));
    }

    public function test_message_not_yet_available_is_retried_then_ignored_after_grace(): void
    {
        $this->conversation();
        $client = $this->client();
        $this->members($client);
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/a')->once()->andThrow($this->httpError(404, 'NOT_FOUND'));
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/a')->once()->andReturn($this->google('a'));

        $event = $this->event([self::SPACE.'/messages/a']);
        $this->assertInstanceOf(GoogleChatRetryableException::class, $this->runJob($event));
        $this->assertSame('retryable:ignored:not_found', $event->fresh()->last_error);
        $this->assertNull($this->runJob($event));
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(1, LeadChatMessage::count());

        // Permanently deleted: still 404 after the grace window -> recorded, no endless retry.
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/gone')->andThrow($this->httpError(404, 'NOT_FOUND'));
        $gone = $this->event([self::SPACE.'/messages/gone']);
        GoogleChatEvent::whereKey($gone->id)->update(['created_at' => now()->subMinutes(ProcessGoogleChatEvent::TRANSIENT_GRACE_MINUTES + 1)]);
        $this->assertNull($this->runJob($gone));
        $this->assertSame('ignored', $gone->fresh()->status);
        $this->assertSame('ignored:not_found', $gone->fresh()->last_error);
    }

    public function test_rate_limit_and_permission_denial_retry_until_the_attempt_cap(): void
    {
        $this->conversation();
        $client = $this->client();
        $this->members($client);
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/a')->once()
            ->andThrow($this->httpError(403, 'PERMISSION_DENIED', 'RATE_LIMIT_EXCEEDED'));
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/a')->once()->andReturn($this->google('a'));

        $limited = $this->event([self::SPACE.'/messages/a']);
        $this->assertInstanceOf(GoogleChatRetryableException::class, $this->runJob($limited));
        $this->assertStringStartsWith('retryable:google_http_403:', $limited->fresh()->last_error);
        $this->assertNull($this->runJob($limited));
        $this->assertSame('processed', $limited->fresh()->status);

        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/b')->andThrow($this->httpError(403, 'PERMISSION_DENIED'));
        $denied = $this->event([self::SPACE.'/messages/b']);
        GoogleChatEvent::whereKey($denied->id)->update(['attempts' => ProcessGoogleChatEvent::MAX_ATTEMPTS - 1]);
        $this->assertInstanceOf(GoogleChatRetryableException::class, $this->runJob($denied));
        $this->assertSame('failed', $denied->fresh()->status);
        $this->assertSame(ProcessGoogleChatEvent::MAX_ATTEMPTS, $denied->fresh()->attempts);
        $this->assertNull($this->runJob($denied));
        $this->assertSame('dead', $denied->fresh()->status);
        $this->assertNull($this->runJob($denied));
        $this->assertSame(ProcessGoogleChatEvent::MAX_ATTEMPTS, $denied->fresh()->attempts);
    }

    public function test_batch_retry_keeps_notes_of_messages_already_counted(): void
    {
        $this->conversation();
        $client = $this->client();
        $this->members($client);
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/a')->andReturn($this->google('a', 'unknown'));
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/b')->once()->andThrow($this->httpError(503));
        $client->shouldReceive('getMessage')->with(self::SPACE.'/messages/b')->once()->andReturn($this->google('b'));

        $event = $this->event([self::SPACE.'/messages/a', self::SPACE.'/messages/b']);
        GoogleChatEvent::whereKey($event->id)->update(['created_at' => now()->subMinutes(ProcessGoogleChatEvent::TRANSIENT_GRACE_MINUTES + 1)]);
        $this->assertInstanceOf(GoogleChatRetryableException::class, $this->runJob($event));
        $this->assertSame(1, $event->fresh()->processed_count);
        $this->assertSame('ignored:unmapped_thread,retryable:google_http_503', $event->fresh()->last_error);

        $this->assertNull($this->runJob($event));
        $this->assertSame(2, $event->fresh()->processed_count);
        $this->assertSame('ignored', $event->fresh()->status, 'The skipped first message must not be reported as processed.');
        $this->assertSame('ignored:unmapped_thread', $event->fresh()->last_error);
        $this->assertSame(1, LeadChatMessage::count());
    }

    public function test_removed_member_is_rechecked_by_the_next_job_not_served_from_cache(): void
    {
        $this->conversation();
        $client = $this->client();
        $client->shouldReceive('listSpaceMembers')->twice()->andReturn(
            [['state' => 'JOINED', 'member' => ['name' => 'users/ops']]],
            [] // removed from the Space before the next job runs
        );
        $this->mock(\App\Services\LeadChat\LeadChatNotificationService::class)->shouldReceive('notifyGoogleMessage')->once();

        $firstJob = app(GoogleChatInboundService::class);
        $this->assertSame(GoogleChatIngestOutcome::IMPORTED, $firstJob->ingest($this->google('a'))->status);

        $nextJob = app(GoogleChatInboundService::class);
        $outcome = $nextJob->ingest($this->google('b'));
        $this->assertSame(GoogleChatIngestOutcome::REASON_SENDER_NOT_MEMBER, $outcome->reason);
        $this->assertSame(1, LeadChatMessage::count());
        $this->assertNull(Cache::get('google-chat:members:'.sha1(self::SPACE)), 'No cross-request membership cache.');
    }

    public function test_membership_memo_expires_within_a_long_running_instance(): void
    {
        $this->conversation();
        $client = $this->client();
        $client->shouldReceive('listSpaceMembers')->twice()->andReturn(
            [['state' => 'JOINED', 'member' => ['name' => 'users/ops']]],
            []
        );
        $this->mock(\App\Services\LeadChat\LeadChatNotificationService::class)->shouldReceive('notifyGoogleMessage')->twice();
        $inbound = app(GoogleChatInboundService::class);

        // Two new replies inside one run share a single lookup.
        $this->assertSame(GoogleChatIngestOutcome::IMPORTED, $inbound->ingest($this->google('a'))->status);
        $this->assertSame(GoogleChatIngestOutcome::IMPORTED, $inbound->ingest($this->google('b'))->status);

        // Beyond the 60s memo window the instance re-checks Google.
        $memo = new \ReflectionProperty($inbound, 'memberships');
        $memo->setAccessible(true);
        $state = $memo->getValue($inbound);
        $state[self::SPACE]['at'] -= 61;
        $memo->setValue($inbound, $state);
        $this->assertSame(GoogleChatIngestOutcome::REASON_SENDER_NOT_MEMBER, $inbound->ingest($this->google('c'))->reason);
    }

    public function test_steady_state_reconcile_cost_is_bounded(): void
    {
        $client = $this->client();
        $threads = [];
        for ($c = 0; $c < 50; $c++) {
            $conversation = $this->conversation(null, sprintf('s%02d', $c));
            $messages = [];
            for ($m = 0; $m < 20; $m++) {
                $google = $this->google(sprintf('s%02dm%02d', $c, $m), sprintf('s%02d', $c));
                LeadChatMessage::create([
                    'conversation_id' => $conversation->id, 'lead_id' => $conversation->lead_id, 'body' => 'x',
                    'source' => 'google_chat', 'google_message_name' => $google['name'],
                    'google_event_version' => '2026-11-30T10:00:00.000000Z',
                ]);
                $messages[] = $google;
            }
            $threads[$conversation->google_thread_name] = $messages;
        }
        $listCalls = 0;
        $client->shouldReceive('listThreadMessages')->andReturnUsing(function ($space, $thread) use ($threads, &$listCalls) {
            $listCalls++;

            return ['messages' => $threads[$thread]];
        });
        $client->shouldReceive('listSpaceMembers')->never();

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $started = microtime(true);
        $this->artisan('google-chat:reconcile', ['--limit' => 50])->assertExitCode(0);
        $elapsed = microtime(true) - $started;

        // One Google list call per thread, no membership calls, no writes beyond the 50 timestamps.
        $this->assertSame(50, $listCalls);
        $this->assertLessThanOrEqual(50 * 20 * 3 + 50 * 2 + 5, $queries);
        $this->assertSame(1000, LeadChatMessage::count());
        fwrite(STDERR, sprintf(
            "\n[steady-state reconcile] driver=%s threads=50 messages=1000 google_list_calls=%d membership_calls=0 queries=%d elapsed=%.2fs\n",
            DB::connection()->getDriverName(), $listCalls, $queries, $elapsed
        ));
    }

    public function test_reconcile_stops_at_its_time_budget(): void
    {
        $conversation = $this->conversation();
        $client = $this->client();
        $this->members($client);
        $client->shouldReceive('listThreadMessages')->once()->andReturnUsing(function () {
            usleep(5_200_000); // a slow Google page consumes the whole 5s minimum budget

            return ['messages' => [$this->google('a'), $this->google('b')]];
        });

        $started = microtime(true);
        $this->artisan('google-chat:reconcile', ['--max-seconds' => 5])->assertExitCode(0);
        $this->assertLessThan(8, microtime(true) - $started);
        $this->assertSame(0, LeadChatMessage::count());
        $this->assertNull($conversation->fresh()->google_reconciled_at, 'An unfinished pass is not recorded as reconciled.');
    }

    public function test_permanent_rejection_is_not_retried_and_attempts_are_bounded(): void
    {
        $this->conversation();
        $client = $this->client();
        $client->shouldReceive('getMessage')->once()->andThrow($this->httpError(400, 'INVALID_ARGUMENT'));

        $event = $this->event([self::SPACE.'/messages/a']);
        $this->assertNull($this->runJob($event));
        $this->assertSame('rejected', $event->fresh()->status);
        $this->assertNull($this->runJob($event)); // terminal: no second Google call

        $stuck = $this->event([self::SPACE.'/messages/b']);
        GoogleChatEvent::whereKey($stuck->id)->update(['status' => 'failed', 'attempts' => ProcessGoogleChatEvent::MAX_ATTEMPTS]);
        $this->assertNull($this->runJob($stuck));
        $this->assertSame('dead', $stuck->fresh()->status);

        $this->artisan('google-chat:retry-pending')->assertExitCode(0);
        $this->assertSame('rejected', $event->fresh()->status);
        $this->assertSame('dead', $stuck->fresh()->status);
    }

    // ------------------------------------------------------------------
    // 7. Reconciliation fairness with more than 50 conversations
    // ------------------------------------------------------------------

    public function test_failing_conversations_do_not_starve_healthy_ones(): void
    {
        $client = $this->client();
        $this->members($client);
        $broken = [];
        $healthy = [];
        for ($i = 0; $i < 80; $i++) {
            $conversation = $this->conversation(null, sprintf('th%03d', $i));
            // More broken conversations than slots, created first so they sort ahead of the healthy ones.
            if ($i < 60) {
                $broken[] = $conversation->id;
            } else {
                $healthy[] = $conversation->id;
            }
        }
        $brokenThreads = LeadChatConversation::whereIn('id', $broken)->pluck('google_thread_name')->all();
        $outage = true;
        $client->shouldReceive('listThreadMessages')->andReturnUsing(function ($space, $thread) use ($brokenThreads, &$outage) {
            if ($outage && in_array($thread, $brokenThreads, true)) {
                throw new RequestException(new Response(new Psr7Response(500)));
            }

            return ['messages' => [$this->google('m'.substr($thread, -3), substr($thread, strlen(self::SPACE.'/threads/')))]];
        });

        // Previously the failing conversations kept the first slots forever. Two runs now cover every healthy one.
        $this->artisan('google-chat:reconcile', ['--limit' => 50])->assertExitCode(1);
        $this->artisan('google-chat:reconcile', ['--limit' => 50]);

        $this->assertSame(count($healthy), LeadChatConversation::whereIn('id', $healthy)->whereNotNull('google_reconciled_at')->count());
        $this->assertSame(0, LeadChatConversation::whereIn('id', $broken)->whereNotNull('google_reconciled_at')->count());
        $this->assertSame(count($healthy), LeadChatMessage::where('source', 'google_chat')->count());
        $reconciledAt = LeadChatConversation::whereIn('id', $healthy)->pluck('google_reconciled_at', 'id');

        // Google recovers: broken conversations are retried after their backoff and recover their replies.
        $outage = false;
        $this->travel(2)->minutes();
        $this->artisan('google-chat:reconcile', ['--limit' => 50])->assertExitCode(0);
        $this->travel(2)->minutes();
        $this->artisan('google-chat:reconcile', ['--limit' => 50])->assertExitCode(0);
        $this->assertSame(count($broken), LeadChatConversation::whereIn('id', $broken)->whereNotNull('google_reconciled_at')->count());
        $this->assertSame(80, LeadChatMessage::where('source', 'google_chat')->count());
        // Successful timestamps were never cleared by later runs.
        foreach ($reconciledAt as $id => $at) {
            $this->assertNotNull(LeadChatConversation::find($id)->google_reconciled_at);
        }
    }

    // ------------------------------------------------------------------
    // 8. Lock timeout recovery
    // ------------------------------------------------------------------

    public function test_lock_timeout_skips_one_message_without_blocking_later_replies(): void
    {
        $conversation = $this->conversation();
        $client = $this->client();
        $this->members($client);
        $client->shouldReceive('listThreadMessages')->andReturn(['messages' => [$this->google('a'), $this->google('b')]]);

        $held = Cache::lock('google-chat:incoming:'.sha1(self::SPACE.'/messages/a'), 180);
        $this->assertTrue($held->get());

        $this->artisan('google-chat:reconcile')->assertExitCode(0);
        $this->assertSame(['spaces/one/messages/b'], LeadChatMessage::pluck('google_message_name')->all());
        $this->assertNull($conversation->fresh()->google_reconciled_at);

        $held->release();
        $this->travel(2)->minutes();
        $this->artisan('google-chat:reconcile')->assertExitCode(0);
        $this->assertSame(2, LeadChatMessage::count());
        $this->assertNotNull($conversation->fresh()->google_reconciled_at);
    }

    // ------------------------------------------------------------------
    // 9. Out-of-order arrival
    // ------------------------------------------------------------------

    public function test_out_of_order_replies_and_edits_keep_newest_state(): void
    {
        $conversation = $this->conversation();
        $client = $this->client();
        $this->members($client);
        $this->mock(\App\Services\LeadChat\LeadChatNotificationService::class)->shouldReceive('notifyGoogleMessage')->twice();
        $inbound = app(GoogleChatInboundService::class);

        $later = $this->google('b', 't', ['createTime' => '2026-11-30T10:05:00Z']);
        $earlier = $this->google('a', 't', ['createTime' => '2026-11-30T10:01:00Z']);
        $this->assertSame(GoogleChatIngestOutcome::IMPORTED, $inbound->ingest($later)->status);
        $this->assertSame(GoogleChatIngestOutcome::IMPORTED, $inbound->ingest($earlier)->status);
        $this->assertSame('2026-11-30 10:05:00', $conversation->fresh()->last_message_at->utc()->format('Y-m-d H:i:s'));

        $edit = array_merge($later, ['text' => 'edited', 'lastUpdateTime' => '2026-11-30T10:10:00Z']);
        $this->assertSame(GoogleChatIngestOutcome::UPDATED, $inbound->ingest($edit)->status);
        $this->assertSame(GoogleChatIngestOutcome::DUPLICATE, $inbound->ingest($later)->status);
        $this->assertSame('edited', LeadChatMessage::where('google_message_name', $later['name'])->value('body'));

        $this->assertSame(GoogleChatIngestOutcome::DELETED, $inbound->ingest(array_merge($earlier, ['deleteTime' => '2026-11-30T10:20:00Z']))->status);
        $this->assertSame(GoogleChatIngestOutcome::DUPLICATE, $inbound->ingest(array_merge($earlier, ['deleteTime' => '2026-11-30T10:20:00Z']))->status);
        $this->assertSame(GoogleChatIngestOutcome::IGNORED, $inbound->ingest($earlier)->status);
        $this->assertNotNull(LeadChatMessage::where('google_message_name', $earlier['name'])->value('deleted_at'));
    }

    public function test_newly_joined_member_is_accepted_after_one_membership_refresh(): void
    {
        $this->conversation();
        $client = $this->client();
        $client->shouldReceive('listSpaceMembers')->twice()->andReturn(
            [['state' => 'JOINED', 'member' => ['name' => 'users/ops']]],
            [['state' => 'JOINED', 'member' => ['name' => 'users/ops']], ['state' => 'JOINED', 'member' => ['name' => 'users/new']]]
        );
        $this->mock(\App\Services\LeadChat\LeadChatNotificationService::class)->shouldReceive('notifyGoogleMessage');
        $inbound = app(GoogleChatInboundService::class);

        $this->assertSame(GoogleChatIngestOutcome::IMPORTED, $inbound->ingest($this->google('a'))->status);
        $newcomer = $this->google('b', 't', ['sender' => ['type' => 'HUMAN', 'name' => 'users/new', 'displayName' => 'New']]);
        $this->assertSame(GoogleChatIngestOutcome::IMPORTED, $inbound->ingest($newcomer)->status);
        $stranger = $this->google('c', 't', ['sender' => ['type' => 'HUMAN', 'name' => 'users/stranger']]);
        $outcome = $inbound->ingest($stranger);
        $this->assertSame(GoogleChatIngestOutcome::REASON_SENDER_NOT_MEMBER, $outcome->reason);
        $this->assertSame(2, LeadChatMessage::count());
    }

    // ------------------------------------------------------------------
    // 12. No missing messages after refresh
    // ------------------------------------------------------------------

    public function test_paging_returns_every_message_once_in_stable_order_including_late_google_import(): void
    {
        config(['crm.chat_page_size' => 50]);
        $ops = $this->user(UserType::OPERATIONS_EXECUTIVE);
        $conversation = $this->conversation();
        $sameSecond = now()->subHour()->startOfSecond();
        $ids = [];
        for ($i = 0; $i < 120; $i++) {
            $message = LeadChatMessage::create([
                'conversation_id' => $conversation->id, 'lead_id' => $conversation->lead_id,
                'body' => 'm'.$i, 'source' => 'crm',
            ]);
            // Many messages share one second, which is what used to reorder between polls.
            LeadChatMessage::whereKey($message->id)->update(['created_at' => $i < 80 ? $sameSecond : $sameSecond->copy()->addSeconds($i)]);
            $ids[] = $message->id;
        }
        // A Google reply sent long ago but imported now (late) must still be in the newest page.
        $late = LeadChatMessage::create([
            'conversation_id' => $conversation->id, 'lead_id' => $conversation->lead_id, 'body' => 'late google reply',
            'source' => 'google_chat', 'google_message_name' => self::SPACE.'/messages/late',
            'google_create_time' => now()->subDays(2),
        ]);

        $url = route('admin.lead-chat.index', $conversation->lead_id);
        $first = $this->actingAs($ops)->getJson($url)->assertOk()->assertJsonPath('has_more', true);
        $this->assertSame($late->id, collect($first->json('messages'))->last()['id']);
        $again = $this->getJson($url)->assertOk();
        $this->assertSame(
            collect($first->json('messages'))->pluck('id')->all(),
            collect($again->json('messages'))->pluck('id')->all(),
            'Polling twice must return the same order.'
        );

        $seen = collect($first->json('messages'));
        $cursor = $seen->first()['id'];
        $hasMore = true;
        for ($guard = 0; $hasMore && $guard < 10; $guard++) {
            $page = $this->getJson($url.'?before='.$cursor)->assertOk();
            $seen = collect($page->json('messages'))->concat($seen);
            $hasMore = $page->json('has_more');
            $cursor = $seen->first()['id'];
        }

        $this->assertCount(121, $seen);
        $this->assertCount(121, $seen->pluck('id')->unique());
        $keys = $seen->pluck('sort_key')->all();
        $sorted = $keys;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $keys, 'Pages concatenate in the same order as sort_key.');
        $this->assertEqualsCanonicalizing(array_merge($ids, [$late->id]), $seen->pluck('id')->all());
    }

    public function test_paging_back_does_not_mark_chat_read(): void
    {
        $ops = $this->user(UserType::OPERATIONS_EXECUTIVE);
        $conversation = $this->conversation();
        $message = LeadChatMessage::create(['conversation_id' => $conversation->id, 'lead_id' => $conversation->lead_id, 'body' => 'x', 'source' => 'crm']);

        $this->actingAs($ops)->getJson(route('admin.lead-chat.index', $conversation->lead_id).'?before='.$message->id)
            ->assertOk()->assertJsonCount(0, 'messages')->assertJsonPath('has_more', false);
        $this->assertSame(0, DB::table('lead_chat_reads')->count());
        $this->getJson(route('admin.lead-chat.index', $conversation->lead_id))->assertOk();
        $this->assertSame(1, DB::table('lead_chat_reads')->count());
    }

    public function test_chat_view_ships_history_paging_hooks(): void
    {
        $actor = (new User())->forceFill(['id' => (string) Str::uuid(), 'name' => 'Sales']);
        $actor->setRelation('userType', new UserType(['user_type' => UserType::SALES_EXECUTIVE]));
        $this->actingAs($actor);
        $lead = new \App\Models\Lead(['id' => (string) Str::uuid(), 'representative_user_id' => $actor->id]);
        $html = view('admin.pages.follow-ups.partials.lead-chat', compact('lead'))->render();
        $this->assertStringContainsString('data-lead-chat-load-older', $html);
        $this->assertStringContainsString('sort_key', $html);
        $this->assertStringContainsString('window.setInterval(', $html);
    }
}
