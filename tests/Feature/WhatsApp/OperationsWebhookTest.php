<?php

namespace Tests\Feature\WhatsApp;

use App\Models\WhatsAppConversation;
use Illuminate\Support\Facades\DB;
use Tests\Support\OperationsWhatsAppTestCase;

class OperationsWebhookTest extends OperationsWhatsAppTestCase
{
    private function endpoint(): string
    {
        return route('api.operations.whatcrm.messages.store');
    }

    private function payload(): array
    {
        return [
            'number' => '9876543210',
            'name' => 'Operations Customer',
            'message' => 'Please share my ride voucher.',
        ];
    }

    public function test_valid_webhook_stores_operations_message(): void
    {
        $leads = DB::table('leads')->count();
        $followups = DB::table('lead_followups')->count();
        $this->withHeaders([
            'token' => 'ops-webhook-test-secret',
        ])->postJson(
            $this->endpoint(),
            $this->payload()
        )->assertCreated()
         ->assertJsonPath('success', true);

        $this->assertDatabaseHas('whatsapp_conversations', [
            'channel' => 'operations',
            'assigned_user_id' => null,
            'unread_count' => 1,
        ]);

        $this->assertDatabaseHas('whatsapp_messages', [
            'direction' => 'incoming',
            'sender_type' => 'customer',
            'body' => 'Please share my ride voucher.',
        ]);

        // Operations webhook must not create Sales records.
        $this->assertDatabaseCount('leads', $leads);
        $this->assertDatabaseCount('lead_followups', $followups);
    }

    public function test_repeated_provider_message_id_does_not_create_another_message_or_unread(): void
    {
        $payload = $this->payload() + ['message_id' => 'synthetic-stable-message-id'];
        $this->withHeader('token', 'ops-webhook-test-secret');
        $first = $this->postJson($this->endpoint(), $payload)->assertCreated();
        $this->postJson($this->endpoint(), $payload)->assertOk()
            ->assertJsonPath('duplicate', true)->assertJsonPath('message_id', $first->json('message_id'));

        $conversation = WhatsAppConversation::findOrFail($first->json('conversation_id'));
        $this->assertSame(1, $conversation->messages()->count());
        $this->assertSame(1, $conversation->unread_count);
    }

    public function test_invalid_token_is_rejected(): void
    {
        $this->withHeaders([
            'token' => 'wrong-token',
        ])->postJson(
            $this->endpoint(),
            $this->payload()
        )->assertUnauthorized();

        $this->assertDatabaseCount('whatsapp_messages', 0);
    }

    public function test_missing_token_is_rejected(): void
    {
        $this->postJson(
            $this->endpoint(),
            $this->payload()
        )->assertUnauthorized();

        $this->assertDatabaseCount('whatsapp_messages', 0);
    }

    public function test_sales_token_cannot_access_operations_webhook(): void
    {
        $this->withHeaders([
            'token' => 'sales-send-test-token',
        ])->postJson(
            $this->endpoint(),
            $this->payload()
        )->assertUnauthorized();
    }

    public function test_sales_and_operations_conversations_are_separate(): void
    {
        $sales = $this->createTestConversation(
            '9876543210',
            'sales'
        );

        $this->withHeaders([
            'token' => 'ops-webhook-test-secret',
        ])->postJson(
            $this->endpoint(),
            $this->payload()
        )->assertCreated();

        $operations = WhatsAppConversation::query()
            ->where('channel', 'operations')
            ->firstOrFail();

        $this->assertNotEquals(
            $sales->id,
            $operations->id
        );

        $this->assertSame(
            $sales->contact_id,
            $operations->contact_id
        );

        $this->assertDatabaseCount('whatsapp_conversations', 2);

        $this->assertSame(
            0,
            (int) $sales->fresh()->unread_count
        );
    }

    public function test_repeated_idless_messages_are_not_silently_discarded(): void
    {
        $headers = ['token' => 'ops-webhook-test-secret'];

        $this->withHeaders($headers)
            ->postJson($this->endpoint(), $this->payload())
            ->assertCreated();

        $this->withHeaders($headers)
            ->postJson($this->endpoint(), $this->payload())
            ->assertCreated();

        // Current WhatCRM Flow has no stable message ID.
        $this->assertDatabaseCount('whatsapp_messages', 2);

        $this->assertSame(
            2,
            (int) DB::table('whatsapp_conversations')
                ->where('channel', 'operations')
                ->value('unread_count')
        );
    }
}
