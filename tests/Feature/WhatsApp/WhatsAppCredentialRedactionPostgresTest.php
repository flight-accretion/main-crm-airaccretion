<?php

namespace Tests\Feature\WhatsApp;

use App\Models\UserType;
use App\Models\WhatsAppConversation;
use App\Services\WhatCrmOutboundMessageService;
use App\Support\SafeLogContext;
use App\Support\SecretRedactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\OperationsWhatsAppTestCase;

/**
 * Phase 2B: WhatCRM credentials must never be persisted, logged or returned,
 * while provider request formats stay exactly as before.
 * Isolated QA PostgreSQL; fake providers only; every test rolls back.
 */
class WhatsAppCredentialRedactionPostgresTest extends OperationsWhatsAppTestCase
{
    private const SALES_SEND = 'SALES-SEND-SECRET-7Q9xK2';
    private const SALES_TEMPLATE = 'SALES-TEMPLATE-SECRET-3K1pW8';
    private const OPS_SEND = 'OPS-SEND-SECRET-5Z2mR4';
    private const SALES_INBOUND = 'SALES-INBOUND-SECRET-9T6vB1';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'whatcrm.token' => self::SALES_INBOUND,
            'whatcrm.send_message_url' => 'https://sales.example.test/api/v1/send-message',
            'whatcrm.send_message_token' => self::SALES_SEND,
            'whatcrm.template_message_url' => 'https://sales.example.test/api/v1/send_templet',
            'whatcrm.template_message_token' => self::SALES_TEMPLATE,
            'operations_whatcrm.send_message_token' => self::OPS_SEND,
        ]);
    }

    public function test_message_serialization_hides_existing_provider_payload(): void
    {
        $message = new \App\Models\WhatsAppMessage([
            'body' => 'Visible message',
            'raw_payload' => ['token' => self::SALES_SEND, 'media' => ['id' => 'synthetic-media']],
        ]);

        $this->assertArrayNotHasKey('raw_payload', $message->toArray());
        $this->assertStringNotContainsString(self::SALES_SEND, $message->toJson());
        $this->assertSame('Visible message', $message->toArray()['body']);
        $this->assertSame('synthetic-media', $message->raw_payload['media']['id']);
    }

    private function assertNoSecret(string $haystack, string $where): void
    {
        foreach ([self::SALES_SEND, self::SALES_TEMPLATE, self::OPS_SEND, self::SALES_INBOUND] as $secret) {
            $this->assertStringNotContainsString($secret, $haystack, "Credential leaked in {$where}.");
        }
    }

    private function storedPayloads(): string
    {
        return (string) DB::table('whatsapp_messages')->pluck('raw_payload')->implode("\n");
    }

    /** Provider responses that echo credentials back (worst case). */
    private function echoingResponse(string $token, string $id): array
    {
        return [
            'success' => true,
            'token' => $token,
            'request' => ['url' => 'https://sales.example.test/api/v1/send-message?token=' . $token],
            'metaResponse' => ['messages' => [['id' => $id, 'message_status' => 'accepted']]],
        ];
    }

    public function test_sales_inbox_text_send_keeps_request_format_and_never_persists_or_returns_the_token(): void
    {
        $sales = $this->openWindow('919876543271');
        $sales->update(['channel' => 'sales']);
        $agent = $this->createTestUser(UserType::SALES_EXECUTIVE, 'Redaction Sales Agent');
        $sales->update(['assigned_user_id' => $agent->id]);

        Http::swap(new Factory());
        Http::fake(fn () => Http::response($this->echoingResponse(self::SALES_SEND, 'wamid.redact-sales')));

        $response = $this->actingAs($agent)->postJson(route('admin.whatsapp.send', $sales), [
            'message' => 'Synthetic Sales response',
        ])->assertOk();

        // Provider request format unchanged: token still travels in the query string.
        Http::assertSent(fn ($request) => str_contains($request->url(), 'token=' . self::SALES_SEND));
        $this->assertNoSecret($response->getContent(), 'Sales inbox response');
        $this->assertNoSecret($this->storedPayloads(), 'whatsapp_messages.raw_payload');
        $this->assertDatabaseHas('whatsapp_messages', ['provider_message_id' => 'wamid.redact-sales', 'direction' => 'outgoing']);
    }

    public function test_sales_template_send_keeps_token_in_request_but_stores_redacted_audit_fields(): void
    {
        Http::swap(new Factory());
        Http::fake(fn () => Http::response($this->echoingResponse(self::SALES_TEMPLATE, 'wamid.redact-template')));

        $result = app(WhatCrmOutboundMessageService::class)->sendTemplate([
            'number' => '9876543272', 'template_name' => 'booking_confirmation', 'body_values' => ['QA'],
        ]);

        Http::assertSent(function ($request) {
            return ($request->data()['token'] ?? null) === self::SALES_TEMPLATE
                && $request->hasHeader('Authorization', 'Bearer ' . self::SALES_TEMPLATE);
        });
        $this->assertTrue($result['success']);
        $this->assertNoSecret(json_encode($result), 'sendTemplate() result');
        $this->assertNoSecret($this->storedPayloads(), 'whatsapp_messages.raw_payload');

        $stored = json_decode(DB::table('whatsapp_messages')->where('provider_message_id', 'wamid.redact-template')->value('raw_payload'), true);
        $this->assertSame('[redacted]', $stored['whatcrm_request']['token']);
        $this->assertSame('booking_confirmation', $stored['whatcrm_request']['templetName']);
        $this->assertSame('+919876543272', $stored['whatcrm_request']['sendTo']);
        $this->assertSame('booking_confirmation', $stored['template_name']);
    }

    public function test_operations_send_never_persists_or_returns_the_token(): void
    {
        $conversation = $this->openWindow('+919876543273');
        $operator = $this->createTestUser(UserType::OPERATIONS_EXECUTIVE, 'Redaction Operator');
        $this->fakeProvider(fn () => Http::response($this->echoingResponse(self::OPS_SEND, 'wamid.redact-ops')));

        $response = $this->actingAs($operator)->postJson(route('admin.operations-whatsapp.send', $conversation), [
            'request_id' => (string) Str::uuid(), 'message' => 'Synthetic Operations response',
        ])->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'token=' . self::OPS_SEND));
        $this->assertNoSecret($response->getContent(), 'Operations inbox response');
        $this->assertNoSecret($this->storedPayloads(), 'whatsapp_messages.raw_payload');
        $this->assertNoSecret((string) DB::table('operations_whatsapp_reply_attempts')->pluck('result')->implode("\n"), 'reply attempts');
    }

    public function test_sales_send_api_response_does_not_return_credentials(): void
    {
        $this->openWindow('919876543274')->update(['channel' => 'sales']);
        Http::swap(new Factory());
        Http::fake(fn () => Http::response($this->echoingResponse(self::SALES_SEND, 'wamid.redact-api')));

        $response = $this->postJson(route('api.whatcrm.send-message.store'), [
            'number' => '919876543274', 'message' => 'Synthetic API message',
        ], ['token' => self::SALES_INBOUND]);

        $response->assertOk();
        $this->assertNoSecret($response->getContent(), 'send-message API response');
        $this->assertNoSecret($this->storedPayloads(), 'whatsapp_messages.raw_payload');
    }

    public function test_connection_errors_never_write_the_token_bearing_url_to_logs(): void
    {
        $leak = 'cURL error 28: Operation timed out (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for '
            . 'https://sales.example.test/api/v1/send-message?token=' . self::SALES_SEND;

        $this->assertNoSecret(json_encode(SafeLogContext::exception(new \RuntimeException($leak))), 'SafeLogContext::exception');
        $this->assertNoSecret(SecretRedactor::message(new \RuntimeException($leak)), 'SecretRedactor::message');
        $this->assertNoSecret(SecretRedactor::string('Authorization: Bearer ' . self::SALES_TEMPLATE), 'bearer header');
        $this->assertNoSecret(SecretRedactor::string('provider said ' . self::OPS_SEND . ' is invalid'), 'configured secret value');
        $this->assertStringContainsString('send-message?token=[redacted]', SecretRedactor::message(new \RuntimeException($leak)));

        if (!Schema::hasTable('review_conversations')) {
            $this->markTestIncomplete('review_conversations table not present in the QA schema.');
        }
        Http::swap(new Factory());
        Http::fake(fn () => throw new ConnectionException($leak));
        Log::spy();

        $this->openWindow('919876543275')->update(['channel' => 'sales']);
        $review = \App\Models\ReviewConversation::forceCreate([
            'id' => (string) Str::uuid(), 'customer_phone' => '919876543275', 'status' => 'pending',
            'lead_id' => DB::table('leads')->value('id'),
        ]);
        $this->assertFalse(app(\App\Services\Review\ReviewWhatsAppService::class)->sendText($review, 'Synthetic review link'));

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            $this->assertNoSecret($message . json_encode($context), 'review send failure log');
            return true;
        });
    }
}
