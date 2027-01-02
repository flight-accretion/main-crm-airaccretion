<?php

namespace Tests\Unit\MetaCatalog;

use App\Models\MetaCatalogProduct;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatsApp\MetaCloud\CatalogMessageBuilder;
use App\Services\WhatsApp\MetaCloud\MetaCatalogMessageSender;
use App\Services\WhatsAppAiReplyService;
use Carbon\Carbon;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\Knowledge\KnowledgeSqliteTestCase;

/**
 * Native catalog messages through the direct Meta Cloud API, end to end on
 * SQLite with every external call faked: candidate offer, backend
 * authorization, one logical reply per batch, definite vs uncertain
 * failures, the 24-hour window, takeover races and CRM chat recording.
 * Row-lock races on PostgreSQL: tests/Feature/Knowledge/MetaCatalogMessagingPostgresTest.php.
 */
class MetaCatalogMessagingTest extends KnowledgeSqliteTestCase
{
    private const CATALOG = '1843230583459016';

    private const PHONE_NUMBER_ID = '109876543210987';

    private const TOKEN = 'test-meta-messaging-token-never-stored';

    private const OPENAI = 'https://api.openai.com/v1/responses';

    /** @var array<int, array|callable> */
    private array $aiQueue = [];

    /** @var array<int, mixed> */
    private array $metaQueue = [];

    /** Queued WhatCRM responses (array, ['__status' => …] or Throwable). */
    private array $whatCrmQueue = [];

    private int $whatCrmAttempts = 0;

    /** POST attempts to Meta, including ones that failed without a response. */
    private int $metaAttempts = 0;

    protected function setUp(): void
    {
        parent::setUp();

        require_once database_path('migrations/2026_12_27_100000_add_meta_catalog_messaging.php');
        (new \AddMetaCatalogMessaging())->up();

        $this->createReadyAiSetting('Reply for Accretion Aviation.', 4, 20);

        config()->set('meta_catalog.catalog_id', self::CATALOG);
        config()->set('meta_catalog.send_enabled', true);
        // These tests cover the optional direct Meta transport; the default
        // Sales 786 WhatCRM transport is covered in its own section below.
        config()->set('meta_whatsapp.access_token', self::TOKEN);
        config()->set('meta_whatsapp.sales_phone_number_id', self::PHONE_NUMBER_ID);
        config()->set('meta_whatsapp.catalog.max_items', 5);

        Http::fake(function ($request) {
            if (str_starts_with($request->url(), self::OPENAI)) {
                $next = array_shift($this->aiQueue) ?? ['reply' => 'Happy to help with your trip.'];
                $next = is_callable($next) ? $next($request) : $next;

                return Http::response(['output_text' => is_string($next) ? $next : json_encode($next)], 200);
            }

            if (str_contains($request->url(), 'graph.facebook.com')) {
                $this->metaAttempts++;
                $next = array_shift($this->metaQueue) ?? ['messages' => [['id' => 'wamid.CAT-'.Str::random(6)]]];

                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return is_array($next) && isset($next['__status'])
                    ? Http::response($next['body'], $next['__status'])
                    : Http::response($next, 200);
            }

            if (str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message')) {
                $this->whatCrmAttempts++;

                if ($this->whatCrmQueue !== []) {
                    $next = array_shift($this->whatCrmQueue);

                    if ($next instanceof \Throwable) {
                        throw $next;
                    }

                    return isset($next['__status']) ? Http::response($next['body'], $next['__status']) : Http::response($next, 200);
                }

                return Http::response([
                    'success' => true,
                    'metaResponse' => ['messages' => [['id' => 'wamid.TXT-'.Str::random(6), 'message_status' => 'accepted']]],
                ], 200);
            }

            return Http::response(['error' => 'unexpected outbound call'], 599);
        });

        $this->catalogItem('bay-star-goa-yacht', 'Bay Star Yacht in Goa');
        $this->catalogItem('sea-queen-goa-yacht', 'Sea Queen Yacht in Goa');
    }

    // ------------------------------------------------------------------
    // Payload builder
    // ------------------------------------------------------------------

    public function test_builder_creates_meta_single_and_multi_product_payloads(): void
    {
        $builder = new CatalogMessageBuilder();
        $single = $builder->build('919876543219', self::CATALOG, ['bay-star-goa-yacht'], 'Here is a suitable yacht.');

        $this->assertSame([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => '919876543219',
            'type' => 'interactive',
            'interactive' => [
                'type' => 'product',
                'body' => ['text' => 'Here is a suitable yacht.'],
                'action' => ['catalog_id' => self::CATALOG, 'product_retailer_id' => 'bay-star-goa-yacht'],
            ],
        ], $single);

        $multi = $builder->build('919876543219', self::CATALOG, ['a-1', 'b-2'], 'Options for you.', 'Recommended Yacht Options', 'Recommended Products');
        $this->assertSame('product_list', $multi['interactive']['type']);
        $this->assertSame(['type' => 'text', 'text' => 'Recommended Yacht Options'], $multi['interactive']['header']);
        $this->assertSame([['product_retailer_id' => 'a-1'], ['product_retailer_id' => 'b-2']], $multi['interactive']['action']['sections'][0]['product_items']);
        $this->assertLessThanOrEqual(24, mb_strlen($multi['interactive']['action']['sections'][0]['title']));
        $this->assertSame(self::CATALOG, $multi['interactive']['action']['catalog_id']);
    }

    /**
     * @dataProvider invalidBuilderInputs
     */
    public function test_builder_rejects_invalid_input(string $to, string $catalog, array $ids, string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CatalogMessageBuilder())->build($to, $catalog, $ids, $body);
    }

    public function invalidBuilderInputs(): array
    {
        return [
            'plus sign in recipient' => ['+919876543219', self::CATALOG, ['a'], 'x'],
            'non numeric catalog' => ['919876543219', 'catalog', ['a'], 'x'],
            'no products' => ['919876543219', self::CATALOG, [], 'x'],
            'too many products' => ['919876543219', self::CATALOG, array_map(fn ($i) => 'p-'.$i, range(1, 31)), 'x'],
            'duplicate retailer id' => ['919876543219', self::CATALOG, ['a', 'a'], 'x'],
            'control character in id' => ['919876543219', self::CATALOG, ["a\nb"], 'x'],
            'empty body' => ['919876543219', self::CATALOG, ['a'], '  '],
            'body over 1024' => ['919876543219', self::CATALOG, ['a'], str_repeat('x', 1025)],
        ];
    }

    // ------------------------------------------------------------------
    // End-to-end delivery
    // ------------------------------------------------------------------

    public function test_ai_selected_options_are_sent_as_one_native_multi_product_message(): void
    {
        $result = $this->qualifiedInbound('Show me yachts in Goa', 'wamid.IN-1');
        $this->aiQueue[] = function ($request) {
            $instructions = (string) data_get($request->data(), 'instructions');
            $this->assertStringContainsString('CRM catalog options for this reply', $instructions);
            $this->assertStringContainsString('K1 | ', $instructions);
            $this->assertStringNotContainsString('bay-star-goa-yacht', $instructions, 'Retailer IDs are never given to the model.');

            return ['reply' => 'Here are two yachts that suit your Goa trip.', 'catalog_products' => ['K1', 'K2']];
        };

        $this->process();

        $this->assertSame(1, $this->metaSends()->count());
        $this->assertSame(0, $this->whatCrmSends(), 'The text becomes the catalog body: no second message.');

        $payload = $this->metaSends()->first()[0]->data();
        $this->assertSame('product_list', data_get($payload, 'interactive.type'));
        $this->assertSame('919876543219', $payload['to'], 'Recipient comes from the conversation contact.');
        $this->assertSame('Here are two yachts that suit your Goa trip.', data_get($payload, 'interactive.body.text'));
        $this->assertEqualsCanonicalizing(
            ['bay-star-goa-yacht', 'sea-queen-goa-yacht'],
            array_column(data_get($payload, 'interactive.action.sections.0.product_items'), 'product_retailer_id')
        );
        $this->assertStringEndsWith('/'.self::PHONE_NUMBER_ID.'/messages', $this->metaSends()->first()[0]->url());
        $this->assertSame('Bearer '.self::TOKEN, $this->metaSends()->first()[0]->header('Authorization')[0]);

        $batch = WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id']);
        $this->assertSame(['sent', 'accepted', 'meta_catalog', 'accepted', 'product_list'], [
            $batch->status, $batch->delivery_status, $batch->delivery_channel, $batch->catalog_delivery_status, $batch->catalog_message_type,
        ]);
        $this->assertStringStartsWith('wamid.CAT-', $batch->provider_message_id);

        $stored = WhatsAppMessage::query()->where('provider_message_id', $batch->provider_message_id)->firstOrFail();
        $this->assertSame(['outgoing', 'product_list', (string) $result['conversation_id']], [$stored->direction, $stored->message_type, (string) $stored->conversation_id]);
        $this->assertStringContainsString('Bay Star Yacht in Goa', $stored->body);
        $this->assertStringContainsString('Here are two yachts', $stored->body);
        $this->assertSame('meta_cloud_api', data_get($stored->raw_payload, 'transport'));
        $this->assertStringNotContainsString(self::TOKEN, json_encode($stored->raw_payload));
        $this->assertSame((string) $stored->id, (string) $batch->response_message_id);
    }

    public function test_one_selected_option_is_sent_as_a_single_product_message(): void
    {
        $this->qualifiedInbound('Bay Star please', 'wamid.IN-2');
        $this->aiQueue[] = ['reply' => 'Here is the Bay Star yacht.', 'catalog_products' => ['K1']];

        $this->process();

        $payload = $this->metaSends()->first()[0]->data();
        $this->assertSame('product', data_get($payload, 'interactive.type'));
        $this->assertSame(self::CATALOG, data_get($payload, 'interactive.action.catalog_id'));
        $this->assertContains(data_get($payload, 'interactive.action.product_retailer_id'), ['bay-star-goa-yacht', 'sea-queen-goa-yacht']);
    }

    public function test_reference_the_model_was_not_given_sends_normal_text_only(): void
    {
        $result = $this->qualifiedInbound('Yachts?', 'wamid.IN-3');
        $this->aiQueue[] = ['reply' => 'Here you go.', 'catalog_products' => ['K1', 'K9']];

        $this->process();

        $this->assertSame(0, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends());
        $this->assertNull(WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id'])->delivery_channel);
    }

    /**
     * @dataProvider ineligibleItems
     */
    public function test_ineligible_items_are_never_sent(array $change): void
    {
        // Data providers run before the base case freezes time: resolve here.
        $change = array_map(fn ($value) => $value === 'STALE' ? now()->subDays(3) : $value, $change);
        MetaCatalogProduct::query()->update($change);
        $this->qualifiedInbound('Yachts?', 'wamid.IN-4');
        $this->aiQueue[] = ['reply' => 'Here you go.', 'catalog_products' => ['K1']];

        $this->process();

        $this->assertSame(0, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends(), 'The customer still gets the text reply.');
    }

    public function ineligibleItems(): array
    {
        return [
            'out of stock' => [['availability' => 'out of stock']],
            'price conflict' => [['price_conflict' => true]],
            'not present in last complete sync' => [['is_present' => false]],
            'ambiguous mapping' => [['mapping_status' => 'ambiguous']],
            'stale sync' => [['last_seen_at' => 'STALE']],
            'other city' => [['mapping_notes' => json_encode(['city:mumbai'])]],
            'hidden in Meta' => [['visibility' => 'hidden']],
            'rejected by Meta review' => [['review_status' => 'rejected']],
            'other catalog' => [['catalog_id' => '999999999999']],
            'unmapped product' => [['product_id' => null]],
        ];
    }

    public function test_items_that_become_ineligible_after_generation_are_rechecked_before_send(): void
    {
        $this->qualifiedInbound('Yachts?', 'wamid.IN-5');
        $this->aiQueue[] = function () {
            // Catalog changes while the model is generating.
            MetaCatalogProduct::query()->update(['availability' => 'out of stock']);

            return ['reply' => 'Here you go.', 'catalog_products' => ['K1']];
        };

        $this->process();

        $this->assertSame(0, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends());
    }

    public function test_definite_meta_rejection_falls_back_to_the_same_text_reply_once(): void
    {
        $result = $this->qualifiedInbound('Yachts?', 'wamid.IN-6');
        $this->aiQueue[] = ['reply' => 'Here you go.', 'catalog_products' => ['K1']];
        $this->metaQueue[] = ['__status' => 400, 'body' => ['error' => ['code' => 131009, 'message' => 'Parameter value is not valid']]];

        $this->process();
        Carbon::setTestNow(now()->addMinutes(5));
        $this->process();

        $this->assertSame(1, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends(), 'Exactly one customer-visible reply.');
        $batch = WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id']);
        $this->assertSame(['sent', 'accepted', 'whatcrm_text', 'rejected', '131009'], [
            $batch->status, $batch->delivery_status, $batch->delivery_channel, $batch->catalog_delivery_status, $batch->catalog_error_code,
        ]);
    }

    public function test_rate_limited_catalog_send_falls_back_to_text_without_retrying_meta(): void
    {
        $this->qualifiedInbound('Yachts?', 'wamid.IN-7');
        $this->aiQueue[] = ['reply' => 'Here you go.', 'catalog_products' => ['K1']];
        $this->metaQueue[] = ['__status' => 429, 'body' => ['error' => ['code' => 130429, 'message' => 'Rate limit hit']]];

        $this->process();

        $this->assertSame(1, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends());
    }

    /**
     * @dataProvider uncertainMetaResponses
     */
    public function test_uncertain_catalog_send_is_never_retried_and_has_no_text_fallback($response): void
    {
        $result = $this->qualifiedInbound('Yachts?', 'wamid.IN-8');
        $this->aiQueue[] = ['reply' => 'Here you go.', 'catalog_products' => ['K1']];
        $this->metaQueue[] = $response;

        $this->process();
        Carbon::setTestNow(now()->addMinutes(5));
        $this->process();

        $this->assertSame(1, $this->metaAttempts, 'Exactly one attempt, never retried.');
        $this->assertSame(0, $this->whatCrmSends(), 'Meta may have delivered it: no fallback message.');
        $batch = WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id']);
        $this->assertSame(['failed', 'uncertain', 'uncertain'], [$batch->status, $batch->delivery_status, $batch->catalog_delivery_status]);
        $this->assertSame('HUMAN', WhatsAppConversation::findOrFail($result['conversation_id'])->conversation_owner, 'A person checks WhatsApp and continues.');
    }

    public function uncertainMetaResponses(): array
    {
        return [
            'timeout' => [new ConnectException('timed out', new PsrRequest('POST', 'https://graph.facebook.com'))],
            'server error' => [['__status' => 503, 'body' => ['error' => ['code' => 2, 'message' => 'Service temporarily unavailable']]]],
            'accepted without message id' => [['messages' => []]],
        ];
    }

    public function test_closed_customer_window_sends_nothing(): void
    {
        $result = $this->qualifiedInbound('Yachts?', 'wamid.IN-9');
        $this->aiQueue[] = function () use ($result) {
            DB::table('whatsapp_messages')->where('conversation_id', $result['conversation_id'])->update(['message_at' => now()->subHours(25)]);

            return ['reply' => 'Here you go.', 'catalog_products' => ['K1']];
        };

        $this->process();

        $this->assertSame(0, $this->metaSends()->count());
        $this->assertSame(0, $this->whatCrmSends());
        $batch = WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id']);
        $this->assertSame(['skipped', 'not_sent'], [$batch->status, $batch->delivery_status]);
    }

    public function test_human_takeover_before_send_blocks_the_catalog_message(): void
    {
        $result = $this->qualifiedInbound('Yachts?', 'wamid.IN-10');
        $this->aiQueue[] = function () use ($result) {
            DB::table('whatsapp_conversations')->where('id', $result['conversation_id'])->update(['conversation_owner' => 'HUMAN']);

            return ['reply' => 'Here you go.', 'catalog_products' => ['K1']];
        };

        $this->process();

        $this->assertSame(0, $this->metaSends()->count());
        $this->assertSame(0, $this->whatCrmSends());
        $this->assertNull(WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id'])->delivery_status);
    }

    public function test_same_options_are_not_resent_within_the_cooldown(): void
    {
        $this->qualifiedInbound('Yachts?', 'wamid.IN-11');
        $this->aiQueue[] = ['reply' => 'Here are options.', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        Carbon::setTestNow(now()->addMinutes(10));
        // Not a request to resend: the cooldown applies.
        $this->inbound('Ok, thanks', 'wamid.IN-12');
        $this->aiQueue[] = ['reply' => 'Those are the options above.', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        $this->assertSame(1, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends());
    }

    public function test_explicit_customer_request_resends_the_same_options_after_the_minimum_gap(): void
    {
        $this->qualifiedInbound('Yachts?', 'wamid.IN-R1');
        $this->aiQueue[] = ['reply' => 'Here are options.', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        // Within the minimum gap (1 minute) even an explicit request is answered as text.
        Carbon::setTestNow(now()->addSeconds(30));
        $this->inbound('Please send those options again', 'wamid.IN-R2');
        $this->aiQueue[] = ['reply' => 'Sending them again.', 'catalog_products' => ['K1', 'K2']];
        $this->process();
        $this->assertSame([1, 1], [$this->metaSends()->count(), $this->whatCrmSends()]);

        Carbon::setTestNow(now()->addMinutes(15));
        $this->inbound('I did not get the options, can you send again?', 'wamid.IN-R3');
        $this->aiQueue[] = ['reply' => 'Here they are again.', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        $this->assertSame([2, 1], [$this->metaSends()->count(), $this->whatCrmSends()], 'One resend, as one message, no extra text.');
        $this->assertSame('Here they are again.', data_get($this->metaSends()->last()[0]->data(), 'interactive.body.text'));
    }

    public function test_explicit_resends_are_capped_per_day(): void
    {
        config()->set('meta_whatsapp.catalog.explicit_resend_max_per_day', 2);
        $this->qualifiedInbound('Yachts?', 'wamid.IN-C1');
        $this->aiQueue[] = ['reply' => 'Options.', 'catalog_products' => ['K1']];
        $this->process();

        foreach (['wamid.IN-C2', 'wamid.IN-C3'] as $id) {
            Carbon::setTestNow(now()->addMinutes(20));
            $this->inbound('resend please', $id);
            $this->aiQueue[] = ['reply' => 'Again.', 'catalog_products' => ['K1']];
            $this->process();
        }

        $this->assertSame(2, $this->metaSends()->count(), 'Original plus one resend; the cap of 2 then blocks.');
        $this->assertSame(1, $this->whatCrmSends());
    }

    /** @dataProvider resendTexts */
    public function test_explicit_resend_detection(string $text, bool $expected): void
    {
        $this->assertSame($expected, \App\Services\WhatsApp\MetaCloud\CatalogSelectionService::isExplicitResendRequest($text));
    }

    public function resendTexts(): array
    {
        return [
            ['Please send those options again', true],
            ['can you resend?', true],
            ['re-send the list', true],
            ['show me again', true],
            ['phir se bhejo', true],
            ['dobara bhej do', true],
            ['I did not get the options', true],
            ['didn\'t receive the catalog', true],
            ['फिर से भेजो', true],
            ['Ok, thanks', false],
            ['send me the price', false],
            ['we will come again next year', false],
            ['', false],
        ];
    }

    public function test_route_and_multi_city_items_match_any_customer_location(): void
    {
        $eligibility = app(\App\Services\MetaCatalog\CatalogEligibilityService::class);
        $item = MetaCatalogProduct::query()->where('retailer_id', 'bay-star-goa-yacht')->firstOrFail();
        $item->forceFill(['mapping_notes' => ['retailer_id_matches_slug', 'city:bagdogra', 'city:gangtok']])->save();

        $this->assertSame(['bagdogra', 'gangtok'], $eligibility->locations(['city' => null, 'origin' => 'Bagdogra', 'destination' => 'Gangtok']));
        $this->assertTrue($eligibility->isSendable($item, $eligibility->locations(['origin' => 'Bagdogra', 'destination' => 'Gangtok'])));
        $this->assertTrue($eligibility->isSendable($item, $eligibility->locations(['destination' => 'Gangtok'])), 'Destination alone matches a route endpoint.');
        $this->assertSame('gangtok', $eligibility->matchedLocation($item, ['gangtok', 'bagdogra']));
        $this->assertFalse($eligibility->isSendable($item, $eligibility->locations(['city' => 'Goa'])), 'Other locations never match.');
        $this->assertFalse($eligibility->isSendable($item, $eligibility->locations(['city' => 'N/A'])), 'Placeholder city is not a location.');
        $this->assertTrue($eligibility->isSendable($item, 'Gangtok'), 'A single city string still works.');
    }

    public function test_city_recorded_in_devanagari_matches_its_latin_catalog_mapping(): void
    {
        $eligibility = app(\App\Services\MetaCatalog\CatalogEligibilityService::class);
        $item = MetaCatalogProduct::query()->where('retailer_id', 'bay-star-goa-yacht')->firstOrFail();

        $this->assertSame(['गोवा', 'goa'], $eligibility->locations(['city' => 'गोवा']));
        $this->assertTrue($eligibility->isSendable($item, $eligibility->locations(['city' => 'गोवा'])), 'Hindi city state still finds the verified Goa item.');
        $this->assertSame('goa', $eligibility->matchedLocation($item, $eligibility->locations(['city' => 'गोवा'])));
        $this->assertFalse($eligibility->isSendable($item, $eligibility->locations(['city' => 'मुंबई'])), 'Another Hindi city never matches Goa.');
        $this->assertSame(['ahmedabad'], $eligibility->locations(['city' => 'Ahmedabad']), 'Latin cities are unchanged.');
    }

    public function test_mapper_keeps_every_city_of_one_website_product(): void
    {
        $index = new \App\Services\Knowledge\WebsiteCatalogIndex(app(\App\Services\WebsiteCatalogDataService::class));
        $index->useEntries([
            ['level' => 'product', 'url' => 'https://accretionaviation.com/hot-air-balloon', 'slug' => 'hot-air-balloon-ride', 'product_ids' => [(string) $this->goaYacht->id],
                'website_service_type_id' => 41, 'website_location_id' => 11, 'website_service_product_id' => 777, 'city' => 'Jaipur', 'name' => 'Hot air balloon', 'price' => null],
            ['level' => 'product', 'url' => 'https://accretionaviation.com/hot-air-balloon', 'slug' => 'hot-air-balloon-ride', 'product_ids' => [(string) $this->goaYacht->id],
                'website_service_type_id' => 41, 'website_location_id' => 12, 'website_service_product_id' => 777, 'city' => 'Lonavala', 'name' => 'Hot air balloon', 'price' => null],
        ]);
        $item = $this->catalogItem('hot-air-balloon-ride', 'Hot air balloon ride');

        $mapping = (new \App\Services\MetaCatalog\CatalogProductMapper($index))->map($item);

        $this->assertSame(MetaCatalogProduct::MAPPING_MAPPED, $mapping['mapping_status']);
        $this->assertContains('city:jaipur', $mapping['mapping_notes']);
        $this->assertContains('city:lonavala', $mapping['mapping_notes']);
    }

    // ------------------------------------------------------------------
    // Service and location based discovery (no product name needed)
    // ------------------------------------------------------------------

    public function test_unresolved_product_discovers_options_from_service_and_city_in_the_message(): void
    {
        $in = $this->inbound('Yacht in Goa for 6 people this Saturday', 'wamid.IN-D1');
        $this->assertSame('yacht', WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state['service_family'] ?? null, 'Router sets the family at ingestion.');

        $this->aiQueue[] = function ($request) {
            $instructions = (string) data_get($request->data(), 'instructions');
            $this->assertStringContainsString('K1 | Bay Star Yacht in Goa | ', $instructions);
            $this->assertStringContainsString('K2 | Sea Queen Yacht in Goa | ', $instructions);
            $this->assertStringContainsString('does not need to name a product', $instructions);
            $this->assertStringNotContainsString('bay-star-goa-yacht', $instructions, 'Retailer IDs are never shown to the AI.');

            return ['reply' => 'Here are yachts in Goa for 6 guests, subject to availability.', 'product' => 'N/A', 'city' => 'Goa', 'catalog_products' => ['K1', 'K2']];
        };
        $this->process();

        $this->assertSame(1, $this->metaSends()->count());
        $payload = $this->metaSends()->first()[0]->data();
        $this->assertSame('product_list', data_get($payload, 'interactive.type'));
        $this->assertSame(['bay-star-goa-yacht', 'sea-queen-goa-yacht'], collect(data_get($payload, 'interactive.action.sections.0.product_items'))->pluck('product_retailer_id')->all());

        $state = WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state;
        $this->assertNull($state['product_id'] ?? null, 'A recommendation never selects a product.');
        $this->assertNull($state['product_name'] ?? null, '"N/A" is an unresolved selection, not a product name.');
    }

    public function test_single_discovered_option_is_sent_as_a_single_product_message(): void
    {
        $in = $this->inbound('Need a yacht', 'wamid.IN-D2');
        $this->setState($in['conversation_id'], ['service_family' => 'yacht', 'city' => 'Goa', 'product_name' => 'N/A']);
        $this->aiQueue[] = ['reply' => 'This one suits a small group.', 'catalog_products' => ['K1']];
        $this->process();

        $payload = $this->metaSends()->first()[0]->data();
        $this->assertSame('product', data_get($payload, 'interactive.type'));
        $this->assertSame('bay-star-goa-yacht', data_get($payload, 'interactive.action.product_retailer_id'));
    }

    public function test_discovery_never_offers_another_service_or_location(): void
    {
        $heli = $this->catalogItem('mumbai-heli-shared', 'Mumbai Heli Shared');
        $heli->forceFill(['product_id' => (string) $this->mumbaiHeliA->id, 'mapping_notes' => ['city:goa']])->save();

        $in = $this->inbound('Yacht please', 'wamid.IN-D3');
        $this->setState($in['conversation_id'], ['service_family' => 'yacht', 'city' => 'Goa']);
        $this->aiQueue[] = function ($request) {
            $this->assertStringNotContainsString('Mumbai Heli Shared', (string) data_get($request->data(), 'instructions'));

            return ['reply' => 'Ok.'];
        };
        $this->process();

        $other = $this->inbound('Yacht please', 'wamid.IN-D4', '919000000099');
        $this->setState($other['conversation_id'], ['service_family' => 'yacht', 'city' => 'Mumbai']);
        $this->aiQueue[] = function ($request) {
            $this->assertStringNotContainsString('CRM catalog options', (string) data_get($request->data(), 'instructions'), 'No Goa item for a Mumbai request.');

            return ['reply' => 'Ok.'];
        };
        $this->process();

        $none = $this->inbound('Hello', 'wamid.IN-D5', '919000000098');
        $this->setState($none['conversation_id'], ['city' => 'Goa']);
        $this->aiQueue[] = function ($request) {
            $this->assertStringNotContainsString('CRM catalog options', (string) data_get($request->data(), 'instructions'), 'No service, no guessing.');

            return ['reply' => 'Ok.'];
        };
        $this->process();
        $this->assertSame(0, $this->metaSends()->count());
    }

    public function test_capacity_and_budget_filter_discovered_options_only_when_stated(): void
    {
        $candidates = app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class);
        $products = \App\Models\Product::query()->get();
        $small = MetaCatalogProduct::query()->where('retailer_id', 'sea-queen-goa-yacht')->firstOrFail();
        $small->forceFill(['description' => 'Cosy cruise, up to 4 guests.', 'price_minor' => 3000000])->save();

        $state = ['service_family' => 'yacht', 'city' => 'Goa'];
        $this->assertCount(2, $candidates->forReply($products, $state)['map'], 'Unknown group and budget filter nothing.');

        $six = $candidates->forReply($products, $state + ['passengers' => '6 people']);
        $this->assertCount(1, $six['map']);
        $this->assertSame(1, $six['meta']['excluded']['capacity']);
        $this->assertStringContainsString('Bay Star', $six['lines'][0]);

        $budget = $candidates->forReply($products, $state + ['budget' => 'around 15k']);
        $this->assertSame(['bay-star-goa-yacht'], array_column($budget['meta']['refs'], 'retailer_id'));
        $this->assertSame(1, $budget['meta']['excluded']['budget']);

        $tight = $candidates->forReply($products, $state + ['budget' => '5000']);
        $this->assertCount(2, $tight['map'], 'When nothing fits the budget, the options stay and the AI explains.');

        $three = $candidates->forReply($products, $state + ['passengers' => '3']);
        $this->assertStringContainsString('capacity: up to 4 | price: {{catalog_price:', implode("\n", $three['lines']));
        $this->assertStringContainsString('| details: Cosy cruise, up to 4 guests.', implode("\n", $three['lines']));
        $this->assertSame('service_discovery', $three['meta']['mode']);
        $this->assertSame([(string) $this->goaYacht->id], $three['meta']['crm_product_ids']);
    }

    public function test_group_size_in_the_new_message_filters_before_state_records_it(): void
    {
        $candidates = app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class);
        MetaCatalogProduct::query()->where('retailer_id', 'sea-queen-goa-yacht')->firstOrFail()
            ->forceFill(['description' => 'Up to 4 guests.'])->save();
        $products = \App\Models\Product::query()->get();

        $offer = $candidates->forReply($products, ['service_family' => 'yacht'], 'Yacht in Goa for 6 people this Saturday');
        $this->assertSame(['bay-star-goa-yacht'], array_column($offer['meta']['refs'], 'retailer_id'));
        $this->assertSame(['goa'], $offer['meta']['locations'], 'City comes from a verified catalog city the customer named.');

        $this->assertSame(8, $candidates->statedGroupSize('Mumbai mein yacht chahiye 8 log ke liye'));
        $this->assertNull($candidates->statedGroupSize('Saturday at 6 pm'));
    }

    /** Found in the 2026-12-26 acceptance run: a first-message budget was ignored. */
    public function test_budget_in_the_new_message_filters_before_state_records_it(): void
    {
        $candidates = app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class);
        MetaCatalogProduct::query()->where('retailer_id', 'sea-queen-goa-yacht')->firstOrFail()->forceFill(['price_minor' => 3000000])->save();
        $products = \App\Models\Product::query()->get();

        $offer = $candidates->forReply($products, ['service_family' => 'yacht', 'city' => 'Goa'], 'Yacht in Goa for 4 of us, budget around 15k');
        $this->assertSame(['bay-star-goa-yacht'], array_column($offer['meta']['refs'], 'retailer_id'));
        $this->assertSame(1, $offer['meta']['excluded']['budget']);

        $this->assertSame('10k', $candidates->statedBudget('budget around 10k'));
        $this->assertSame('₹20,000', $candidates->statedBudget('under ₹20,000 please'));
        $this->assertSame('20k', $candidates->statedBudget('20k tak chahiye'));
        $this->assertSame('15000', $candidates->statedBudget('बजट 15000 है'));
        $this->assertNull($candidates->statedBudget('Yacht for 6 people this Saturday'), 'A bare number is not a budget.');
        $this->assertNull($candidates->statedBudget('call me at 9876543210'));
    }

    public function test_reply_structure_names_catalog_products_only_when_options_exist(): void
    {
        $in = $this->inbound('Yacht in Goa please', 'wamid.IN-S1');
        $this->aiQueue[] = function ($request) {
            $this->assertStringContainsString('"recommended_products":[],"catalog_products":[],"selected_catalog_option":null,', (string) data_get($request->data(), 'input'));

            return ['reply' => 'Ok.'];
        };
        $this->process();

        config()->set('meta_catalog.send_enabled', false);
        $this->inbound('Yacht in Goa please', 'wamid.IN-S2', '919000000097');
        $this->aiQueue[] = function ($request) {
            $this->assertStringNotContainsString('catalog_products', (string) data_get($request->data(), 'input'));

            return ['reply' => 'Ok.'];
        };
        $this->process();
    }

    public function test_only_an_explicit_choice_of_an_offered_option_selects_the_product(): void
    {
        $in = $this->inbound('Yacht in Goa for 6 people', 'wamid.IN-C10');
        $this->aiQueue[] = ['reply' => 'Two options for you.', 'city' => 'Goa', 'catalog_products' => ['K1', 'K2']];
        $this->process();
        $this->assertNull(WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state['product_id'] ?? null);

        // An unknown ref, or one the AI invents, selects nothing.
        $this->inbound('Hmm', 'wamid.IN-C11');
        $this->aiQueue[] = ['reply' => 'Take your time.', 'selected_catalog_option' => 'K9', 'product_id' => (string) Str::uuid()];
        $this->process();
        $this->assertNull(WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state['product_id'] ?? null);

        $this->inbound('We will take the Sea Queen', 'wamid.IN-C12');
        $this->aiQueue[] = ['reply' => 'Lovely choice, noted.', 'selected_catalog_option' => 'K2', 'extracted_fields' => ['preferred_option' => null]];
        $this->process();

        $state = WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state;
        $this->assertSame((string) $this->goaYacht->id, (string) $state['product_id'], 'Verified mapping of the chosen item.');
        $this->assertSame('Goa Yacht', $state['product_name']);
        $this->assertSame('Sea Queen Yacht in Goa', $state['preferred_option']);
    }

    public function test_a_pick_recorded_by_name_maps_only_to_exactly_one_offered_option(): void
    {
        $in = $this->inbound('Yacht in Goa for 6 people', 'wamid.IN-N1');
        $this->aiQueue[] = ['reply' => 'Two options.', 'city' => 'Goa', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        // "Yacht in Goa" names both options: ambiguous, nothing selected.
        $this->inbound('The yacht in Goa', 'wamid.IN-N2');
        $this->aiQueue[] = ['reply' => 'Which one?', 'extracted_fields' => ['preferred_option' => 'Yacht in Goa']];
        $this->process();
        $this->assertNull(WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state['product_id'] ?? null);

        $this->inbound('Bay Star please', 'wamid.IN-N3');
        $this->aiQueue[] = ['reply' => 'Noted.', 'extracted_fields' => ['preferred_option' => 'Bay Star Yacht']];
        $this->process();

        $state = WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state;
        $this->assertSame((string) $this->goaYacht->id, (string) $state['product_id']);
        $this->assertSame('Bay Star Yacht in Goa', $state['preferred_option'], 'The catalog item name, from the CRM.');
    }

    // ------------------------------------------------------------------
    // Selection among options the customer was actually shown
    // ------------------------------------------------------------------

    /** @dataProvider selections */
    public function test_customer_selection_resolves_only_against_offered_options(string $text, ?string $expectedRetailer, ?string $expectedStatus): void
    {
        $in = $this->inbound('Yacht in Goa for 6 people', 'wamid.SEL-1');
        $this->aiQueue[] = ['reply' => 'Two options.', 'city' => 'Goa', 'catalog_products' => ['K1', 'K2']];
        $this->process();
        $this->assertSame(1, $this->metaSends()->count());

        $this->inbound($text, 'wamid.SEL-2');
        $this->aiQueue[] = ['reply' => 'Noted.'];
        $this->process();

        $state = WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state;
        $this->assertSame($expectedStatus, data_get($state, 'catalog_selection.status'));
        $this->assertSame($expectedRetailer, data_get($state, 'catalog_selection.retailer_id'));
        $this->assertSame($expectedRetailer ? (string) $this->goaYacht->id : null, $state['product_id'] ?? null);
    }

    public function selections(): array
    {
        return [
            'ordinal' => ['I want the second one', 'sea-queen-goa-yacht', 'selected'],
            'hinglish ordinal' => ['pehla wala chahiye', 'bay-star-goa-yacht', 'selected'],
            'name with intent' => ["Let's book the Bay Star", 'bay-star-goa-yacht', 'selected'],
            'looks good' => ['The Sea Queen looks good', 'sea-queen-goa-yacht', 'selected'],
            'name please' => ['Bay Star please', 'bay-star-goa-yacht', 'selected'],
            'option number' => ['option no. 2', null, null],
            'question only' => ['How big is the Sea Queen?', null, null],
            'resend request is not a choice' => ['Please send those options again', null, null],
            'unspecified choice' => ['We will take the yacht', null, 'ambiguous'],
            'negation' => ['Not the Sea Queen, we want the Bay Star', null, 'ambiguous'],
            'two names' => ['Bay Star or Sea Queen, we want one of them', null, 'ambiguous'],
        ];
    }

    public function test_ai_pick_of_an_option_never_shown_selects_nothing(): void
    {
        $this->catalogItem('ocean-pearl-goa-yacht', 'Ocean Pearl Yacht in Goa');
        $in = $this->inbound('Yacht in Goa for 6 people', 'wamid.SEL-3');
        $this->aiQueue[] = ['reply' => 'Two options.', 'city' => 'Goa', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        // K3 (Ocean Pearl) was a candidate but never sent to the customer.
        $this->inbound('We will take that', 'wamid.SEL-4');
        $this->aiQueue[] = ['reply' => 'Great.', 'selected_catalog_option' => 'K3'];
        $this->process();

        $state = WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state;
        $this->assertNull($state['product_id'] ?? null);
        $this->assertSame('ambiguous', data_get($state, 'catalog_selection.status'));
        $this->assertSame(['Bay Star Yacht in Goa', 'Ocean Pearl Yacht in Goa'], data_get($state, 'catalog_selection.options'), 'The options actually shown, in card order.');
    }

    /** Found in the 2026-12-26 acceptance run (v1): only one card shown, customer names another option. */
    public function test_single_offered_option_is_not_selected_when_the_customer_names_another(): void
    {
        $in = $this->inbound('Yacht in Goa', 'wamid.SEL-8');
        $this->aiQueue[] = ['reply' => 'This one fits.', 'city' => 'Goa', 'catalog_products' => ['K2']];
        $this->process();

        $this->inbound('The sunset one looks good', 'wamid.SEL-9');
        $this->aiQueue[] = ['reply' => 'Noted.', 'preferred_option' => 'Sunset cruise'];
        $this->process();

        $state = WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state;
        $this->assertSame('ambiguous', data_get($state, 'catalog_selection.status'));
        $this->assertEmpty($state['product_id'] ?? null, 'The shown option is not assigned.');
        $this->assertEmpty($state['preferred_option'] ?? null);
    }

    public function test_single_offered_option_and_a_choice_selects_it(): void
    {
        $in = $this->inbound('Yacht in Goa', 'wamid.SEL-5');
        $this->aiQueue[] = ['reply' => 'This one fits.', 'city' => 'Goa', 'catalog_products' => ['K2']];
        $this->process();

        $this->inbound("Perfect, we'll take it, book it", 'wamid.SEL-6');
        $this->aiQueue[] = ['reply' => 'Noted.'];
        $this->process();

        $state = WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state;
        $this->assertSame('sea-queen-goa-yacht', data_get($state, 'catalog_selection.retailer_id'));
        $this->assertSame('single_offer', data_get($state, 'catalog_selection.basis'));

        // The choice is visible to the AI by name only; the retailer ID stays backend-only.
        $this->inbound('Thanks', 'wamid.SEL-7');
        $this->aiQueue[] = function ($request) {
            $this->assertStringContainsString('Sea Queen Yacht in Goa', (string) data_get($request->data(), 'input').(string) data_get($request->data(), 'instructions'));
            $this->assertStringNotContainsString('sea-queen-goa-yacht', (string) data_get($request->data(), 'input').(string) data_get($request->data(), 'instructions'));

            return ['reply' => 'Ok.'];
        };
        $this->process();
    }

    public function test_catalog_price_token_renders_the_fresh_catalog_price_after_the_guard(): void
    {
        $in = $this->inbound('Price of yacht in Goa?', 'wamid.P-1');
        $this->setState($in['conversation_id'], ['service_family' => 'yacht', 'city' => 'Goa']);
        $this->aiQueue[] = function ($request) {
            $this->assertStringContainsString('price: {{catalog_price:K1}}', (string) data_get($request->data(), 'instructions'));
            $this->assertStringNotContainsString('12,000', (string) data_get($request->data(), 'instructions'), 'The model never sees the amount.');

            return ['reply' => 'The Bay Star is {{catalog_price:K1}} for the yacht; our team confirms availability.'];
        };
        $this->process();

        $this->assertSame(1, $this->whatCrmSends());
        $body = (string) data_get(Http::recorded(fn ($r) => str_contains($r->url(), 'send-message'))->first()[0]->data(), 'messageObject.text.body');
        $this->assertStringContainsString('₹12,000', $body);
        $this->assertStringNotContainsString('{{', $body);
    }

    public function test_catalog_price_remains_available_when_native_sending_is_disabled(): void
    {
        config()->set('meta_catalog.send_enabled', false);
        $in = $this->inbound('Price of yacht in Goa?', 'wamid.PRICE-TEXT');
        $this->setState($in['conversation_id'], ['service_family' => 'yacht', 'city' => 'Goa']);
        $this->aiQueue[] = function ($request) {
            $this->assertStringContainsString('price: {{catalog_price:K1}}', (string) data_get($request->data(), 'instructions'));
            $this->assertStringNotContainsString('catalog_products', (string) data_get($request->data(), 'input'));

            // An informational price reason and an attempted card request
            // must not prevent a valid text price from reaching the customer.
            return ['reply' => 'The Bay Star is {{catalog_price:K1}}.', 'needs_human' => true,
                'needs_human_reason' => 'price_enquiry', 'catalog_products' => ['K1']];
        };
        $this->process();

        $this->assertSame('AI', strtoupper((string) WhatsAppConversation::findOrFail($in['conversation_id'])->conversation_owner));
        $this->assertSame(0, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends());
        $body = (string) data_get(Http::recorded(fn ($r) => str_contains($r->url(), 'send-message'))->first()[0]->data(), 'messageObject.text.body');
        $this->assertStringContainsString('₹12,000', $body);
        $this->assertStringNotContainsString('{{', $body);
    }

    public function test_catalog_price_remains_available_when_messaging_credentials_are_missing(): void
    {
        config()->set('meta_whatsapp.access_token', '');
        $in = $this->inbound('Price of yacht in Goa?', 'wamid.PRICE-CREDENTIALS');
        $this->setState($in['conversation_id'], ['service_family' => 'yacht', 'city' => 'Goa']);
        $this->aiQueue[] = function ($request) {
            $this->assertStringContainsString('price: {{catalog_price:K1}}', (string) data_get($request->data(), 'instructions'));
            return ['reply' => 'The Bay Star is {{catalog_price:K1}}.', 'catalog_products' => ['K1']];
        };
        $this->process();

        $this->assertSame('AI', strtoupper((string) WhatsAppConversation::findOrFail($in['conversation_id'])->conversation_owner));
        $this->assertSame(0, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends());
        $body = (string) data_get(Http::recorded(fn ($r) => str_contains($r->url(), 'send-message'))->first()[0]->data(), 'messageObject.text.body');
        $this->assertStringContainsString('₹12,000', $body);
    }

    /**
     * Production shape, whole path: a Drive document imported with NULL
     * website IDs, mapped by the exact catalog URL, reaches the request sent to
     * the model; the price still comes only from the catalog token, as text.
     */
    public function test_drive_product_knowledge_reaches_the_sales_ai_with_catalog_price_and_no_cards(): void
    {
        config()->set('meta_catalog.send_enabled', false);
        config()->set('ai_knowledge.retrieval.enabled', true);
        config()->set('ai_knowledge.drive.consumption_enabled', true);
        \App\Models\Product::query()->update(['website_service_type_id' => null]);
        $this->index->useEntries([]);
        $url = 'https://www.accretionaviation.com/motor-yacht-goa/bay-star-goa-yacht.php';
        MetaCatalogProduct::query()->update(['website_service_type_id' => null]);
        MetaCatalogProduct::query()->where('retailer_id', 'bay-star-goa-yacht')->update(['url' => $url]);
        $text = 'Bay Star boards at Panjim jetty. Weekday cruises cost Rs. 9,999. Cancellation needs 48 hours notice.';
        $this->putDocument($this->knowledgeDocument($url, $text, [
            $this->knowledgeItem('e2e-boarding', 'product', 'Bay Star boarding', 'Bay Star boards at Panjim jetty.', ['Bay Star boards at Panjim jetty.'], ['city' => 'Goa']),
            $this->knowledgeItem('e2e-cost', 'product', 'Bay Star cost', 'Weekday cruises cost Rs. 9,999 from the jetty.', ['Weekday cruises cost Rs. 9,999.'], ['city' => 'Goa']),
            $this->knowledgeItem('e2e-policy', 'faq_policy', 'Cancellation', 'Cancellation needs 48 hours notice.', ['Cancellation needs 48 hours notice.'], ['metadata' => ['requires_policy_review' => true]]),
        ]));
        app(\App\Services\Knowledge\DriveKnowledgeSyncService::class)->run();

        $in = $this->inbound('Yacht in Goa: where do we board and what does it cost?', 'wamid.KN-1');
        $seen = null;
        $this->aiQueue[] = function ($request) use (&$seen) {
            $seen = (string) data_get($request->data(), 'instructions');

            return ['reply' => 'You board at Panjim jetty. The Bay Star is {{catalog_price:K1}}.', 'catalog_products' => ['K1']];
        };
        $this->process();
        $this->process();

        $this->assertNotNull($seen);
        $this->assertStringContainsString('Bay Star boards at Panjim jetty.', $seen, 'Approved product knowledge is in the request to the model.');
        $this->assertStringContainsString('{{catalog_price:K1}}', $seen);
        $this->assertStringNotContainsString('9,999', $seen, 'A Drive amount is never shown to the model.');
        $this->assertStringNotContainsString('48 hours', $seen, 'Pending policy text is never used.');
        $this->assertSame([0, 1], [$this->metaSends()->count(), $this->whatCrmSends()], 'One text reply, no cards, no duplicate.');
        $body = (string) data_get(Http::recorded(fn ($r) => str_contains($r->url(), 'send-message'))->first()[0]->data(), 'messageObject.text.body');
        $this->assertStringContainsString('Panjim jetty', $body);
        $this->assertStringContainsString('₹12,000', $body);
        $this->assertSame('AI', strtoupper((string) WhatsAppConversation::findOrFail($in['conversation_id'])->conversation_owner));

        // A person taking over while the model answers still stops the reply.
        $this->inbound('And parking?', 'wamid.KN-2');
        $this->aiQueue[] = function () use ($in) {
            WhatsAppConversation::query()->whereKey($in['conversation_id'])->update(['conversation_owner' => 'HUMAN']);

            return ['reply' => 'Parking is near the jetty.'];
        };
        $this->process();
        $this->assertSame([], $this->aiQueue, 'The second message reached the model.');
        $this->assertSame(1, $this->whatCrmSends());
    }

    /** @dataProvider badPriceReplies */
    public function test_catalog_price_tokens_cannot_be_forged(string $reply, string $reason): void
    {
        $in = $this->inbound('Price?', 'wamid.P-2');
        $this->setState($in['conversation_id'], ['service_family' => 'yacht', 'city' => 'Goa']);
        $this->aiQueue[] = ['reply' => $reply];
        $this->process();

        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);
        $this->assertSame('AI', $conversation->conversation_owner, $reason);
        $this->assertStringStartsWith("Here is the current price:\n", $this->lastWhatCrmText(), 'The CRM sends its own verified prices.');
        $this->assertStringNotContainsString('It is', $this->lastWhatCrmText());
        $this->assertStringNotContainsString('per person', $this->lastWhatCrmText());
        $this->assertStringNotContainsString('It costs', $this->lastWhatCrmText(), 'The rejected draft is never sent.');
    }

    public function badPriceReplies(): array
    {
        return [
            'unknown ref' => ['It is {{catalog_price:K9}}.', 'unverified_catalog_price'],
            'per person basis' => ['Only {{catalog_price:K1}} per person!', 'catalog_price_basis_unverified'],
            'typed price' => ['It costs ₹12,000.', 'unverified_price'],
        ];
    }

    public function test_explicit_resend_never_retries_an_uncertain_delivery(): void
    {
        $in = $this->qualifiedInbound('Yachts?', 'wamid.U-1');
        $this->metaQueue[] = ['__status' => 503, 'body' => ['error' => ['message' => 'temporarily unavailable']]];
        $this->aiQueue[] = ['reply' => 'Options.', 'catalog_products' => ['K1']];
        $this->process();
        $this->assertSame('uncertain', WhatsAppAiReplyBatch::query()->where('delivery_channel', 'meta_catalog')->value('catalog_delivery_status'));

        // The uncertain send handed the chat to a person; even when the
        // conversation is back with the AI, the same set is not retried.
        WhatsAppConversation::whereKey($in['conversation_id'])->update(['conversation_owner' => 'AI']);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->inbound('I did not get the options, send again', 'wamid.U-2');
        $this->aiQueue[] = ['reply' => 'Here they are.', 'catalog_products' => ['K1']];
        $this->process();

        $this->assertSame(1, $this->metaAttempts, 'No second Meta request.');
    }

    /** @dataProvider budgets */
    public function test_budget_parsing(string $text, ?int $minor): void
    {
        $this->assertSame($minor, app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class)->budgetMinor($text));
    }

    public function budgets(): array
    {
        return [
            ['20000', 2000000], ['₹20,000', 2000000], ['20k', 2000000], ['1.5 lakh', 15000000],
            ['15-20k', 2000000], ['Rs 12000 max', 1200000], ['5', null], ['flexible', null], ['', null],
        ];
    }

    public function test_state_treats_placeholders_as_unresolved_and_never_trusts_unknown_product_ids(): void
    {
        $in = $this->inbound('Hi', 'wamid.IN-D6');
        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);
        $service = app(\App\Services\WhatsAppAiStateService::class);

        $state = $service->merge($conversation, ['product' => 'N/A', 'product_id' => (string) Str::uuid(), 'city' => 'Goa']);
        $this->assertNull($state['product_name']);
        $this->assertNull($state['product_id'], 'An ID that is not a CRM product is dropped.');

        $state = $service->merge($conversation, ['product_id' => 'K1']);
        $this->assertNull($state['product_id']);

        $state = $service->merge($conversation, ['product' => 'Goa Yacht']);
        $this->assertSame('Goa Yacht', $state['product_name']);
        $this->assertSame((string) $this->goaYacht->id, (string) $state['product_id'], 'A product the customer names still resolves.');
    }

    public function test_router_classifies_crm_product_names_by_service_family(): void
    {
        $router = app(\App\Services\WhatsAppDeterministicRouterService::class);

        $this->assertSame('yacht', $router->serviceFamilyOf('Yacht in Goa'));
        $this->assertSame('helicopter_joyride', $router->serviceFamilyOf('Helicopter Ride in Ahmedabad'));
        $this->assertSame('plane_joyride', $router->serviceFamilyOf('Plane Ride in Mumbai'));
        $this->assertNull($router->serviceFamilyOf('Call Not Connected'));
    }

    public function test_catalog_sending_disabled_offers_no_options_and_ignores_selection(): void
    {
        config()->set('meta_catalog.send_enabled', false);
        $this->qualifiedInbound('Yachts?', 'wamid.IN-13');
        $this->aiQueue[] = function ($request) {
            $this->assertStringNotContainsString('CRM catalog options', (string) data_get($request->data(), 'instructions'));

            return ['reply' => 'Here you go.', 'catalog_products' => ['K1']];
        };

        $this->process();

        $this->assertSame(0, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends());
    }

    public function test_messaging_credentials_are_required_even_with_the_flag_on(): void
    {
        config()->set('meta_whatsapp.access_token', '');
        $this->qualifiedInbound('Yachts?', 'wamid.IN-14');
        $this->aiQueue[] = ['reply' => 'Here you go.', 'catalog_products' => ['K1']];

        $this->process();

        $this->assertSame(0, $this->metaSends()->count());
        $this->assertSame(1, $this->whatCrmSends());
    }

    public function test_without_a_resolved_product_no_options_are_offered(): void
    {
        $result = $this->inbound('Hi', 'wamid.IN-15');
        $this->setState($result['conversation_id'], ['city' => 'Goa']);
        $this->aiQueue[] = function ($request) {
            $this->assertStringNotContainsString('CRM catalog options', (string) data_get($request->data(), 'instructions'));

            return ['reply' => 'Which experience are you looking for?', 'catalog_products' => ['K1']];
        };

        $this->process();

        $this->assertSame(0, $this->metaSends()->count());
    }

    public function test_sender_refuses_operations_conversations(): void
    {
        $result = $this->inbound('Hi', 'wamid.IN-16');
        DB::table('whatsapp_conversations')->where('id', $result['conversation_id'])->update(['channel' => 'operations']);

        $outcome = app(MetaCatalogMessageSender::class)->send(
            WhatsAppConversation::with('contact')->findOrFail($result['conversation_id']),
            MetaCatalogProduct::query()->limit(1)->get(),
            'Body'
        );

        $this->assertSame(['not_sent', 'wrong_channel'], [$outcome['outcome'], $outcome['error_code']]);
        $this->assertSame(0, $this->metaSends()->count());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    // 2026-12-26 corrections: server resend, Hindi discovery, reasons, formatting
    // ------------------------------------------------------------------

    public function test_explicit_resend_without_ai_cards_resends_the_last_set_from_the_server(): void
    {
        $this->qualifiedInbound('Yachts?', 'wamid.IN-S1');
        $this->aiQueue[] = ['reply' => 'Here are options.', 'catalog_products' => ['K2', 'K1']];
        $this->process();

        Carbon::setTestNow(now()->addMinutes(15));
        $this->inbound('Please send those options again', 'wamid.IN-S2');
        // The AI rewrites the options as text and returns no card references.
        $this->aiQueue[] = ['reply' => 'Sure, here they are again: Sea Queen and Bay Star.'];
        $this->process();

        $this->assertSame([2, 0], [$this->metaSends()->count(), $this->whatCrmSends()], 'One server resend, as one catalog message, no extra text.');
        $first = collect(data_get($this->metaSends()->first()[0]->data(), 'interactive.action.sections.0.product_items'))->pluck('product_retailer_id')->all();
        $again = collect(data_get($this->metaSends()->last()[0]->data(), 'interactive.action.sections.0.product_items'))->pluck('product_retailer_id')->all();
        $this->assertSame($first, $again, 'Exactly the last set, in the same order.');
        $this->assertSame('Sure, here they are again: Sea Queen and Bay Star.', data_get($this->metaSends()->last()[0]->data(), 'interactive.body.text'));
    }

    public function test_server_resend_keeps_the_gap_cap_and_non_request_rules(): void
    {
        config()->set('meta_whatsapp.catalog.explicit_resend_max_per_day', 2);
        $this->qualifiedInbound('Yachts?', 'wamid.IN-S10');
        $this->aiQueue[] = ['reply' => 'Here are options.', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        Carbon::setTestNow(now()->addSeconds(30));
        $this->inbound('resend please', 'wamid.IN-S11');
        $this->aiQueue[] = ['reply' => 'They are above.'];
        $this->process();
        $this->assertSame(1, $this->metaSends()->count(), 'Within the minimum gap nothing is resent.');

        Carbon::setTestNow(now()->addMinutes(10));
        $this->inbound('Ok thanks', 'wamid.IN-S12');
        $this->aiQueue[] = ['reply' => 'You are welcome.'];
        $this->process();
        $this->assertSame(1, $this->metaSends()->count(), 'Not a resend request: nothing is resent.');

        foreach (['wamid.IN-S13', 'wamid.IN-S14'] as $id) {
            Carbon::setTestNow(now()->addMinutes(10));
            $this->inbound('resend please', $id);
            $this->aiQueue[] = ['reply' => 'Here they are.'];
            $this->process();
        }

        $this->assertSame(2, $this->metaSends()->count(), 'Original plus one resend; the daily cap of 2 then blocks.');
    }

    public function test_server_resend_never_retries_an_uncertain_delivery(): void
    {
        $this->qualifiedInbound('Yachts?', 'wamid.IN-S20');
        $this->metaQueue[] = new \Illuminate\Http\Client\ConnectionException('timed out');
        $this->aiQueue[] = ['reply' => 'Here are options.', 'catalog_products' => ['K1', 'K2']];
        $this->process();
        $attempts = $this->metaAttempts;

        Carbon::setTestNow(now()->addMinutes(15));
        $this->inbound('I did not get the options, can you send again?', 'wamid.IN-S21');
        $this->aiQueue[] = ['reply' => 'Here they are.'];
        $this->process();

        $this->assertSame($attempts, $this->metaAttempts, 'An uncertain catalog send is never retried.');
    }

    public function test_hindi_service_and_city_discover_the_same_options_as_english(): void
    {
        $in = $this->inbound('मुझे गोवा में यॉट चाहिए, 6 लोग', 'wamid.IN-H1');
        $this->assertSame('yacht', WhatsAppConversation::findOrFail($in['conversation_id'])->ai_state['service_family'] ?? null);

        $this->aiQueue[] = function ($request) {
            $instructions = (string) data_get($request->data(), 'instructions');
            $this->assertStringContainsString('K1 | Bay Star Yacht in Goa | ', $instructions);
            $this->assertStringContainsString('K2 | Sea Queen Yacht in Goa | ', $instructions);

            return ['reply' => 'गोवा में ये यॉट विकल्प हैं।', 'product' => 'N/A', 'catalog_products' => ['K1', 'K2']];
        };
        $this->process();

        $this->assertSame(1, $this->metaSends()->count());
    }

    public function test_hindi_city_alone_without_a_known_service_offers_nothing(): void
    {
        $this->inbound('मुझे गोवा जाना है', 'wamid.IN-H2');
        $this->aiQueue[] = function ($request) {
            $this->assertStringNotContainsString('K1 |', (string) data_get($request->data(), 'instructions'));

            return ['reply' => 'आप कौन सी सेवा चाहते हैं?'];
        };
        $this->process();

        $this->assertSame(0, $this->metaSends()->count());
    }

    public function test_handoff_after_an_explicit_pick_is_recorded_as_booking_intent(): void
    {
        $in = $this->inbound('Yacht in Goa for 6 people', 'wamid.IN-B1');
        $this->aiQueue[] = ['reply' => 'Two options for you.', 'city' => 'Goa', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        $this->inbound('Sea Queen wala lenge', 'wamid.IN-B2');
        $this->aiQueue[] = ['reply' => 'Great choice, our team will help you next.', 'selected_catalog_option' => 'K2', 'needs_human' => true, 'needs_human_reason' => 'Customer has chosen an option'];
        $this->process();

        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);
        $this->assertSame('HUMAN', strtoupper((string) $conversation->conversation_owner));
        $this->assertSame('booking_intent', $conversation->handoff_reason);
    }

    public function test_handoff_without_a_pick_keeps_the_generic_reason(): void
    {
        $in = $this->inbound('Yacht in Goa for 6 people', 'wamid.IN-B10');
        $this->aiQueue[] = ['reply' => 'Two options for you.', 'city' => 'Goa', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        $this->inbound('Hmm, let me think about the visa', 'wamid.IN-B11');
        $this->aiQueue[] = ['reply' => 'Our team will help you.', 'needs_human' => true, 'needs_human_reason' => 'Customer has a question we cannot answer'];
        $this->process();

        $this->assertSame('ai_requested_handoff', WhatsAppConversation::findOrFail($in['conversation_id'])->handoff_reason);
    }

    public function test_catalog_body_text_uses_whatsapp_formatting(): void
    {
        $this->qualifiedInbound('Yachts?', 'wamid.IN-F1');
        $this->aiQueue[] = ['reply' => "Two options:\n1. **Bay Star**: classic cruise\n2. **Sea Queen**: sunset cruise", 'catalog_products' => ['K1', 'K2']];
        $this->process();

        $this->assertSame("Two options:\n1. *Bay Star*: classic cruise\n2. *Sea Queen*: sunset cruise", data_get($this->metaSends()->first()[0]->data(), 'interactive.body.text'));
    }

    // ------------------------------------------------------------------
    // Findings C, E, F, G and the data-driven service family (2026-12-26)
    // ------------------------------------------------------------------

    private function threeMorePricedYachts(): void
    {
        foreach (['coral-goa-yacht' => 1500000, 'pearl-goa-yacht' => 1800000, 'royal-goa-yacht' => 4000000] as $id => $price) {
            $this->catalogItem($id, ucfirst(strtok($id, '-')).' Yacht in Goa')->forceFill(['price_minor' => $price])->save();
        }
    }

    private function lastWhatCrmText(): string
    {
        return (string) data_get(Http::recorded(fn ($r) => str_contains($r->url(), 'send-message'))->last()[0]->data(), 'messageObject.text.body');
    }

    public function test_e_nothing_within_budget_offers_at_most_three_closest_with_the_gap(): void
    {
        $this->threeMorePricedYachts();
        $candidates = app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class);
        $offer = $candidates->forReply(\App\Models\Product::query()->get(), ['service_family' => 'yacht', 'city' => 'Goa', 'budget' => '10k']);

        $this->assertCount(3, $offer['map'], 'At most three alternatives.');
        $this->assertSame([1200000, 1200000, 1500000], array_column($offer['meta']['refs'], 'price_minor'), 'Closest first.');
        $this->assertSame([200000, 200000, 500000], array_column($offer['meta']['refs'], 'budget_gap_minor'));
        $this->assertSame(2, $offer['meta']['excluded']['budget']);
        $this->assertTrue($offer['meta']['excluded']['budget_none_within']);
        $this->assertArrayNotHasKey('budget_strict', $offer['meta']['excluded']);
        $this->assertStringContainsString('| budget: above your budget by {{catalog_budget_gap:K1}}', $offer['lines'][0]);
    }

    public function test_e_within_budget_options_come_first_and_carry_no_gap(): void
    {
        $this->threeMorePricedYachts();
        $offer = app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class)
            ->forReply(\App\Models\Product::query()->get(), ['service_family' => 'yacht', 'city' => 'Goa', 'budget' => 'around 15k']);

        $prices = array_column($offer['meta']['refs'], 'price_minor');
        sort($prices);
        $this->assertSame([1200000, 1200000, 1500000], $prices, 'Only the options within budget.');
        $this->assertSame([null, null, null], array_column($offer['meta']['refs'], 'budget_gap_minor'));
        $this->assertStringContainsString('| budget: within your budget', implode("\n", $offer['lines']));
    }

    public function test_e_strict_budget_is_respected_and_sends_no_cards(): void
    {
        $candidates = app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class);
        $offer = $candidates->forReply(\App\Models\Product::query()->get(), ['service_family' => 'yacht', 'city' => 'Goa'], 'Yacht in Goa, maximum 10000 budget, not more than that');
        $this->assertTrue($offer['meta']['excluded']['budget_strict']);
        $this->assertStringContainsString('above your stated maximum by {{catalog_budget_gap:K1}}', $offer['lines'][0]);

        $this->assertTrue($candidates->budgetIsStrict(['budget' => '10k tak hi']));
        $this->assertTrue($candidates->budgetIsStrict(['budget' => '10000 से ज़्यादा नहीं']));
        $this->assertFalse($candidates->budgetIsStrict(['budget' => 'around 10k']));
        $this->assertFalse($candidates->budgetIsStrict(['budget' => 'under 10k']));
        $this->assertFalse($candidates->budgetIsStrict(['budget' => '10k', '_budget_text' => 'max 6 people. Budget 10k']), '"max" about the group does not make the budget strict.');

        $in = $this->inbound('Yacht in Goa for 4, max budget 10000, not more than that', 'wamid.IN-E1');
        $this->setState($in['conversation_id'], ['service_family' => 'yacht', 'city' => 'Goa']);
        $this->aiQueue[] = ['reply' => 'Nothing fits within your maximum. The closest is {{catalog_price:K1}}, {{catalog_budget_gap:K1}} above it. Would you like to see it?', 'catalog_products' => ['K1']];
        $this->process();

        $this->assertSame(0, $this->metaSends()->count(), 'No cards above a strict maximum.');
        $this->assertSame('Nothing fits within your maximum. The closest is ₹12,000, ₹2,000 above it. Would you like to see it?', $this->lastWhatCrmText());
    }

    public function test_e_per_person_budget_is_never_compared_with_an_unknown_price_basis(): void
    {
        $offer = app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class)
            ->forReply(\App\Models\Product::query()->get(), ['service_family' => 'yacht', 'city' => 'Goa', 'budget' => '5000 per person']);

        $this->assertCount(2, $offer['map'], 'Nothing filtered on a per-person budget.');
        $this->assertTrue($offer['meta']['excluded']['budget_per_person']);
        $this->assertStringContainsString('| budget: per-person budget, price basis not confirmed', $offer['lines'][0]);
        $this->assertNull($offer['meta']['refs']['K1']['budget_gap_minor']);
    }

    public function test_e_an_unverified_gap_token_rejects_the_reply(): void
    {
        $in = $this->inbound('Yacht in Goa, budget around 15k', 'wamid.IN-E2');
        $this->setState($in['conversation_id'], ['service_family' => 'yacht', 'city' => 'Goa']);
        // Both options are within budget: no gap exists for K1.
        $this->aiQueue[] = ['reply' => 'Bay Star is {{catalog_budget_gap:K1}} above your budget.', 'catalog_products' => []];
        $this->process();

        $this->assertSame(0, $this->whatCrmSends(), 'An invented gap is never sent.');
        $this->assertSame('ai_reply_rejected_unverified_catalog_budget_gap', WhatsAppConversation::findOrFail($in['conversation_id'])->handoff_reason);
    }

    public function test_f_availability_alone_keeps_the_conversation_with_the_ai(): void
    {
        $in = $this->inbound('Is the yacht in Goa available this Saturday?', 'wamid.IN-F10');
        $this->aiQueue[] = ['reply' => 'Our team will contact you to confirm the slot.', 'needs_human' => true, 'needs_human_reason' => 'availability_check'];
        $this->process();

        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);
        $this->assertNotSame('HUMAN', strtoupper((string) $conversation->conversation_owner));
        $this->assertNull($conversation->handoff_reason);
        $this->assertSame(\App\Services\WhatsApp\WhatsAppSafeReplies::availabilityFallback('en', false), $this->lastWhatCrmText(), 'A handoff-style draft is replaced by the fixed availability reply.');
    }

    public function test_f_availability_reply_without_handoff_wording_is_kept(): void
    {
        $in = $this->inbound('Is Saturday possible for the Goa yacht?', 'wamid.IN-F11');
        $this->aiQueue[] = ['reply' => 'Our team confirms availability before booking. How many guests will join?', 'needs_human' => true, 'needs_human_reason' => 'Customer asked about slot availability'];
        $this->process();

        $this->assertNotSame('HUMAN', strtoupper((string) WhatsAppConversation::findOrFail($in['conversation_id'])->conversation_owner));
        $this->assertSame('Our team confirms availability before booking. How many guests will join?', $this->lastWhatCrmText());
    }

    /** @dataProvider mandatoryHandoffs */
    public function test_f_mandatory_triggers_keep_priority(string $reason, string $expected): void
    {
        $in = $this->inbound('Is Saturday available?', 'wamid.IN-F2'.md5($reason));
        $this->aiQueue[] = ['reply' => 'Our team will help you.', 'needs_human' => true, 'needs_human_reason' => $reason];
        $this->process();

        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);
        $this->assertSame('HUMAN', strtoupper((string) $conversation->conversation_owner));
        $this->assertSame($expected, $conversation->handoff_reason);
    }

    public function mandatoryHandoffs(): array
    {
        return [
            'human request' => ['customer_requested_human', 'customer_requested_human'],
            'discount' => ['discount_approval_request', 'discount_approval_request'],
            'booking with a date' => ['ready_to_book', 'booking_intent'],
            'urgent' => ['urgent_air_ambulance', 'urgent_air_ambulance'],
            'charter quote' => ['availability for a charter quote', 'ai_requested_handoff'],
        ];
    }

    public function test_f_budget_alone_is_not_a_handoff(): void
    {
        $in = $this->inbound('My budget is only 8k', 'wamid.IN-F30');
        $this->aiQueue[] = ['reply' => 'I am connecting you with our team.', 'needs_human' => true, 'needs_human_reason' => 'budget below catalog prices'];
        $this->process();

        $this->assertNotSame('HUMAN', strtoupper((string) WhatsAppConversation::findOrFail($in['conversation_id'])->conversation_owner));
        $this->assertSame(\App\Services\WhatsApp\WhatsAppSafeReplies::budgetKeepHelping('en'), $this->lastWhatCrmText());
    }

    public function test_c_a_refused_resend_sends_the_safe_line_instead_of_sharing_again(): void
    {
        $this->qualifiedInbound('Yachts?', 'wamid.IN-C10');
        $this->aiQueue[] = ['reply' => 'Here are options.', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        Carbon::setTestNow(now()->addSeconds(30));
        $this->inbound('Please send those options again', 'wamid.IN-C11');
        $this->aiQueue[] = ['reply' => 'Sharing the options again now!', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        $this->assertSame(1, $this->metaSends()->count());
        $this->assertSame(\App\Services\WhatsApp\WhatsAppSafeReplies::resendRefused('en'), $this->lastWhatCrmText());

        // Not a resend request: the AI's own text goes as before.
        Carbon::setTestNow(now()->addMinutes(5));
        $this->inbound('Ok, thanks', 'wamid.IN-C12');
        $this->aiQueue[] = ['reply' => 'Those are the options above. Which one do you prefer?', 'catalog_products' => ['K1', 'K2']];
        $this->process();
        $this->assertSame('Those are the options above. Which one do you prefer?', $this->lastWhatCrmText());
    }

    public function test_c_a_refused_resend_after_an_uncertain_send_claims_no_delivery(): void
    {
        $this->qualifiedInbound('Yachts?', 'wamid.IN-C20');
        $this->aiQueue[] = ['reply' => 'Here are options.', 'catalog_products' => ['K1', 'K2']];
        $this->process();
        // The provider later could not confirm that send (for example a
        // status webhook): its delivery is uncertain.
        WhatsAppAiReplyBatch::query()->where('delivery_channel', 'meta_catalog')->update(['catalog_delivery_status' => 'uncertain']);

        Carbon::setTestNow(now()->addSeconds(30));
        $this->inbound('Please send those options again', 'wamid.IN-C21');
        $this->aiQueue[] = ['reply' => 'Sharing the options again now!', 'catalog_products' => ['K1', 'K2']];
        $this->process();

        $this->assertSame(1, $this->metaSends()->count(), 'Never resent.');
        $sent = $this->lastWhatCrmText();
        $this->assertSame(\App\Services\WhatsApp\WhatsAppSafeReplies::resendRefused('en', false), $sent);
        $this->assertStringNotContainsString('shared', $sent);
        $this->assertStringNotContainsString('scroll up', $sent);
    }
    public function test_g_generic_ending_is_removed_and_nothing_is_added(): void
    {
        $in = $this->inbound('Yacht in Goa for 4?', 'wamid.IN-G1');
        $this->aiQueue[] = ['reply' => "Bay Star suits a group of 4. Which date are you planning?\nLet me know if you need anything else! 😊"];
        $this->process();
        $this->assertSame('Bay Star suits a group of 4. Which date are you planning?', $this->lastWhatCrmText());
        $this->assertNotNull($in['conversation_id']);
    }

    public function test_family_stored_on_the_product_drives_discovery(): void
    {
        require_once database_path('migrations/2026_12_28_100000_add_ai_service_family_to_products_table.php');
        (new \AddAiServiceFamilyToProductsTable())->up();

        $doDham = \App\Models\Product::query()->create(['id' => (string) Str::uuid(), 'product' => 'Do Dham Yatra by Helicopter', 'status' => 1]);
        $this->catalogItem('do-dham-heli', 'Do Dham Helicopter')->forceFill(['product_id' => (string) $doDham->id, 'mapping_notes' => ['city:dehradun']])->save();
        $families = app(\App\Services\WhatsApp\ProductServiceFamilyService::class);
        $candidates = app(\App\Services\WhatsApp\MetaCloud\CatalogCandidateService::class);
        $state = ['service_family' => 'pilgrimage', 'city' => 'Dehradun'];

        $this->assertSame(['family' => null, 'source' => 'none'], $families->resolve($doDham->fresh()));
        $this->assertSame([], $candidates->forReply(\App\Models\Product::query()->get(), $state)['map'], 'Not recognised from its name.');

        $families->set($doDham->fresh(), 'pilgrimage', null, 'Test Owner');
        $this->assertSame(['family' => 'pilgrimage', 'source' => 'data'], $families->resolve($doDham->fresh()));
        $this->assertSame(['do-dham-heli'], array_column($candidates->forReply(\App\Models\Product::query()->get(), $state)['meta']['refs'], 'retailer_id'));
        $this->assertSame('Test Owner', $doDham->fresh()->ai_family_updated_by);

        // Exclusion wins over a name-based family.
        $families->set($this->goaYacht->fresh(), null, false, 'Test Owner');
        $this->assertSame(['family' => null, 'source' => 'excluded'], $families->resolve($this->goaYacht->fresh()));
        $this->assertSame([], $candidates->forReply(\App\Models\Product::query()->get(), ['service_family' => 'yacht', 'city' => 'Goa'])['map']);

        $this->expectException(\InvalidArgumentException::class);
        $families->set($doDham->fresh(), 'made_up_family', null, 'Test Owner');
    }

    public function test_without_the_family_migration_discovery_is_unchanged(): void
    {
        $families = app(\App\Services\WhatsApp\ProductServiceFamilyService::class);
        $this->assertFalse($families->columnsAvailable());
        $this->assertSame([], $families->selectColumns());
        $this->assertSame(['family' => 'yacht', 'source' => 'name'], $families->resolve($this->goaYacht));
    }
    private function catalogItem(string $retailerId, string $name): MetaCatalogProduct
    {
        return MetaCatalogProduct::query()->create([
            'catalog_id' => self::CATALOG,
            'retailer_id' => $retailerId,
            'meta_product_id' => (string) (10 ** 15 + crc32($retailerId)),
            'name' => $name,
            'availability' => 'in stock',
            'visibility' => 'published',
            'price_minor' => 1200000,
            'currency' => 'INR',
            'content_hash' => hash('sha256', $retailerId),
            'is_present' => true,
            'first_seen_at' => now()->subDay(),
            'last_seen_at' => now()->subHour(),
            'mapping_status' => MetaCatalogProduct::MAPPING_MAPPED,
            'product_id' => (string) $this->goaYacht->id,
            'website_service_type_id' => 41,
            'mapping_notes' => ['city:goa'],
            'price_conflict' => false,
        ]);
    }

    private function inbound(string $body, string $providerId, string $number = '+91 98765 43219'): array
    {
        return app(WhatCrmMessageIngestionService::class)->process([
            'message_id' => $providerId,
            'chat_id' => 'chat-catalog-'.preg_replace('/\D/', '', $number),
            'number' => $number,
            'customer_name' => 'Synthetic Customer',
            'message' => $body,
            'message_type' => 'text',
            'direction' => 'incoming',
            'message_at' => now()->toIso8601String(),
            'status' => 'delivered',
        ]);
    }

    // ------------------------------------------------------------------
    // Transport: catalog cards use the direct Meta Cloud API only
    // ------------------------------------------------------------------

    public function test_catalog_cards_go_only_to_the_meta_cloud_api_and_never_through_whatcrm(): void
    {
        $result = $this->qualifiedInbound('Yachts?', 'wamid.TR-1');
        $this->aiQueue[] = ['reply' => 'Here are two yachts in Goa.', 'catalog_products' => ['K1', 'K2']];

        $this->process();

        $this->assertSame(1, $this->metaSends()->count(), 'One native catalog message to the Graph API.');
        [$request] = $this->metaSends()->first();
        $this->assertStringContainsString('/'.self::PHONE_NUMBER_ID.'/messages', $request->url(), 'Sent from the configured Sales phone number ID.');
        $this->assertSame(0, Http::recorded(fn ($request) => str_contains($request->url(), '/send-message'))->count(), 'Nothing goes through WhatCRM for this reply.');

        $batch = WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id']);
        $stored = WhatsAppMessage::query()->where('provider_message_id', $batch->provider_message_id)->sole();
        $this->assertSame('meta_cloud_api', data_get($stored->raw_payload, 'transport'));
        $this->assertStringNotContainsString(self::TOKEN, json_encode($stored->raw_payload), 'No credential in the stored record.');
    }

    public function test_whatcrm_outbound_service_has_no_catalog_path(): void
    {
        $this->assertFalse(method_exists(\App\Services\WhatCrmOutboundMessageService::class, 'sendSalesCatalogMessage'));
    }

    // ------------------------------------------------------------------
    // Options presented in text must carry their cards
    // ------------------------------------------------------------------

    private function sentRetailerIds(): array
    {
        $payload = $this->metaSends()->first()[0]->data();

        return array_values(array_filter(array_merge(
            [data_get($payload, 'interactive.action.product_retailer_id')],
            array_column((array) data_get($payload, 'interactive.action.sections.0.product_items', []), 'product_retailer_id')
        )));
    }

    public function test_reply_presenting_options_without_cards_gets_the_top_ranked_offered_cards(): void
    {
        $this->qualifiedInbound('Yachts in Goa for 6?', 'wamid.OC-1');
        $this->aiQueue[] = ['reply' => 'Here are some yacht options in Goa for your group of 6.', 'catalog_products' => []];

        $this->process();

        $this->assertSame(1, $this->metaSends()->count(), 'The cards the reply presents are attached.');
        $this->assertSame(0, $this->whatCrmSends(), 'Still one logical reply.');
        $this->assertSame(['bay-star-goa-yacht', 'sea-queen-goa-yacht'], $this->sentRetailerIds());
    }

    public function test_reply_naming_one_offered_option_gets_only_that_card(): void
    {
        $this->qualifiedInbound('Yachts in Goa?', 'wamid.OC-2');
        $this->aiQueue[] = ['reply' => 'Here is a lovely option for you: *Sea Queen Yacht* for a relaxed evening.', 'catalog_products' => []];

        $this->process();

        $this->assertSame(['sea-queen-goa-yacht'], $this->sentRetailerIds());
    }

    public function test_reply_that_does_not_present_options_or_hands_off_gets_no_cards(): void
    {
        $this->qualifiedInbound('Yachts in Goa?', 'wamid.OC-3');
        $this->aiQueue[] = ['reply' => 'Happy to help! Which date are you planning for?', 'catalog_products' => []];
        $this->process();
        $this->assertSame(0, $this->metaSends()->count(), 'A question is not a presentation of options.');

        $this->qualifiedInbound('Book the yacht options you showed', 'wamid.OC-4');
        $this->aiQueue[] = ['reply' => 'Here are the next steps; our team will call you about these options.', 'catalog_products' => [], 'needs_human' => true, 'handoff_reason' => 'booking_intent'];
        $this->process();
        $this->assertSame(0, $this->metaSends()->count(), 'A handoff never attaches cards.');
    }

    public function test_options_presented_after_a_rejected_catalog_send_are_named_in_the_text_fallback(): void
    {
        $result = $this->qualifiedInbound('Yachts?', 'wamid.OC-5');
        $this->aiQueue[] = ['reply' => 'Here are two yacht options for you.', 'catalog_products' => ['K1', 'K2']];
        $this->metaQueue[] = ['__status' => 400, 'body' => ['error' => ['code' => 131009, 'message' => 'Parameter value is not valid']]];

        $this->process();

        $text = Http::recorded(fn ($request) => str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message'))->first()[0]->data();
        $body = (string) data_get($text, 'messageObject.text.body');
        $this->assertStringContainsString('Here are two yacht options for you.', $body);
        $this->assertStringContainsString('• Bay Star Yacht in Goa', $body, 'No claim of cards that were not delivered.');
        $this->assertStringContainsString('• Sea Queen Yacht in Goa', $body);
        $this->assertSame($body, WhatsAppAiReplyBatch::findOrFail($result['ai_reply_batch_id'])->outbound_body);
    }


    private function qualifiedInbound(string $body, string $providerId): array
    {
        $result = $this->inbound($body, $providerId);
        $this->setState($result['conversation_id'], ['product_id' => (string) $this->goaYacht->id, 'city' => 'Goa']);

        return $result;
    }

    private function setState(string $conversationId, array $state): void
    {
        $conversation = WhatsAppConversation::findOrFail($conversationId);
        $conversation->ai_state = array_merge((array) $conversation->ai_state, $state);
        $conversation->save();
    }

    private function process(): void
    {
        Carbon::setTestNow(now()->addSeconds(11));
        app(WhatsAppAiReplyService::class)->processDue();
    }

    private function metaSends()
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'graph.facebook.com') && $request->method() === 'POST');
    }

    private function whatCrmSends(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message'))->count();
    }
}
