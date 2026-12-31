<?php

namespace Tests\Unit;

use App\Models\User;
use App\Models\UserType;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppInboxSendTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set(
            'database.connections.sqlite',
            [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ]
        );

        config()->set(
            'whatcrm.send_message_url',
            'https://web.airaccretion.com/api/v1/send-message'
        );
        config()->set('whatcrm.send_message_token', 'test-token');
        config()->set('whatcrm.default_country_code', '91');

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
    }

    public function test_inbox_user_can_send_message_for_selected_conversation(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

        $agent = $this->createUser(
            UserType::SUPER_ADMIN,
            'Super Admin Sender'
        );
        $conversationId = $this->createConversation(
            $agent,
            '9876543218',
            'Send Customer'
        );

        DB::table('whatsapp_messages')->insert([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversationId,
            'provider_message_id' => 'wamid.CUSTOMER-OPEN-WINDOW-1',
            'direction' => 'incoming',
            'sender_type' => 'customer',
            'sender_user_id' => null,
            'message_type' => 'text',
            'body' => 'Hello, I need assistance',
            'provider_status' => 'received',
            'message_at' => now()->subMinutes(5),
            'created_at' => now()->subMinutes(5),
            'updated_at' => now()->subMinutes(5),
        ]);

        Http::fake([
            'https://web.airaccretion.com/api/v1/send-message*' =>
                Http::response(
                    [
                        'success' => true,
                        'metaResponse' => [
                            'messages' => [
                                [
                                    'id' => 'wamid.WEB-SEND-1',
                                    'message_status' => 'accepted',
                                ],
                            ],
                        ],
                    ],
                    200
                ),
        ]);

        $this->actingAs($agent);

        $this
            ->postJson(
                route(
                    'admin.whatsapp.send',
                    [
                        'conversation' => $conversationId,
                    ]
                ),
                [
                    'message_type' => 'text',
                    'message' => 'Hello from the CRM inbox',
                ]
            )
            ->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        Http::assertSent(function ($request) {
            $payload = $request->data();
            $expectedPayload = [
                'messageObject' => [
                    'messaging_product' => 'whatsapp',
                    'to' => '919876543218',
                    'type' => 'text',
                    'text' => [
                        'body' => 'Hello from the CRM inbox',
                    ],
                ],
            ];

            return str_contains(
                $request->url(),
                'https://web.airaccretion.com/api/v1/send-message?token=test-token'
            )
                && $payload === $expectedPayload;
        });

        $this->assertDatabaseHas(
            'whatsapp_messages',
            [
                'provider_message_id' => 'wamid.WEB-SEND-1',
                'direction' => 'outgoing',
                'sender_user_id' => $agent->id,
                'body' => 'Hello from the CRM inbox',
            ]
        );
    }

    public function test_conversations_endpoint_paginates_previous_chats_with_show_more_metadata(): void
    {
        $agent = $this->createUser(
            UserType::SUPER_ADMIN,
            'Super Admin Viewer'
        );

        $oldConversationId = $this->createConversation(
            $agent,
            '9876543201',
            'Old Customer',
            Carbon::parse('2026-08-25 10:00:00'),
            'Old message'
        );
        $middleConversationId = $this->createConversation(
            $agent,
            '9876543202',
            'Middle Customer',
            Carbon::parse('2026-08-25 11:00:00'),
            'Middle message'
        );
        $newConversationId = $this->createConversation(
            $agent,
            '9876543203',
            'New Customer',
            Carbon::parse('2026-08-25 12:00:00'),
            'New message'
        );

        $this->actingAs($agent);

        $firstPage = $this->getJson(
            route(
                'admin.whatsapp.conversations',
                [
                    'limit' => 2,
                ]
            )
        );

        $firstPage
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newConversationId)
            ->assertJsonPath('data.1.id', $middleConversationId)
            ->assertJsonPath('meta.limit', 2)
            ->assertJsonPath('meta.offset', 0)
            ->assertJsonPath('meta.next_offset', 2)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.total', 3);

        $secondPage = $this->getJson(
            route(
                'admin.whatsapp.conversations',
                [
                    'limit' => 2,
                    'offset' => 2,
                ]
            )
        );

        $secondPage
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $oldConversationId)
            ->assertJsonPath('meta.limit', 2)
            ->assertJsonPath('meta.offset', 2)
            ->assertJsonPath('meta.next_offset', null)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.total', 3);
    }

    public function test_conversations_endpoint_returns_followup_count_and_lead_followup_url(): void
    {
        $agent = $this->createUser(
            UserType::SUPER_ADMIN,
            'Super Admin Viewer'
        );
        $leadId = $this->createLead(
            $agent,
            '9876543219'
        );
        $conversationId = $this->createConversation(
            $agent,
            '9876543219',
            'Followup Customer',
            Carbon::parse('2026-08-25 12:30:00'),
            'Need a quote',
            $leadId
        );

        DB::table('lead_followups')->insert([
            [
                'id' => (string) Str::uuid(),
                'lead_id' => $leadId,
                'next_followup_date' => now(),
                'followup_note' => 'First follow-up',
                'followed_by' => $agent->id,
                'status' => 1,
                'created_at' => now()->subMinute(),
                'updated_at' => now()->subMinute(),
            ],
            [
                'id' => (string) Str::uuid(),
                'lead_id' => $leadId,
                'next_followup_date' => now(),
                'followup_note' => 'Second follow-up',
                'followed_by' => $agent->id,
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->actingAs($agent);

        $this->getJson(
            route('admin.whatsapp.conversations')
        )
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversationId)
            ->assertJsonPath('data.0.lead_id', $leadId)
            ->assertJsonPath('data.0.followups_count', 2)
            ->assertJsonPath(
                'data.0.lead_followup_url',
                route(
                    'admin.leads.follow-up.create',
                    $leadId
                )
            );
    }

    private function incoming(string $conversationId, array $values): string
    {
        DB::table('whatsapp_messages')->insert($values + [
            'id' => $id = (string) Str::uuid(), 'conversation_id' => $conversationId, 'provider_message_id' => 'wamid.'.$id,
            'direction' => 'incoming', 'sender_type' => 'customer', 'message_type' => 'text', 'provider_status' => 'received',
            'message_at' => now()->subMinutes(5), 'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5),
        ]);

        return $id;
    }

    public function test_the_inbox_shows_media_and_never_raw_provider_artefacts(): void
    {
        $agent = $this->createUser(UserType::SUPER_ADMIN, 'Media Viewer');
        $conversationId = $this->createConversation($agent, '9876543281', 'Media Customer');
        $image = $this->incoming($conversationId, ['body' => 'img:https://web.airaccretion.com/meta-media/example.jpeg|undefined']);
        $this->incoming($conversationId, ['body' => '{{{senderMessage}}}']);
        $elsewhere = $this->incoming($conversationId, ['body' => 'img:https://169.254.169.254/meta-media/x.jpeg|Look']);

        $response = $this->actingAs($agent)->getJson(route('admin.whatsapp.messages', $conversationId))->assertOk();
        $messages = collect($response->json('messages'))->keyBy('id');

        $this->assertSame(['[image]', 'image', route('admin.whatsapp.media.show', $image)], [$messages[$image]['body'], $messages[$image]['message_type'], $messages[$image]['media_url']]);
        $this->assertSame(['Look', null], [$messages[$elsewhere]['body'], $messages[$elsewhere]['media_url']], 'No link to a foreign address.');
        $this->assertStringNotContainsString('undefined', $response->getContent());
        $this->assertStringNotContainsString('senderMessage', $response->getContent());
    }

    public function test_media_is_fetched_only_from_whatcrm_and_only_for_known_types(): void
    {
        $agent = $this->createUser(UserType::SUPER_ADMIN, 'Media Viewer');
        $conversationId = $this->createConversation($agent, '9876543282', 'Media Customer');
        $good = $this->incoming($conversationId, ['body' => 'img:https://web.airaccretion.com/meta-media/good.jpeg|undefined']);
        $html = $this->incoming($conversationId, ['body' => 'img:https://web.airaccretion.com/meta-media/page.jpeg|undefined']);
        $moved = $this->incoming($conversationId, ['body' => 'img:https://web.airaccretion.com/meta-media/moved.jpeg|undefined']);
        $huge = $this->incoming($conversationId, ['body' => 'img:https://web.airaccretion.com/meta-media/huge.jpeg|undefined']);
        $refused = array_map(fn ($url) => $this->incoming($conversationId, ['body' => 'img:'.$url.'|undefined']), [
            'http://web.airaccretion.com/meta-media/a.jpeg', 'https://web.airaccretion.com.evil.test/meta-media/a.jpeg',
            'https://user@web.airaccretion.com/meta-media/a.jpeg', 'https://web.airaccretion.com/meta-media/../api/v1/x',
            'https://web.airaccretion.com:8443/meta-media/a.jpeg', 'https://127.0.0.1/meta-media/a.jpeg',
        ]);

        Http::fake([
            '*good.jpeg' => Http::response('JPEG-BYTES', 200, ['Content-Type' => 'image/jpeg']),
            '*page.jpeg' => Http::response('<script>1</script>', 200, ['Content-Type' => 'text/html']),
            '*moved.jpeg' => Http::response('', 302, ['Location' => 'http://127.0.0.1/']),
            '*huge.jpeg' => Http::response('x', 200, ['Content-Type' => 'image/jpeg', 'Content-Length' => (string) (17 * 1024 * 1024)]),
        ]);

        $response = $this->actingAs($agent)->get(route('admin.whatsapp.media.show', $good))->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('JPEG-BYTES', $response->getContent());

        foreach (array_merge([$html, $moved, $huge], $refused) as $id) {
            $this->actingAs($agent)->get(route('admin.whatsapp.media.show', $id))->assertNotFound();
        }

        Http::assertSentCount(4);

        $outsider = $this->createUser(UserType::SALES_EXECUTIVE, 'Other Seller');
        $this->assertContains($this->actingAs($outsider)->get(route('admin.whatsapp.media.show', $good))->status(), [403, 404]);
        Http::assertSentCount(4);
    }

    private function createUser(
        string $role,
        string $name
    ): User {
        $type = UserType::query()
            ->firstOrCreate(
                [
                    'user_type' => $role,
                ],
                [
                    'id' => (string) Str::uuid(),
                    'status' => 1,
                ]
            );

        return User::forceCreate([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'email' => Str::uuid() . '@example.test',
            'password' => 'secret',
            'user_type_id' => $type->id,
            'status' => 1,
        ]);
    }

    private function createConversation(
        User $assignedUser,
        string $phone,
        string $name,
        ?Carbon $lastMessageAt = null,
        ?string $lastMessage = null,
        ?string $leadId = null
    ): string {
        $contactId = (string) Str::uuid();
        $conversationId = (string) Str::uuid();
        $lastMessageAt = $lastMessageAt ?: now();

        DB::table('whatsapp_contacts')->insert([
            'id' => $contactId,
            'name' => $name,
            'normalized_phone' => $phone,
            'raw_phone' => '+91 ' . $phone,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('whatsapp_conversations')->insert([
            'id' => $conversationId,
            'contact_id' => $contactId,
            'lead_id' => $leadId,
            'assigned_user_id' => $assignedUser->id,
            'status' => 'open',
            'last_message' => $lastMessage,
            'last_message_at' => $lastMessageAt,
            'unread_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $conversationId;
    }

    private function createLead(
        User $assignedUser,
        string $phone
    ): string {
        $clientId = (string) Str::uuid();
        $leadId = (string) Str::uuid();

        DB::table('clients')->insert([
            'id' => $clientId,
            'name' => 'Followup Customer',
            'contact_number' => $phone,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('leads')->insert([
            'id' => $leadId,
            'client_id' => $clientId,
            'representative_user_id' => $assignedUser->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $leadId;
    }

    private function createSchema(): void
    {
        Schema::create('user_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('user_type');
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->uuid('user_type_id')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('contact_number')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('client_id');
            $table->uuid('representative_user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('lead_followups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('lead_id');
            $table->timestamp('next_followup_date')->nullable();
            $table->text('followup_note')->nullable();
            $table->uuid('followed_by')->nullable();
            $table->integer('status')->default(0);
            $table->timestamps();
        });

        Schema::create('whatcrm_agent_mappings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('whatcrm_agent_id')->nullable();
            $table->string('whatcrm_agent_name')->nullable();
            $table->uuid('crm_user_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('whatsapp_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('normalized_phone', 30)->unique();
            $table->string('raw_phone', 50)->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('contact_id');
            $table->string('channel', 20)->default('sales');
            $table->uuid('lead_id')->nullable();
            $table->uuid('assigned_user_id')->nullable();
            $table->string('whatcrm_chat_id')->nullable();
            $table->string('status', 30)->default('open');
            $table->text('last_message')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamps();
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->uuid('lead_followup_id')->nullable();
            $table->string('provider_message_id')->nullable()->unique();
            $table->string('direction', 20);
            $table->string('sender_type', 30);
            $table->uuid('sender_user_id')->nullable();
            $table->string('message_type', 30)->default('text');
            $table->text('body')->nullable();
            $table->string('provider_status', 50)->nullable();
            $table->timestamp('message_at')->nullable();
            $table->timestamp('crm_read_at')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
        });

        // The inbox summary counts chats linked to open Operations cases.
        (require base_path('database/migrations/2026_09_23_160000_create_operation_cases_table.php'))->up();
    }


public function test_inbox_blocks_message_when_customer_window_expired(): void
{
    $agent = $this->createUser(
        UserType::SUPER_ADMIN,
        'Expired Window Sender'
    );

    $conversationId = $this->createConversation(
        $agent,
        '9876543217',
        'Expired Customer'
    );

    DB::table('whatsapp_messages')->insert([
        'id' => (string) Str::uuid(),
        'conversation_id' => $conversationId,
        'direction' => 'incoming',
        'sender_type' => 'customer',
        'message_type' => 'text',
        'body' => 'Old customer message',
        'message_at' => now()->subHours(25),
        'created_at' => now()->subHours(25),
        'updated_at' => now()->subHours(25),
    ]);

    Http::fake();

    $this->actingAs($agent)
        ->postJson(
            route('admin.whatsapp.send', [
                'conversation' => $conversationId,
            ]),
            [
                'message_type' => 'text',
                'message' => 'This should be blocked',
            ]
        )
        ->assertStatus(422)
        ->assertJsonPath(
            'code',
            'CUSTOMER_WINDOW_CLOSED'
        );

    Http::assertNothingSent();
}


public function test_customer_window_closes_at_exactly_24_hours(): void
{
    \Carbon\Carbon::setTestNow(
        \Carbon\Carbon::parse('2026-11-19 12:00:00')
    );

    try {
        $agent = $this->createUser(
            UserType::SUPER_ADMIN,
            'Boundary Test User'
        );

        $conversationId = $this->createConversation(
            $agent,
            '9876543261',
            'Boundary Customer'
        );

        $messageId = (string) Str::uuid();

        DB::table('whatsapp_messages')->insert([
            'id' => $messageId,
            'conversation_id' => $conversationId,
            'direction' => 'incoming',
            'sender_type' => 'customer',
            'message_type' => 'text',
            'body' => 'Customer enquiry',
            'message_at' => now()->subMinutes(1439),
            'created_at' => now()->subMinutes(1439),
            'updated_at' => now()->subMinutes(1439),
        ]);

        $conversation = \App\Models\WhatsAppConversation::findOrFail(
            $conversationId
        );

        $service = app(
            \App\Services\WhatsApp\CustomerServiceWindow::class
        );

        // 23 hours 59 minutes: allowed.
        $this->assertTrue(
            $service->status($conversation)['open']
        );

        // Exactly 24 hours: blocked.
        DB::table('whatsapp_messages')
            ->where('id', $messageId)
            ->update([
                'message_at' => now()->subHours(24),
            ]);

        $window = $service->status($conversation);

        $this->assertFalse($window['open']);
        $this->assertSame('expired', $window['reason']);

        // 24 hours 1 minute: blocked.
        DB::table('whatsapp_messages')
            ->where('id', $messageId)
            ->update([
                'message_at' => now()->subMinutes(1441),
            ]);

        $this->assertFalse(
            $service->status($conversation)['open']
        );
    } finally {
        \Carbon\Carbon::setTestNow();
    }
}


public function test_operations_inbox_blocks_expired_window_without_provider_call(): void
{
    (require database_path('migrations/2026_11_23_020000_create_operations_whatsapp_reply_attempts.php'))->up();

    $this->withoutMiddleware(
        \App\Http\Middleware\VerifyCsrfToken::class
    );

    config()->set(
        'operations_whatcrm.send_message_url',
        'https://ops.example.test/api/v1/send-message'
    );

    config()->set(
        'operations_whatcrm.send_message_token',
        'operations-test-token'
    );

    $employee = $this->createUser(
        UserType::SUPER_ADMIN,
        'Operations Guard Tester'
    );

    $conversationId = $this->createConversation(
        $employee,
        '9876543262',
        'Operations Customer'
    );

    // Convert the fixture to Operations channel.
    DB::table('whatsapp_conversations')
        ->where('id', $conversationId)
        ->update([
            'channel' => 'operations',
            'assigned_user_id' => null,
        ]);

    DB::table('whatsapp_messages')->insert([
        'id' => (string) Str::uuid(),
        'conversation_id' => $conversationId,
        'direction' => 'incoming',
        'sender_type' => 'customer',
        'message_type' => 'text',
        'body' => 'Old Operations customer message',
        'message_at' => now()->subHours(25),
        'created_at' => now()->subHours(25),
        'updated_at' => now()->subHours(25),
    ]);

    Http::fake();

    $this->actingAs($employee)
        ->postJson(
            route('admin.operations-whatsapp.send', [
                'conversation' => $conversationId,
            ]),
            [
                'message_type' => 'text',
                'message' => 'This Operations reply must be blocked',
                'request_id' => (string) Str::uuid(),
            ]
        )
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath(
            'code',
            'CUSTOMER_WINDOW_CLOSED'
        )
        ->assertJsonPath(
            'customer_window.reason',
            'expired'
        );

    // Neither Sales nor Operations provider was called.
    Http::assertNothingSent();

    // No outgoing message should be stored.
    $this->assertDatabaseMissing(
        'whatsapp_messages',
        [
            'conversation_id' => $conversationId,
            'direction' => 'outgoing',
        ]
    );

    // The incoming customer message must remain intact.
    $this->assertDatabaseHas(
        'whatsapp_messages',
        [
            'conversation_id' => $conversationId,
            'direction' => 'incoming',
        ]
    );
}


}
