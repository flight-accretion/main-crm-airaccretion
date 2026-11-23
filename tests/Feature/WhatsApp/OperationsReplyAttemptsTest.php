<?php

namespace Tests\Feature\WhatsApp;

use App\Models\UserType;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\OperationsWhatsAppTestCase;

class OperationsReplyAttemptsTest extends OperationsWhatsAppTestCase
{
    public function test_retries_and_cross_operator_request_id_collision_do_not_resend(): void
    {
        $operator = $this->createTestUser(UserType::OPERATIONS_EXECUTIVE, 'QA Operator');
        $manager = $this->createTestUser(UserType::OPERATIONS_MANAGER, 'QA Manager');
        $conversation = $this->openWindow('9876543230');
        $url = route('admin.operations-whatsapp.send', $conversation);
        $payload = ['message' => 'First QA reply', 'request_id' => (string) Str::uuid()];
        $this->fakeProvider(fn () => Http::response([
            'success' => true,
            'metaResponse' => ['messages' => [['id' => 'wamid.wave6.reply']]],
        ]));

        $first = $this->actingAs($operator)->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('crm_message_id', $first->json('crm_message_id'));
        $this->postJson($url, array_replace($payload, ['message' => 'Different reply']))->assertStatus(409);
        $this->actingAs($manager)->postJson($url, $payload)->assertStatus(409);
        $this->assertSame($operator->id, $conversation->messages()->where('direction', 'outgoing')->sole()->sender_user_id);
        Http::assertSentCount(1);
    }

    public function test_ambiguous_provider_failure_is_not_resent_or_logged_as_sent(): void
    {
        $conversation = $this->openWindow('9876543231');
        $this->actingAs($this->createTestUser(UserType::OWNER, 'QA Owner'));
        $url = route('admin.operations-whatsapp.send', $conversation);
        $payload = ['message' => 'Synthetic timeout', 'request_id' => (string) Str::uuid()];
        $this->fakeProvider(fn () => Http::response(['private_provider_value' => 'synthetic private value'], 500));

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson($url, $payload)->assertStatus(409)
                ->assertJsonPath('code', 'OPERATIONS_REPLY_UNCONFIRMED')
                ->assertDontSee('synthetic private value');
        }
        $this->assertSame(0, $conversation->messages()->where('direction', 'outgoing')->count());
        Http::assertSentCount(1);
    }

    public function test_expired_window_cannot_send_and_a_new_inbound_message_reopens_it(): void
    {
        $conversation = $this->openWindow('9876543232');
        $conversation->messages()->update(['message_at' => now()->subHours(25)]);
        $operator = $this->createTestUser(UserType::OPERATIONS_MANAGER, 'QA Manager');
        $url = route('admin.operations-whatsapp.send', $conversation);
        $this->actingAs($operator)->postJson($url, [
            'request_id' => (string) Str::uuid(), 'message' => 'Synthetic reply',
        ])->assertStatus(422)->assertJsonPath('code', 'CUSTOMER_WINDOW_CLOSED');
        Http::assertNothingSent();

        $this->withHeader('token', 'ops-webhook-test-secret')->postJson(
            route('api.operations.whatcrm.messages.store'),
            ['number' => '9876543232', 'message' => 'Synthetic follow-up question']
        )->assertCreated();
        $this->fakeProvider(fn () => Http::response(['success' => true]));
        $this->actingAs($operator)->postJson($url, [
            'request_id' => (string) Str::uuid(), 'message' => 'Synthetic reply',
        ])->assertOk();
        Http::assertSentCount(1);
    }
}
