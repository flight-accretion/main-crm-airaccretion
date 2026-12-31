<?php

namespace Tests\Feature\GoogleChat;

use App\Models\{LeadChatConversation, LeadChatMessage, GoogleChatIdentity};
use App\Services\GoogleChat\{GoogleChatClient, GoogleChatInboundService};
use App\Services\LeadChat\LeadChatNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GoogleChatInboundTest extends GoogleChatTestCase
{
    private function fixture(bool $mockNotifications = true, bool $mockMessageGet = true): array
    {
        $this->harden();
        config(['services.google_chat.allowed_spaces' => ['spaces/one']]);
        $lead = (string) Str::uuid();
        DB::table('leads')->insert(['id' => $lead]);
        $c = LeadChatConversation::create(['lead_id' => $lead, 'google_space_name' => 'spaces/one',
            'google_thread_name' => 'spaces/one/threads/t', 'google_connection_status' => 'ready']);
        $google = ['name' => 'spaces/one/messages/a', 'thread' => ['name' => $c->google_thread_name],
            'sender' => ['type' => 'HUMAN', 'name' => 'users/actual', 'displayName' => 'Actual sender'],
            'text' => 'Reply', 'createTime' => '2026-09-29T10:00:00Z'];
        $client = $this->mock(GoogleChatClient::class);
        $client->shouldReceive('listSpaceMembers')->andReturn([
            ['state' => 'JOINED', 'member' => ['name' => 'users/actual', 'type' => 'HUMAN']],
            ['state' => 'JOINED', 'member' => ['name' => 'users/other', 'type' => 'HUMAN']],
            ['state' => 'JOINED', 'member' => ['name' => 'users/unmapped', 'type' => 'HUMAN']],
            ['state' => 'JOINED', 'member' => ['name' => 'users/integration', 'type' => 'HUMAN']],
        ]);
        if ($mockMessageGet) {
            $client->shouldReceive('getMessage')->with($google['name'])->andReturn($google);
        } else {
            $client->shouldReceive('getMessage')->never();
        }
        if ($mockNotifications) {
            $this->mock(LeadChatNotificationService::class)->shouldReceive('notifyGoogleMessage')->zeroOrMoreTimes();
        }
        return [$c, $google];
    }

    public function test_authenticated_delivery_replay_notifies_manager_once(): void
    {
        [$conversation, $google] = $this->fixture(false);
        $role = (string) Str::uuid();
        $manager = (string) Str::uuid();
        DB::table('user_types')->insert(['id' => $role, 'user_type' => \App\Models\UserType::SALES_MANAGER]);
        DB::table('users')->insert(['id' => $manager, 'name' => 'QA Manager', 'user_type_id' => $role]);
        DB::table('leads')->where('id', $conversation->lead_id)->update(['representative_user_id' => $manager]);

        config(['services.google_chat.enabled' => true]);
        \Illuminate\Support\Facades\Bus::fake();
        $this->mock(\App\Services\GoogleChat\GoogleChatPushVerifier::class)
            ->shouldReceive('verify')->with('synthetic-token')->twice()->andReturn([]);
        $payload = ['message' => [
            'messageId' => 'synthetic-delivery',
            'attributes' => ['ce-type' => 'google.workspace.chat.message.v1.created'],
            'data' => base64_encode(json_encode(['message' => ['name' => $google['name']]])),
        ]];
        $headers = ['Authorization' => 'Bearer synthetic-token'];
        $this->postJson('/api/google-chat/pubsub', $payload, $headers)->assertNoContent();
        $event = \App\Models\GoogleChatEvent::sole();
        $job = new \App\Jobs\ProcessGoogleChatEvent($event->id);
        $job->handle(app(GoogleChatInboundService::class));
        $this->postJson('/api/google-chat/pubsub', $payload, $headers)->assertNoContent();
        $job->handle(app(GoogleChatInboundService::class));

        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(1, \App\Models\GoogleChatEvent::count());
        $message = LeadChatMessage::sole();
        $this->assertSame($conversation->id, $message->conversation_id);
        $notification = \App\Models\LeadChatNotification::sole();
        $this->assertSame($manager, $notification->user_id);
        $this->assertSame($message->id, $notification->message_id);

        $otherManager = (string) Str::uuid();
        DB::table('users')->insert(['id' => $otherManager, 'name' => 'Other Manager', 'user_type_id' => $role]);
        $url = route('admin.chat-notifications.index');
        $managerUser = \App\Models\User::findOrFail($manager);
        $open = route('admin.chat-notifications.open', $notification);
        $read = route('admin.chat-notifications.read', $notification);
        $this->actingAs($managerUser)->getJson($url)
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('notifications.0.id', $notification->id)
            ->assertJsonPath('notifications.0.body', 'Reply')
            ->assertJsonPath('notifications.0.title', 'Google Chat reply from Actual sender')
            ->assertJsonPath('notifications.0.open_url', $open);
        $this->actingAs(\App\Models\User::findOrFail($otherManager))->getJson($url)
            ->assertOk()
            ->assertJsonPath('unread_count', 0)
            ->assertJsonCount(0, 'notifications');
        $this->get($open)->assertNotFound();
        $this->postJson($read)->assertNotFound();
        $this->actingAs($managerUser)->postJson($read)->assertOk()->assertJsonPath('success', true);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('unread_count', 0)
            ->assertJsonPath('notifications.0.is_read', true)
            ->assertJsonCount(1, 'notifications');
        $this->get($open)->assertRedirect(route('admin.leads.follow-up.create', $conversation->lead_id)
            .'?chat=1&message='.$message->id.'#lead-chat-panel');
    }

    public function test_inbound_create_has_uuid_and_actual_identity(): void
    {
        [$c, $g] = $this->fixture();
        $id = (string) Str::uuid();
        GoogleChatIdentity::create(['user_id' => $id, 'google_user_name' => 'users/actual', 'verified_at' => now()]);
        $service = app(GoogleChatInboundService::class);
        $service->handle('google.workspace.chat.message.v1.created', ['message' => ['name' => $g['name']]]);
        $m = LeadChatMessage::firstOrFail();
        $this->assertTrue(Str::isUuid($m->id));
        $this->assertSame($id, $m->sender_user_id);
        $this->assertSame('google_chat', $m->source);
        $service->handle('google.workspace.chat.message.v1.batchCreated', ['messages' => [['name' => $g['name']]]]);
        $this->assertSame(1, LeadChatMessage::count());
    }

    public function test_three_ops_including_integration_user_can_reply_and_notify_without_reassignment(): void
    {
        [$conversation, $google] = $this->fixture(false);
        config(['services.google_chat.integration_user' => 'users/integration']);
        $assigned = (string) Str::uuid();
        $other = (string) Str::uuid();
        $integration = (string) Str::uuid();
        $owner = (string) Str::uuid();
        $role = (string) Str::uuid();
        $opsRole = (string) Str::uuid();
        DB::table('user_types')->insert([
            ['id' => $role, 'user_type' => \App\Models\UserType::SALES_EXECUTIVE],
            ['id' => $opsRole, 'user_type' => \App\Models\UserType::OPERATIONS_ROLES[0]],
        ]);
        DB::table('users')->insert([
            ['id' => $owner, 'name' => 'Sales owner', 'user_type_id' => $role, 'status' => 1],
            ['id' => $assigned, 'name' => 'Suraj', 'user_type_id' => $opsRole, 'status' => 1],
            ['id' => $other, 'name' => 'Other ops', 'user_type_id' => $opsRole, 'status' => 1],
            ['id' => $integration, 'name' => 'Harsh', 'user_type_id' => $opsRole, 'status' => 1],
        ]);
        DB::table('leads')->where('id', $conversation->lead_id)->update(['representative_user_id' => $owner]);
        $conversation->update(['operations_user_id' => $assigned]);
        foreach (['users/actual' => $assigned, 'users/other' => $other, 'users/integration' => $integration] as $name => $id) {
            GoogleChatIdentity::create(['user_id' => $id, 'google_user_name' => $name, 'verified_at' => now()]);
        }

        $task = \App\Models\LeadChatTask::create(['lead_id' => $conversation->lead_id,
            'conversation_id' => $conversation->id, 'title' => 'Lead operations', 'priority' => 'normal',
            'status' => 'active', 'assigned_role' => 'operations', 'assigned_user_id' => $assigned, 'created_by' => $owner]);
        $root = LeadChatMessage::withoutEvents(fn () => LeadChatMessage::create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id, 'lead_id' => $conversation->lead_id,
            'sender_user_id' => $owner, 'source' => 'crm', 'message_type' => LeadChatMessage::TYPE_TASK,
            'body' => 'CRM task', 'task_id' => $task->id, 'google_message_name' => 'spaces/one/messages/root',
        ]));
        $conversation->update(['google_template_message_id' => $root->id]);

        $google['sender']['displayName'] = 'Suraj';
        $second = array_replace($google, [
            'name' => 'spaces/one/messages/b', 'text' => 'Other operations reply',
            'sender' => ['name' => 'users/other', 'type' => 'HUMAN', 'displayName' => 'Other ops'],
        ]);
        $harsh = array_replace($google, [
            'name' => 'spaces/one/messages/c', 'text' => 'Manual reply from Harsh',
            // Google can omit displayName; use the verified CRM identity.
            'sender' => ['name' => 'users/integration', 'type' => 'HUMAN'],
        ]);
        $echo = array_replace($harsh, ['name' => $root->google_message_name,
            'clientAssignedMessageId' => 'client-'.$root->id, 'text' => 'CRM task']);
        $client = app(GoogleChatClient::class);
        $client->shouldReceive('getMessage')->with($harsh['name'])->twice()->andReturn($harsh);
        $client->shouldReceive('getMessage')->with($echo['name'])->once()->andReturn($echo);

        $service = app(GoogleChatInboundService::class);
        foreach ([$google, $second, $harsh, $harsh, $second, $echo] as $resource) {
            $service->handle('google.workspace.chat.message.v1.created', ['message' => $resource], null, true);
        }

        $this->assertCount(3, LeadChatMessage::where('conversation_id', $conversation->id)
            ->where('source', 'google_chat')->get());
        foreach ([[$google, $assigned, 'Suraj'], [$second, $other, 'Other ops'], [$harsh, $integration, 'Harsh']] as [$resource, $id, $name]) {
            $message = LeadChatMessage::where('google_message_name', $resource['name'])->sole();
            $this->assertSame($id, $message->sender_user_id);
            $this->assertSame($name, $message->google_sender_name);
            $this->assertSame($root->id, $message->reply_to_message_id);
            $this->assertSame($task->id, $message->task_id);
            $notification = \App\Models\LeadChatNotification::where('message_id', $message->id)->sole();
            $this->assertSame($owner, $notification->user_id);
            $this->assertSame('Google Chat reply from '.$name, $notification->title);
        }
        $this->assertSame(3, \App\Models\LeadChatNotification::count());
        $this->assertSame(4, LeadChatMessage::count()); // root plus 3 replies, no echo
        $this->assertSame($assigned, $conversation->fresh()->operations_user_id);
        $this->assertSame($assigned, $task->fresh()->assigned_user_id);

        // Unverified CRM mapping is not a reason to drop an approved Space member.
        // Conversely, a nonmember or an unknown lead thread still must be rejected.
        $service->ingest(array_replace($google, ['name' => 'spaces/one/messages/d',
            'sender' => ['name' => 'users/unmapped', 'type' => 'HUMAN']]));
        $this->assertNull(LeadChatMessage::where('google_message_name', 'spaces/one/messages/d')->sole()->sender_user_id);
        $service->ingest(array_replace($google, ['name' => 'spaces/one/messages/e',
            'sender' => ['name' => 'users/not-member', 'type' => 'HUMAN']]));
        $service->ingest(array_replace($google, ['name' => 'spaces/one/messages/f',
            'thread' => ['name' => 'spaces/one/threads/unknown']]));
        $this->assertSame(5, LeadChatMessage::count());
        $this->assertSame(4, \App\Models\LeadChatNotification::count());
    }

    public function test_targeted_recovery_imports_only_the_requested_existing_thread(): void
    {
        [$conversation, $google] = $this->fixture();
        $otherLead = (string) Str::uuid();
        DB::table('leads')->insert(['id' => $otherLead]);
        LeadChatConversation::create(['lead_id' => $otherLead, 'google_space_name' => 'spaces/one',
            'google_thread_name' => 'spaces/one/threads/other', 'google_connection_status' => 'ready']);
        $client = app(GoogleChatClient::class);
        $client->shouldReceive('enabled')->andReturn(true);
        $client->shouldReceive('listThreadMessages')->once()
            ->with('spaces/one', $conversation->google_thread_name, null)
            ->andReturn(['messages' => [$google]]);
        $this->artisan('google-chat:reconcile', ['--lead' => $conversation->lead_id])->assertExitCode(0);
        $this->assertSame($conversation->lead_id, LeadChatMessage::sole()->lead_id);
    }

    public function test_manual_recovery_does_not_touch_unapproved_spaces_or_penalize_scheduler(): void
    {
        [$conversation] = $this->fixture();
        $client = app(GoogleChatClient::class);
        $client->shouldReceive('enabled')->andReturn(true);
        $this->artisan('google-chat:reconcile', ['--lead' => 'invalid-uuid'])->assertExitCode(1);
        config(['services.google_chat.allowed_spaces' => ['spaces/other']]);
        $this->artisan('google-chat:reconcile', ['--lead' => $conversation->lead_id])->assertExitCode(1);

        config(['services.google_chat.allowed_spaces' => ['spaces/one']]);
        $cacheKey = 'google-chat:reconcile:backoff:'.$conversation->id;
        $existingBackoff = ['failures' => 2, 'next_at' => now()->addMinutes(3)->getTimestamp()];
        \Illuminate\Support\Facades\Cache::put($cacheKey, $existingBackoff, 600);
        $client->shouldReceive('listThreadMessages')->once()
            ->with('spaces/one', $conversation->google_thread_name, null)
            ->andThrow(new \RuntimeException('QA temporary API error'));
        $this->artisan('google-chat:reconcile', ['--lead' => $conversation->lead_id])->assertExitCode(1);
        $this->assertSame($existingBackoff, \Illuminate\Support\Facades\Cache::get($cacheKey));
        $this->assertNull($conversation->fresh()->google_reconciled_at);
    }

    public function test_delete_before_create_does_not_resurrect(): void
    {
        [$c, $g] = $this->fixture();
        $service = app(GoogleChatInboundService::class);
        $service->handle('google.workspace.chat.message.v1.deleted', ['message' => ['name' => $g['name']]]);
        $service->handle('google.workspace.chat.message.v1.created', ['message' => ['name' => $g['name']]]);
        $this->assertSame(0, LeadChatMessage::whereNull('deleted_at')->count());
    }

    public function test_duplicate_and_older_events_do_not_overwrite_newer_text_in_kolkata_timezone(): void
    {
        [$c, $g] = $this->fixture();
        $service = app(GoogleChatInboundService::class);
        $service->ingest($g);
        $service->ingest($g);
        $this->assertNull(LeadChatMessage::first()->edited_at);
        $service->ingest(array_merge($g, ['text' => 'newest', 'lastUpdateTime' => '2026-09-29T11:00:00Z']));
        $service->ingest(array_merge($g, ['text' => 'older', 'lastUpdateTime' => '2026-09-29T10:30:00Z']));
        $this->assertSame('newest', LeadChatMessage::first()->body);
        $this->assertSame('2026-09-29T11:00:00+00:00', LeadChatMessage::first()->google_update_time->utc()->toIso8601String());
    }

    public function test_fractional_timestamp_duplicates_and_stale_edits_are_ignored(): void
    {
        [$c, $g] = $this->fixture();
        $g['createTime'] = '2026-09-29T10:00:00.123456Z';
        $service = app(GoogleChatInboundService::class);
        $service->ingest($g);
        $service->ingest($g);
        $this->assertNull(LeadChatMessage::first()->edited_at);
        $service->ingest(array_merge($g, ['text' => 'newest', 'lastUpdateTime' => '2026-09-29T10:00:00.900000Z']));
        $service->ingest(array_merge($g, ['text' => 'older', 'lastUpdateTime' => '2026-09-29T10:00:00.800000Z']));
        $this->assertSame('newest', LeadChatMessage::first()->body);
    }

    public function test_matched_full_resource_push_imports_without_message_get(): void
    {
        [$conversation, $google] = $this->fixture(true, false);
        config(['services.google_chat.enabled' => true]);
        \App\Models\GoogleChatSubscription::create([
            'target_resource' => '//chat.googleapis.com/spaces/one',
            'google_name' => 'subscriptions/one', 'status' => 'active',
            'expire_time' => now()->addHours(4),
        ]);
        \Illuminate\Support\Facades\Bus::fake();
        $this->mock(\App\Services\GoogleChat\GoogleChatPushVerifier::class)
            ->shouldReceive('verify')->with('synthetic-token')->once()->andReturn([]);
        $this->postJson('/api/google-chat/pubsub', ['message' => [
            'messageId' => 'full-resource',
            'attributes' => [
                'ce-type' => 'google.workspace.chat.message.v1.created',
                'ce-source' => '//workspaceevents.googleapis.com/subscriptions/one',
            ],
            'data' => base64_encode(json_encode(['message' => $google])),
        ]], ['Authorization' => 'Bearer synthetic-token'])->assertNoContent();

        $event = \App\Models\GoogleChatEvent::sole();
        (new \App\Jobs\ProcessGoogleChatEvent($event->id))->handle(app(GoogleChatInboundService::class));
        $message = LeadChatMessage::sole();
        $this->assertSame($conversation->id, $message->conversation_id);
        $this->assertSame('Reply', $message->body);
        $this->assertSame('processed', $event->fresh()->status);
    }

    public function test_trusted_payload_rejects_older_update_and_does_not_resurrect_deleted_message(): void
    {
        [$conversation, $google] = $this->fixture(true, false);
        $service = app(GoogleChatInboundService::class);
        $prefix = 'google.workspace.chat.message.v1.';
        $service->handle($prefix.'created', ['message' => $google], null, true);
        $service->handle($prefix.'updated', ['message' => array_merge($google, [
            'text' => 'Latest', 'lastUpdateTime' => '2026-09-29T11:00:00Z',
        ])], null, true);
        $service->handle($prefix.'updated', ['message' => array_merge($google, [
            'text' => 'Stale', 'lastUpdateTime' => '2026-09-29T10:30:00Z',
        ])], null, true);
        $this->assertSame('Latest', LeadChatMessage::sole()->body);
        $service->handle($prefix.'deleted', ['message' => ['name' => $google['name']]], '2026-09-29T12:00:00Z', true);
        $service->handle($prefix.'created', ['message' => $google], null, true);
        $this->assertSame(0, LeadChatMessage::whereNull('deleted_at')->count());
    }

    public function test_full_batch_keeps_every_reply_and_deduplicates_replay(): void
    {
        [$conversation, $google] = $this->fixture(true, false);
        $service = app(GoogleChatInboundService::class);
        $second = array_merge($google, ['name' => 'spaces/one/messages/b', 'text' => 'Second reply']);
        $payload = ['messages' => [$google, ['message' => $second]]];

        $service->handle('google.workspace.chat.message.v1.batchCreated', $payload, null, true);
        $service->handle('google.workspace.chat.message.v1.batchCreated', $payload, null, true);

        $this->assertSame(2, LeadChatMessage::where('conversation_id', $conversation->id)->count());
        $this->assertSame('Second reply', LeadChatMessage::where('google_message_name', $second['name'])->firstOrFail()->body);
    }

    public function test_incomplete_or_untrusted_resource_uses_canonical_message_get(): void
    {
        [$conversation, $google] = $this->fixture();
        $service = app(GoogleChatInboundService::class);
        $service->handle('google.workspace.chat.message.v1.created',
            ['message' => array_merge($google, ['text' => 'Untrusted text'])]);
        $this->assertSame('Reply', LeadChatMessage::sole()->body);

        // Missing update version forces the legacy API path, not a fabricated version.
        $service->handle('google.workspace.chat.message.v1.updated',
            ['message' => array_merge($google, ['text' => 'Partial update'])], null, true);
        $this->assertSame('Reply', LeadChatMessage::sole()->body);
    }
}
