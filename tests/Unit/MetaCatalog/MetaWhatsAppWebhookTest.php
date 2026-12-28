<?php

namespace Tests\Unit\MetaCatalog;

use App\Models\MetaCatalogProduct;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatsAppDeterministicRouterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Knowledge\KnowledgeSqliteTestCase;

/**
 * Meta WhatsApp webhook: disabled by default, verify-token handshake,
 * signature check, Sales-number scoping, idempotent status reconciliation
 * without AI replies, optional inbound ingestion de-duplicated by wamid, and
 * catalog orders handed to a person as buying intent only.
 */
class MetaWhatsAppWebhookTest extends KnowledgeSqliteTestCase
{
    private const SECRET = 'test-app-secret';

    private const PHONE_NUMBER_ID = '109876543210987';

    protected function setUp(): void
    {
        parent::setUp();

        require_once database_path('migrations/2026_12_27_100000_add_meta_catalog_messaging.php');
        (new \AddMetaCatalogMessaging())->up();

        $this->createReadyAiSetting('Reply for Accretion Aviation.', 4, 20);
        config()->set('meta_whatsapp.webhook_enabled', true);
        config()->set('meta_whatsapp.app_secret', self::SECRET);
        config()->set('meta_whatsapp.webhook_verify_token', 'verify-me');
        config()->set('meta_whatsapp.sales_phone_number_id', self::PHONE_NUMBER_ID);
        config()->set('meta_catalog.catalog_id', '1843230583459016');
        Http::fake(fn () => Http::response(['error' => 'unexpected outbound call'], 599));
    }

    public function test_disabled_webhook_answers_not_found(): void
    {
        config()->set('meta_whatsapp.webhook_enabled', false);

        $this->get('/api/meta/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=123')->assertNotFound();
        $this->postSigned($this->statusPayload('wamid.X', 'delivered'))->assertNotFound();
    }

    public function test_subscription_handshake_requires_the_verify_token(): void
    {
        $this->get('/api/meta/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=4711')
            ->assertOk()->assertSee('4711', false);
        $this->get('/api/meta/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=4711')->assertForbidden();
    }

    public function test_unsigned_or_wrongly_signed_events_are_rejected(): void
    {
        $body = json_encode($this->statusPayload('wamid.X', 'delivered'));

        $this->call('POST', '/api/meta/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertForbidden();
        $this->call('POST', '/api/meta/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'another-secret'),
        ], $body)->assertForbidden();
        $this->assertSame(0, DB::table('meta_whatsapp_webhook_events')->count());
    }

    public function test_status_callbacks_advance_delivery_once_and_never_trigger_ai(): void
    {
        [$message, $batch] = $this->catalogDelivery('wamid.CAT-1');

        $this->postSigned($this->statusPayload('wamid.CAT-1', 'sent'))->assertOk();
        $this->postSigned($this->statusPayload('wamid.CAT-1', 'delivered'))->assertOk();
        $this->postSigned($this->statusPayload('wamid.CAT-1', 'delivered'))->assertOk(); // redelivery
        $this->postSigned($this->statusPayload('wamid.CAT-1', 'sent', 1700000000))->assertOk(); // late, out of order

        $this->assertSame('delivered', $message->fresh()->provider_status);
        $this->assertSame('delivered', $batch->fresh()->catalog_delivery_status);
        $this->postSigned($this->statusPayload('wamid.CAT-1', 'read'))->assertOk();
        $this->assertSame('read', $batch->fresh()->catalog_delivery_status);
        $this->postSigned($this->statusPayload('wamid.CAT-1', 'failed', 1800000000))->assertOk();
        $this->assertSame('read', $batch->fresh()->catalog_delivery_status, 'A read message never becomes failed.');

        $this->assertSame(5, DB::table('meta_whatsapp_webhook_events')->where('kind', 'status')->count(), 'Five distinct events; the redelivered one is recorded once.');
        $this->assertSame(1, WhatsAppAiReplyBatch::count(), 'Status callbacks create no AI reply batch.');
        Http::assertNothingSent();
    }

    public function test_failed_status_is_recorded_for_an_undelivered_message(): void
    {
        [, $batch] = $this->catalogDelivery('wamid.CAT-2');

        $this->postSigned($this->statusPayload('wamid.CAT-2', 'failed', null, 131026))->assertOk();

        $this->assertSame('failed', $batch->fresh()->catalog_delivery_status);
        $this->assertSame('131026', json_decode(DB::table('meta_whatsapp_webhook_events')->value('payload'), true)['error_code']);
    }

    public function test_events_for_other_numbers_are_ignored(): void
    {
        [$message] = $this->catalogDelivery('wamid.CAT-3');
        $payload = $this->statusPayload('wamid.CAT-3', 'read');
        $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '555555555555555';

        $this->postSigned($payload)->assertOk()->assertJsonPath('outcomes.other_number', 1);

        $this->assertSame('accepted', $message->fresh()->provider_status);
        $this->assertSame(0, DB::table('meta_whatsapp_webhook_events')->count());
    }

    public function test_status_for_a_whatcrm_message_is_left_alone(): void
    {
        $this->postSigned($this->statusPayload('wamid.UNKNOWN', 'delivered'))->assertOk()->assertJsonPath('outcomes.unknown_message', 1);
    }

    public function test_inbound_messages_are_not_ingested_while_whatcrm_is_the_inbound_source(): void
    {
        $this->postSigned($this->inboundPayload('wamid.IN-A', 'text', ['text' => ['body' => 'Hello']]))->assertOk()->assertJsonPath('outcomes.ignored', 1);

        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertSame(0, WhatsAppAiReplyBatch::count());
    }

    public function test_enabled_inbound_ingestion_is_deduplicated_against_the_whatcrm_copy(): void
    {
        config()->set('meta_whatsapp.webhook_inbound_enabled', true);

        // WhatCRM delivered the same customer message first.
        app(WhatCrmMessageIngestionService::class)->process([
            'message_id' => 'wamid.IN-B', 'number' => '+91 98765 43219', 'message' => 'Hello',
            'message_type' => 'text', 'direction' => 'incoming', 'message_at' => now()->toIso8601String(),
        ]);

        $this->postSigned($this->inboundPayload('wamid.IN-B', 'text', ['text' => ['body' => 'Hello']]))->assertOk()->assertJsonPath('outcomes.duplicate_inbound', 1);
        $this->postSigned($this->inboundPayload('wamid.IN-B', 'text', ['text' => ['body' => 'Hello']]))->assertOk()->assertJsonPath('outcomes.duplicate', 1);

        $this->assertSame(1, WhatsAppMessage::where('provider_message_id', 'wamid.IN-B')->count());
        $this->assertSame(1, WhatsAppAiReplyBatch::count(), 'One logical AI reply for the one customer message.');
    }

    public function test_catalog_order_is_buying_intent_and_hands_off_to_a_person(): void
    {
        config()->set('meta_whatsapp.webhook_inbound_enabled', true);
        MetaCatalogProduct::query()->create([
            'catalog_id' => '1843230583459016', 'retailer_id' => 'bay-star-goa-yacht', 'name' => 'Bay Star Yacht in Goa',
            'content_hash' => str_repeat('a', 64), 'first_seen_at' => now(), 'last_seen_at' => now(), 'mapping_status' => 'mapped',
        ]);

        $this->postSigned($this->inboundPayload('wamid.ORDER-1', 'order', ['order' => [
            'catalog_id' => '1843230583459016',
            'text' => 'For 6 people',
            'product_items' => [['product_retailer_id' => 'bay-star-goa-yacht', 'quantity' => 1, 'item_price' => 12000, 'currency' => 'INR']],
        ]]))->assertOk()->assertJsonPath('outcomes.ingested', 1);

        $message = WhatsAppMessage::where('provider_message_id', 'wamid.ORDER-1')->firstOrFail();
        $this->assertSame('order', $message->message_type);
        $this->assertStringContainsString('Bay Star Yacht in Goa × 1', $message->body);
        $this->assertStringContainsString('not a confirmed booking or payment', $message->body);
        $this->assertStringContainsString('For 6 people', $message->body);

        $conversation = WhatsAppConversation::findOrFail($message->conversation_id);
        $this->assertSame('HUMAN', $conversation->conversation_owner);
        $this->assertSame('catalog_order_intent', $conversation->handoff_reason);
        $this->assertSame(0, WhatsAppAiReplyBatch::where('conversation_id', $conversation->id)->where('status', 'sent')->count());
    }

    public function test_whatcrm_forwarded_order_without_text_is_described(): void
    {
        $result = app(WhatCrmMessageIngestionService::class)->process([
            'message_id' => 'wamid.ORDER-2', 'number' => '+91 98765 43219', 'message_type' => 'order', 'direction' => 'incoming',
            'messageObject' => ['type' => 'order', 'order' => ['product_items' => [['product_retailer_id' => 'unknown-item', 'quantity' => 2]]]],
            'message_at' => now()->toIso8601String(),
        ]);

        $message = WhatsAppMessage::findOrFail($result['message_id']);
        $this->assertStringContainsString('Catalog item × 2', $message->body);
        $this->assertSame('catalog_order_intent', WhatsAppConversation::findOrFail($result['conversation_id'])->handoff_reason);
    }

    public function test_router_treats_order_type_as_handoff_and_text_as_before(): void
    {
        $router = app(WhatsAppDeterministicRouterService::class);

        $this->assertSame(['catalog_order_intent', 'P2'], array_values(array_intersect_key($router->route('', [], 'order'), ['reason' => 1, 'priority' => 1])));
        $this->assertFalse($router->route('order a yacht for tomorrow', [], 'text')['handoff']);
        $this->assertTrue($router->route('urgent air ambulance needed', [])['handoff'], 'Existing urgent routing is unchanged.');
    }

    // ------------------------------------------------------------------

    private function catalogDelivery(string $wamid): array
    {
        $result = app(WhatCrmMessageIngestionService::class)->process([
            'message_id' => 'wamid.CUSTOMER-'.Str::random(4), 'number' => '+91 98765 43219', 'message' => 'Hi',
            'message_type' => 'text', 'direction' => 'incoming', 'message_at' => now()->toIso8601String(),
        ]);
        WhatsAppAiReplyBatch::query()->delete();

        $message = WhatsAppMessage::create([
            'conversation_id' => $result['conversation_id'], 'provider_message_id' => $wamid, 'direction' => 'outgoing',
            'sender_type' => 'agent', 'message_type' => 'product_list', 'body' => 'Options', 'provider_status' => 'accepted',
            'message_at' => now(),
        ]);
        $batch = WhatsAppAiReplyBatch::create([
            'conversation_id' => $result['conversation_id'], 'status' => 'sent', 'delivery_status' => 'accepted',
            'provider_message_id' => $wamid, 'delivery_channel' => 'meta_catalog', 'catalog_delivery_status' => 'accepted',
            'catalog_retailer_ids' => ['bay-star-goa-yacht'],
        ]);

        return [$message, $batch];
    }

    private function statusPayload(string $wamid, string $status, ?int $timestamp = null, ?int $errorCode = null): array
    {
        $entry = ['id' => $wamid, 'status' => $status, 'timestamp' => (string) ($timestamp ?? (1750000000 + ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4][$status])), 'recipient_id' => '919876543219'];

        if ($errorCode !== null) {
            $entry['errors'] = [['code' => $errorCode, 'title' => 'Message undeliverable']];
        }

        return $this->envelope(['statuses' => [$entry]]);
    }

    private function inboundPayload(string $wamid, string $type, array $content): array
    {
        return $this->envelope([
            'contacts' => [['profile' => ['name' => 'Synthetic Customer'], 'wa_id' => '919876543219']],
            'messages' => [array_merge(['from' => '919876543219', 'id' => $wamid, 'timestamp' => (string) now()->getTimestamp(), 'type' => $type], $content)],
        ]);
    }

    private function envelope(array $value): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '174712374701209',
                'changes' => [[
                    'field' => 'messages',
                    'value' => array_merge(['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '919000000000', 'phone_number_id' => self::PHONE_NUMBER_ID]], $value),
                ]],
            ]],
        ];
    }

    private function postSigned(array $payload)
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/meta/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], $body);
    }
}
