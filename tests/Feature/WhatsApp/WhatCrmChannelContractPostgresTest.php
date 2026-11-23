<?php

namespace Tests\Feature\WhatsApp;

use App\Models\UserType;
use App\Models\WhatsAppConversation;
use App\Services\WhatsApp\CustomerServiceWindow;
use Carbon\Carbon;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\OperationsWhatsAppTestCase;

class WhatCrmChannelContractPostgresTest extends OperationsWhatsAppTestCase
{
    private function inbound(string $channel, array $payload)
    {
        config(['whatcrm.token' => 'synthetic-sales-inbound-token']);

        return $this->postJson(
            route($channel === 'sales' ? 'api.whatcrm.messages.store' : 'api.operations.whatcrm.messages.store'),
            $payload,
            ['token' => $channel === 'sales' ? 'synthetic-sales-inbound-token' : 'ops-webhook-test-secret']
        );
    }

    public function test_three_field_payloads_record_separate_idless_receipts_on_both_channels(): void
    {
        $data = ['name' => 'QA Automation Sender', 'message' => 'Synthetic itinerary question', 'number' => '+91 98765 43236'];
        Carbon::setTestNow(now()->startOfSecond());
        $sales = WhatsAppConversation::findOrFail($this->inbound('sales', $data)->assertCreated()->json('conversation_id'));
        $operations = WhatsAppConversation::findOrFail($this->inbound('operations', $data)->assertCreated()->json('conversation_id'));
        $this->assertNotSame($sales->id, $operations->id);
        $this->assertSame('sales', $sales->channel);
        $this->assertSame('operations', $operations->channel);
        $this->assertNull($operations->assigned_user_id);
        $this->assertNull($operations->lead_id);

        $window = app(CustomerServiceWindow::class);
        Carbon::setTestNow(now()->addHours(25));
        $this->inbound('sales', $data)->assertCreated()->assertJsonPath('conversation_id', $sales->id);
        $this->assertTrue($window->status($sales)['open']);
        $this->assertFalse($window->status($operations)['open']);
        Carbon::setTestNow(now()->addSecond());
        $this->inbound('operations', $data)->assertCreated()->assertJsonPath('conversation_id', $operations->id);
        $this->assertTrue($window->status($operations)['open']);

        foreach ([$sales, $operations] as $conversation) {
            $this->assertSame($data['name'], $conversation->contact->name);
            $this->assertSame('9876543236', $conversation->contact->normalized_phone);
            $messages = $conversation->messages()->orderBy('created_at')->get();
            $this->assertCount(2, $messages);
            $this->assertSame([$data['message'], $data['message']], $messages->pluck('body')->all());
            $this->assertSame([null, null], $messages->pluck('provider_message_id')->all());
            $this->assertTrue($messages[0]->created_at->lt($messages[1]->created_at));
            $this->assertSame(2, $conversation->fresh()->unread_count);
        }
    }

    public function test_operations_reply_preserves_the_country_code_from_the_webhook(): void
    {
        $this->assertOperationsReplyRecipient('+44 7700 900123', '447700900123');
    }

    public function test_operations_reply_preserves_an_explicit_international_number_with_ten_digits(): void
    {
        $this->assertOperationsReplyRecipient('+47 0000 1234', '4700001234');
    }

    private function assertOperationsReplyRecipient(string $number, string $expectedRecipient): void
    {
        $data = ['name' => 'QA International Sender', 'message' => 'Synthetic ride question', 'number' => $number];
        $conversation = $this->inbound('operations', $data)->assertCreated()->json('conversation_id');
        $operator = $this->createTestUser(UserType::OPERATIONS_EXECUTIVE, 'QA International Operator');
        $this->fakeProvider(fn () => Http::response([
            'success' => true,
            'metaResponse' => ['messages' => [['id' => 'wamid.qa-international']]],
        ]));

        $reply = $this->actingAs($operator)->postJson(route('admin.operations-whatsapp.send', $conversation), [
            'request_id' => (string) Str::uuid(), 'message' => 'Synthetic Operations response',
        ])->assertOk();

        Http::assertSentCount(1);
        $this->assertSame($expectedRecipient, Http::recorded()->first()[0]->data()['messageObject']['to']);
        $this->assertDatabaseHas('whatsapp_messages', [
            'id' => $reply->json('crm_message_id'), 'conversation_id' => $conversation,
            'sender_user_id' => $operator->id, 'direction' => 'outgoing',
        ]);
    }

    public function test_operations_country_codes_with_matching_suffixes_do_not_share_a_thread(): void
    {
        $data = ['name' => 'QA International Sender', 'message' => 'Same text', 'number' => '+44 7700 900124'];
        $foreign = $this->inbound('operations', $data)->assertCreated()->json('conversation_id');
        $local = $this->inbound('operations', array_replace($data, ['number' => '+91 7700 900124']))
            ->assertCreated()->json('conversation_id');

        $this->assertNotSame($foreign, $local);
        $this->assertSame(1, WhatsAppConversation::findOrFail($foreign)->messages()->count());
        $this->assertSame(1, WhatsAppConversation::findOrFail($local)->messages()->count());
        $this->inbound('operations', $data)->assertCreated()->assertJsonPath('conversation_id', $foreign);
    }

    public function test_legacy_operations_history_is_reused_even_if_sales_updates_the_shared_contact(): void
    {
        $legacy = $this->createTestConversation('7700900125');
        $data = ['name' => 'QA Legacy Sender', 'message' => 'Existing receipt', 'number' => '+44 7700 900125'];
        $original = $legacy->messages()->create([
            'direction' => 'incoming', 'sender_type' => 'customer', 'body' => $data['message'],
            'raw_payload' => $data, 'message_at' => now()->subMinute(),
        ]);
        $this->inbound('sales', array_replace($data, ['number' => '+91 7700 900125']))->assertCreated();
        $this->assertSame('+91 7700 900125', $legacy->contact()->firstOrFail()->raw_phone);
        $this->inbound('operations', $data)->assertCreated()->assertJsonPath('conversation_id', $legacy->id);

        $operator = $this->createTestUser(UserType::OPERATIONS_MANAGER, 'QA Legacy Operator');
        $this->fakeProvider(fn () => Http::response(['success' => true]));
        $this->actingAs($operator)->postJson(route('admin.operations-whatsapp.send', $legacy), [
            'request_id' => (string) Str::uuid(), 'message' => 'Synthetic legacy reply',
        ])->assertOk();
        Http::assertSentCount(1);
        $this->assertSame('447700900125', Http::recorded()->first()[0]->data()['messageObject']['to']);
        $this->assertSame($data, $original->fresh()->raw_payload);
        $this->assertSame($operator->id, $legacy->messages()->where('direction', 'outgoing')->sole()->sender_user_id);
    }

    public function test_sales_reply_uses_the_sales_sender_and_cannot_write_to_operations(): void
    {
        $data = ['name' => 'QA Sales Sender', 'message' => 'Synthetic Sales question', 'number' => '+91 98765 43237'];
        $sales = WhatsAppConversation::findOrFail($this->inbound('sales', $data)->assertCreated()->json('conversation_id'));
        $operations = $this->inbound('operations', $data)->assertCreated()->json('conversation_id');
        $agent = $this->createTestUser(UserType::SALES_EXECUTIVE, 'QA Sales Agent');
        $sales->update(['assigned_user_id' => $agent->id]);

        Http::swap(new Factory());
        Http::fake(function ($request) {
            $this->assertSame('sales.example.test', parse_url($request->url(), PHP_URL_HOST));
            $this->assertSame('/api/v1/send-message', parse_url($request->url(), PHP_URL_PATH));

            return Http::response(['success' => true, 'metaResponse' => ['messages' => [['id' => 'wamid.qa-sales']]]]);
        });

        $this->actingAs($agent)->postJson(route('admin.whatsapp.send', $sales), [
            'message' => 'Synthetic Sales response',
        ])->assertOk();
        $this->postJson(route('admin.operations-whatsapp.send', $operations), [
            'request_id' => (string) Str::uuid(), 'message' => 'Synthetic unauthorized response',
        ])->assertForbidden();

        Http::assertSentCount(1);
        $this->assertSame('919876543237', Http::recorded()->first()[0]->data()['messageObject']['to']);
        $this->assertDatabaseHas('whatsapp_messages', [
            'conversation_id' => $sales->id, 'direction' => 'outgoing',
            'sender_user_id' => $agent->id, 'provider_message_id' => 'wamid.qa-sales',
        ]);
    }

    public function test_operations_cannot_use_sales_template_endpoints(): void
    {
        config(['whatcrm.token' => 'synthetic-sales-inbound-token']);
        $this->actingAs($this->createTestUser(UserType::OPERATIONS_EXECUTIVE, 'QA Operations Operator'))
            ->postJson(route('admin.msg91.templates.create'), [])->assertForbidden();
        $this->postJson(route('api.whatcrm.send-message.store'), [
            'number' => '9876543236', 'message' => 'Synthetic unauthorized message',
        ], ['token' => 'ops-webhook-test-secret'])->assertUnauthorized();
        Http::assertNothingSent();
    }
}
