<?php

namespace Tests\Unit;

use App\Models\UserType;
use App\Models\WhatsAppMessage;
use App\Services\WhatCrmOutboundMessageService;
use Illuminate\Support\Facades\Http;
use Tests\Support\OperationsWhatsAppTestCase;

class OperationsWhatsAppOutboundTest extends OperationsWhatsAppTestCase
{
    public function test_operations_message_uses_operations_credentials(): void
    {
        $conversation = $this->openWindow('9876543216');
        $employee = $this->createTestUser(
            UserType::OPERATIONS_EXECUTIVE,
            'Operations Sender'
        );

        $this->fakeProvider(fn () => Http::response([
                'success' => true,
                'metaResponse' => [
                    'messages' => [
                        [
                            'id' => 'wamid.OPS-001',
                            'message_status' => 'accepted',
                        ],
                    ],
                ],
            ], 200));

        $result = app(WhatCrmOutboundMessageService::class)
            ->sendMessage([
                'number' => '9876543216',
                'name' => 'Operations Customer',
                'message_type' => 'text',
                'message' => 'Your voucher is ready.',
                'agent_user_id' => $employee->id,
                'conversation_id' => $conversation->id,
            ], 'operations');

        $this->assertTrue($result['success']);
        $this->assertSame($conversation->id, $result['conversation_id']);

        Http::assertSent(function ($request) {
            return str_starts_with(
                $request->url(),
                'https://ops.example.test/api/v1/send-message'
            )
            && str_contains(
                $request->url(),
                'token=ops-send-test-token'
            )
            && !str_contains(
                $request->url(),
                'sales-send-test-token'
            )
            && $request->data()['messageObject']['text']['body']
                === 'Your voucher is ready.';
        });

        $this->assertDatabaseHas('whatsapp_messages', [
            'provider_message_id' => 'operations:wamid.OPS-001',
            'sender_user_id' => $employee->id,
            'direction' => 'outgoing',
            'body' => 'Your voucher is ready.',
        ]);

        $this->assertDatabaseHas('whatsapp_conversations', [
            'channel' => 'operations',
            'assigned_user_id' => null,
        ]);

        $this->assertNull($conversation->fresh()->lead_id);
    }

    public function test_provider_failure_does_not_create_sent_message(): void
    {
        $conversation = $this->openWindow('9876543217');
        $employee = $this->createTestUser(
            UserType::OPERATIONS_EXECUTIVE,
            'Operations Sender'
        );

        $this->fakeProvider(fn () => Http::response([
                'success' => false,
                'message' => 'Provider unavailable',
            ], 500));

        $result = app(WhatCrmOutboundMessageService::class)
            ->sendMessage([
                'number' => '9876543217',
                'message_type' => 'text',
                'message' => 'Test failure message',
                'agent_user_id' => $employee->id,
                'conversation_id' => $conversation->id,
            ], 'operations');

        $this->assertFalse($result['success']);
        Http::assertSentCount(1);
        $this->assertSame(0, $conversation->messages()->where('direction', 'outgoing')->count());
    }

   public function test_second_operations_employee_is_recorded_as_sender(): void
{
    $conversation = $this->openWindow('9876543220');
    $employee = $this->createTestUser(
        UserType::OPERATIONS_EXECUTIVE,
        'Second Operations Sender'
    );

    $this->fakeProvider(fn () => Http::response([
            'success' => true,
            'metaResponse' => [
                'messages' => [
                    ['id' => 'wamid.OPS-002'],
                ],
            ],
        ], 200));

    app(WhatCrmOutboundMessageService::class)
        ->sendMessage([
            'number' => '9876543220',
            'message_type' => 'text',
            'message' => 'Operations team reply',
            'agent_user_id' => $employee->id,
            'conversation_id' => $conversation->id,
        ], 'operations');

    $this->assertDatabaseHas('whatsapp_messages', [
        'provider_message_id' => 'operations:wamid.OPS-002',
        'sender_user_id' => $employee->id,
        'direction' => 'outgoing',
    ]);
}

    public function test_invalid_channel_is_rejected_before_provider_call(): void
    {
        Http::fake();

        $this->expectException(
            \InvalidArgumentException::class
        );

        try {
            app(WhatCrmOutboundMessageService::class)
                ->sendMessage([
                    'number' => '9876543219',
                    'message_type' => 'text',
                    'message' => 'Should not send',
                ], 'unknown');
        } finally {
            Http::assertNothingSent();
        }
    }
}
