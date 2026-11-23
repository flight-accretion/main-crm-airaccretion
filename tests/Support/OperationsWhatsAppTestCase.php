<?php

namespace Tests\Support;

use App\Models\User;
use App\Models\UserType;
use App\Models\WhatsAppContact;
use App\Models\WhatsAppConversation;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
abstract class OperationsWhatsAppTestCase extends IsolatedWave2PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!Schema::hasColumn('whatsapp_conversations', 'channel')) {
            require_once database_path('migrations/2026_11_19_125102_add_channel_to_whatsapp_conversations.php');
            (new \AddChannelToWhatsappConversations())->up();
        }

        if (!Schema::hasTable('operations_whatsapp_reply_attempts')) {
            (require database_path('migrations/2026_11_23_020000_create_operations_whatsapp_reply_attempts.php'))->up();
        }

        config()->set('cache.default', 'array');
        config()->set('session.driver', 'array');

        config()->set(
            'operations_whatcrm.webhook_token',
            'ops-webhook-test-secret'
        );
        config()->set(
            'operations_whatcrm.send_message_url',
            'https://ops.example.test/api/v1/send-message'
        );
        config()->set(
            'operations_whatcrm.send_message_token',
            'ops-send-test-token'
        );

        config()->set(
            'whatcrm.send_message_url',
            'https://sales.example.test/api/v1/send-message'
        );
        config()->set(
            'whatcrm.send_message_token',
            'sales-send-test-token'
        );
        Http::swap(new Factory());
        Http::fake(['*' => fn () => throw new \RuntimeException('Unexpected outbound HTTP in Operations QA.')]);
    }

    protected function openWindow(string $phone): WhatsAppConversation
    {
        $conversation = $this->createTestConversation($phone);
        $conversation->messages()->create([
            'direction' => 'incoming',
            'sender_type' => 'customer',
            'message_type' => 'text',
            'message_at' => now(),
            'body' => 'Synthetic customer question',
        ]);

        return $conversation;
    }

    protected function fakeProvider(callable $response): void
    {
        Http::swap(new Factory());
        Http::fake(function ($request) use ($response) {
            if (parse_url($request->url(), PHP_URL_HOST) !== 'ops.example.test') {
                throw new \RuntimeException('Unexpected outbound HTTP in Operations QA.');
            }

            return $response($request);
        });
    }
    protected function createTestUser(
        string $role,
        string $name
    ): User {
        $type = UserType::query()->firstOrCreate(
            ['user_type' => $role],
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

    protected function createTestConversation(
        string $phone,
        string $channel = 'operations'
    ): WhatsAppConversation {
        $contact = WhatsAppContact::query()->firstOrCreate(
            ['normalized_phone' => $phone],
            [
                'name' => 'Test Customer',
                'raw_phone' => $phone,
            ]
        );

        return WhatsAppConversation::create([
            'contact_id' => $contact->id,
            'channel' => $channel,
            'status' => 'open',
            'unread_count' => 0,
            'assigned_user_id' => null,
            'last_message_at' => now(),
        ]);
    }

}
