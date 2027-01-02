<?php

namespace Tests\Unit;

use App\Models\MetaCatalogProduct;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatsApp\CustomerLanguage;
use App\Services\WhatsApp\InboundMessageContent;
use App\Services\WhatsApp\ProductPhotoService;
use App\Services\WhatsApp\WhatsAppAiReplyGuardService;
use App\Services\WhatsAppAiReplyService;
use Carbon\Carbon;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Knowledge\KnowledgeSqliteTestCase;

/**
 * Sales AI end to end with every external call faked, in the production
 * transport mode (WhatCRM only, native Meta cards off): price references,
 * reply language, product photos, inbound artefacts and provider answers.
 *
 * The "img:" and "{{{senderMessage}}}" texts are the two artefacts reported
 * from production. They prove the CRM's handling, not what WhatCRM sends.
 */
class WhatsAppSalesAcceptanceTest extends KnowledgeSqliteTestCase
{
    private const CATALOG = '1843230583459016';

    /** @var array<int, array> */
    private array $ai = [];

    /** @var array<int, mixed> */
    private array $provider = [];

    /** @var callable|null */
    private $graph = null;

    private int $attempts = 0;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        require_once database_path('migrations/2026_12_27_100000_add_meta_catalog_messaging.php');
        (new \AddMetaCatalogMessaging())->up();
        $this->createReadyAiSetting('Reply for Accretion Aviation.', 4, 20);

        config()->set('meta_catalog.catalog_id', self::CATALOG);
        config()->set('meta_catalog.send_enabled', false);

        Http::fake(function ($request) {
            if (str_starts_with($request->url(), 'https://api.openai.com/')) {
                return Http::response(['output_text' => json_encode(array_shift($this->ai) ?? ['reply' => 'Happy to help with your trip.'])], 200);
            }

            if (str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message')) {
                $this->attempts++;
                $next = $this->provider !== [] ? array_shift($this->provider) : ['success' => true, 'message' => 'Message sent successfully!'];

                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return Http::response($next, 200);
            }

            if ($this->graph !== null && str_contains($request->url(), 'graph.facebook.com') && $request->method() === 'GET') {
                return Http::response(($this->graph)($request), 200);
            }

            return Http::response(['error' => 'unexpected outbound call'], 599);
        });

        $this->yacht('bay-star-goa-yacht', 'Bay Star Yacht in Goa', 1200000);
        $this->yacht('sea-queen-goa-yacht', 'Sea Queen Yacht in Goa', 1850000);
    }

    // Prices -----------------------------------------------------------

    public function test_a_product_id_price_reference_becomes_the_one_verified_price(): void
    {
        MetaCatalogProduct::query()->where('retailer_id', 'sea-queen-goa-yacht')->delete();
        $this->talk('What is the price of the Goa yacht?', ['reply' => 'It is {{price:'.$this->goaYacht->id.'}}. How many guests?']);

        $this->assertSame('It is ₹12,000. How many guests?', $this->lastText());
        $this->assertStillWithAi();
    }

    public function test_an_ambiguous_product_id_lists_every_verified_price_instead_of_guessing(): void
    {
        $this->talk('What is the price of the Goa yacht?', ['reply' => 'It is {{price:'.$this->goaYacht->id.'}}.']);

        $this->assertStringContainsString('*Bay Star Yacht in Goa*: ₹12,000', $this->lastText());
        $this->assertStringContainsString('*Sea Queen Yacht in Goa*: ₹18,500', $this->lastText());
        $this->assertDoesNotMatchRegularExpression('/per (?:person|hour|aircraft)/i', $this->lastText(), 'The basis is not in the catalog.');
        $this->assertStillWithAi();
    }

    /** @dataProvider brokenReferences */
    public function test_no_broken_reference_reaches_the_customer(string $reply): void
    {
        $this->talk('What is the price?', ['reply' => $reply]);

        $this->assertClean($this->lastText());
        $this->assertStringContainsString('₹12,000', $this->lastText());
        $this->assertStillWithAi();
    }

    public function brokenReferences(): array
    {
        return [
            'reported production token' => ['The price is {{price:3da3b3c0-ca18-43ff-8ec3-31f484ed4207}}.'],
            'unknown number' => ['The price is {{price:99999}}.'],
            'unknown ref' => ['The price is {{price:K9}}.'],
            'name instead of an ID' => ['The price is {{price:gangtok}}.'],
            'unclosed' => ['The price is {{price:12.'],
            'single brace' => ['The price is {price:12}.'],
            'template' => ['The price is ${price}.'],
            'bare ID' => ['The price is 3da3b3c0-ca18-43ff-8ec3-31f484ed4207.'],
            'withheld marker' => ['The price is [amount withheld: use catalog price].'],
        ];
    }

    public function test_a_correct_price_copied_from_an_earlier_message_is_verified_not_handed_off(): void
    {
        $this->talk('rahul@example.com', ['reply' => "Thank you. The options are:\n1. *Bay Star Yacht*: up to 10 guests, ₹12,000\n2. *Sea Queen Yacht*\n   - Price: ₹18,500\n\nWhich one do you like?"]);

        $this->assertStringContainsString('₹12,000', $this->lastText());
        $this->assertStringContainsString('₹18,500', $this->lastText());
        $this->assertStillWithAi();
    }

    /** @dataProvider wronglyCopiedPrices */
    public function test_a_copied_price_of_another_option_or_amount_is_never_sent(string $reply, string $wrong): void
    {
        $this->talk('Hello', ['reply' => $reply]);

        $this->assertStringNotContainsString($wrong, collect($this->sentPayloads())->pluck('messageObject.text.body')->implode("\n"));
    }

    public function wronglyCopiedPrices(): array
    {
        return [
            'swapped' => ['The *Bay Star Yacht* is ₹18,500.', '*Bay Star Yacht* is ₹18,500'],
            'changed' => ['The *Bay Star Yacht* is ₹11,000.', '₹11,000'],
            'no option named' => ['It costs ₹12,000.', 'It costs ₹12,000'],
            'next entry' => ["1. *Bay Star Yacht*\n2. *Dream Boat*: ₹12,000", '*Dream Boat*: ₹12,000'],
        ];
    }

    public function test_whole_boat_is_confirmed_only_when_the_catalog_says_so(): void
    {
        $reply = ['reply' => 'The price is for the whole boat, not per person. *Bay Star Yacht*: {{catalog_price:K1}}.'];
        MetaCatalogProduct::query()->where('retailer_id', 'sea-queen-goa-yacht')->delete();
        MetaCatalogProduct::query()->update(['description' => 'Private 2-hour charter. Price is for the whole boat.']);
        $this->talk('Is that per person?', $reply);
        $this->assertStringContainsString('not per person. *Bay Star Yacht*: ₹12,000', $this->lastText());
        $this->assertStillWithAi();

        MetaCatalogProduct::query()->update(['description' => 'A lovely yacht.']);
        $sent = $this->attempts;
        $this->talk('Is that per person?', $reply);
        $this->assertStringNotContainsString('whole boat', json_encode(array_slice($this->sentPayloads(), $sent)));
    }

    public function test_a_wrong_cheapest_option_is_corrected(): void
    {
        $this->talk('Which one is cheapest?', ['reply' => 'The cheapest option is the *Sea Queen Yacht* at ₹18,500.']);
        $this->assertStringStartsWith("The lowest price is:\n• *Bay Star Yacht in Goa*: ₹12,000", $this->lastText());
        $this->assertStringContainsString('lowest first: K1 < K2', $this->aiRequests()[0]);

        $this->talk('Which one is cheapest?', ['reply' => 'The cheapest is the *Bay Star Yacht* at ₹12,000.']);
        $this->assertSame('The cheapest is the *Bay Star Yacht* at ₹12,000.', $this->lastText());
    }

    public function test_an_invented_price_basis_is_left_out(): void
    {
        $this->talk('What does a helicopter to Gangtok cost?', ['reply' => 'Our team gives the exact quote. Generally, the price is based on per person. Which date suits you?']);

        $this->assertSame('Our team gives the exact quote. Which date suits you?', $this->lastText());
    }

    public function test_a_custom_charter_price_question_collects_the_missing_details(): void
    {
        MetaCatalogProduct::query()->delete();
        $this->talk('Helicopter from Bagdogra to Gangtok, what is the price?', [
            'reply' => 'The price is {{price:3da3b3c0-ca18-43ff-8ec3-31f484ed4207}}.',
        ], ['service_family' => 'private_helicopter_charter', 'product_id' => null, 'city' => null, 'origin' => 'Bagdogra', 'destination' => 'Gangtok']);

        $this->assertClean($this->lastText());
        $this->assertStringNotContainsString('₹', $this->lastText(), 'No verified price: none is stated.');
        $this->assertStringContainsString('the date', $this->lastText());
        $this->assertStringNotContainsString('starting city', $this->lastText(), 'Given details are not asked again.');
        $this->assertStillWithAi();
    }

    public function test_a_price_question_without_a_known_service_asks_which_one(): void
    {
        MetaCatalogProduct::query()->delete();
        $this->talk('Price please', ['reply' => 'It is {{price:99999}}.'], ['product_id' => null, 'city' => null]);

        $this->assertSame('The exact price for this is prepared by our team for your requirement. Please share: the service and the city.', $this->lastText());
        $this->assertStillWithAi();
    }

    public function test_a_complete_custom_charter_goes_to_a_person_for_the_quotation(): void
    {
        MetaCatalogProduct::query()->delete();
        $this->talk('What is the price?', ['reply' => 'It is {{price:3da3b3c0-ca18-43ff-8ec3-31f484ed4207}}.'], [
            'service_family' => 'private_helicopter_charter', 'product_id' => null, 'city' => null,
            'origin' => 'Bagdogra', 'destination' => 'Gangtok', 'date' => '12 January', 'passengers' => 4,
        ]);

        $this->assertSame('HUMAN', strtoupper((string) $this->conversation()->conversation_owner));
        $this->assertStringNotContainsString('price:', json_encode($this->sentPayloads()));
    }

    /** @dataProvider priceDraftsThatUsedToHandOver */
    public function test_a_rejected_price_draft_is_replaced_by_verified_prices(string $text, array $reply): void
    {
        $this->talk($text, $reply);

        $this->assertStillWithAi();
        $this->assertStringContainsString('₹12,000', $this->lastText());
        $this->assertDoesNotMatchRegularExpression('/15,000|per person|GST|special/i', $this->lastText());
    }

    public function priceDraftsThatUsedToHandOver(): array
    {
        $asks = fn (string $reason) => ['reply' => 'Our team will share the price with you.', 'needs_human' => true, 'needs_human_reason' => $reason];

        return [
            'invented amount' => ['Goa yacht price?', ['reply' => 'The yacht is ₹15,000.']],
            'invented amount, other words' => ['Tell me about the yacht', ['reply' => 'The yacht is ₹15,000.']],
            'per person' => ['Goa yacht price?', ['reply' => 'Bay Star Yacht is {{catalog_price:K1}} per person.']],
            'gst' => ['Goa yacht price?', ['reply' => 'Bay Star Yacht is {{catalog_price:K1}} plus GST.']],
            'special price' => ['Goa yacht price?', ['reply' => 'A special price of {{catalog_price:K1}}.']],
            'how much' => ['How much for the Goa yacht?', $asks('price enquiry')],
            'free-text reason' => ['Goa yacht price?', $asks('Customer is asking for price')],
            'code reason' => ['Goa yacht price?', $asks('price_confirmation_required')],
            'quotation' => ['Goa yacht price?', $asks('customer asked for quotation')],
            'no reason' => ['Goa yacht kitne ka hai?', $asks('')],
            'broken token and person requested' => ['Goa yacht price?', ['reply' => 'It is {{price:99999}}.', 'needs_human' => true, 'needs_human_reason' => 'price not verified']],
        ];
    }

    public function test_a_broken_price_without_any_verified_price_asks_for_details(): void
    {
        MetaCatalogProduct::query()->delete();
        $this->talk('Tell me about the yacht', ['reply' => 'It is {{price:99999}}.'], ['service_family' => 'yacht']);

        $this->assertStillWithAi();
        $this->assertClean($this->lastText());
    }

    /** @dataProvider mandatoryHandovers */
    public function test_real_handovers_still_reach_a_person(string $text, string $reason): void
    {
        $this->talk($text, ['reply' => 'Our team will help you.', 'needs_human' => true, 'needs_human_reason' => $reason]);

        $this->assertSame('HUMAN', strtoupper((string) $this->conversation()->conversation_owner));
    }

    public function mandatoryHandovers(): array
    {
        return [
            'custom quote' => ['Price for a custom package?', 'customized quotation required'],
            'corporate' => ['Price for a corporate event?', 'corporate group pricing'],
            'discount' => ['Can I get a discount?', 'discount request on price'],
            'booking' => ['Price is fine, book it', 'customer wants to book at this price'],
            'refund' => ['I want a refund', 'refund of price paid'],
            'conflict' => ['Price?', 'price conflict in data'],
            'no reason, not about price' => ['Hmm okay', ''],
        ];
    }

    public function test_a_conflicting_or_stale_price_is_not_presented(): void
    {
        MetaCatalogProduct::query()->where('retailer_id', 'bay-star-goa-yacht')->update(['price_conflict' => true]);
        MetaCatalogProduct::query()->where('retailer_id', 'sea-queen-goa-yacht')->update(['last_seen_at' => now()->subDays(30)]);
        $this->talk('What is the price?', ['reply' => 'It is {{price:'.$this->goaYacht->id.'}}.']);

        $this->assertStringNotContainsString('₹12,000', json_encode($this->sentPayloads(), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('₹18,500', json_encode($this->sentPayloads(), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString((string) $this->goaYacht->id, json_encode($this->sentPayloads()));
    }

    public function test_the_last_check_before_the_provider_covers_every_kind_of_message(): void
    {
        $this->talk('Hello', ['reply' => 'Hello, how can I help?']);
        $before = $this->attempts;
        $batch = WhatsAppAiReplyBatch::query()->firstOrFail();

        foreach ([null, ['url' => 'https://cdn.example.com/a.jpg', 'name' => 'A']] as $image) {
            $this->assertSame('rejected', app(WhatsAppAiReplyService::class)
                ->claimAndDeliver($batch, 'It costs {{price:12}}.', null, null, null, $image));
        }

        $this->assertSame($before, $this->attempts, 'Nothing left the CRM.');
    }

    public function test_ordinary_text_and_links_are_not_mistaken_for_placeholders(): void
    {
        foreach ([
            'Bay Star is ₹12,000. Shall we go ahead?',
            'See https://airaccretion.com/p/3da3b3c0-ca18-43ff-8ec3-31f484ed4207 for details.',
            'Timing: [10 AM to 5 PM]. Price: ₹5,000 (incl. GST).',
            'कीमत ₹12,000 है।',
        ] as $text) {
            $this->assertFalse(WhatsAppAiReplyGuardService::hasUnresolvedPlaceholder($text), $text);
        }
    }

    // Language ---------------------------------------------------------

    /** @dataProvider conversations */
    public function test_the_reply_language_follows_the_customer(string $expected, array $oldestFirst, ?string $recorded = null): void
    {
        $this->assertSame($expected, CustomerLanguage::effective(array_reverse($oldestFirst), $recorded));
    }

    public function conversations(): array
    {
        return [
            'reported case' => ['en', ['Mujhe Goa mein yacht chahiye', 'I am sharing a Pdf which will have overview'], 'hinglish'],
            'hindi to english' => ['en', ['मुझे यॉट चाहिए', 'What is the price for four people?']],
            'english to hinglish' => ['hinglish', ['What is the price?', 'thoda sasta milega kya']],
            'hinglish to devanagari' => ['hi', ['kitna hai', 'कीमत बताइए']],
            'mixed hinglish' => ['hinglish', ['Price kitna hai for 4 people']],
            'english with a hindi service word' => ['en', ['I want to book the Char Dham yatra for my parents']],
            'email' => ['hi', ['मुझे यॉट चाहिए', 'rahul.shah@example.com']],
            'phone' => ['hinglish', ['yacht chahiye', '+91 98765 43210']],
            'date' => ['hinglish', ['yacht chahiye', '12 January 2027']],
            'emoji' => ['hi', ['मुझे यॉट चाहिए', '👍🙏']],
            'link' => ['hinglish', ['yacht chahiye', 'https://airaccretion.com/what-is-the-best-yacht']],
            'image marker' => ['hinglish', ['yacht chahiye', 'img:https://web.airaccretion.com/meta-media/example.jpeg|undefined']],
            'unresolved variable' => ['hinglish', ['yacht chahiye', '{{{senderMessage}}}']],
            'attachment label' => ['hi', ['मुझे यॉट चाहिए', '[image]']],
            'file name' => ['hinglish', ['yacht chahiye', 'the overview.pdf']],
            'name only' => ['hinglish', ['yacht chahiye', 'Rahul Shah']],
            'only neutral uses the record' => ['hi', ['9876543210'], 'Hindi'],
            'nothing known' => ['en', ['9876543210']],
            'explicit english stays' => ['en', ['Please reply in English', 'Goa mein kitna hai?']],
            'explicit hindi stays' => ['hinglish', ['hindi me baat karo', 'What is the price?']],
            'newest wish wins' => ['en', ['hindi me baat karo', 'English please', 'kitna hai']],
            'refused language' => ['en', ["I don't understand Hindi", 'kitna hai']],
            'gujarati is left to the model' => ['other', ['ketla rupiya thase? mane joiye chhe']],
        ];
    }

    public function test_the_model_gets_the_language_and_a_wrong_one_is_rewritten_once(): void
    {
        $this->talk('मुझे गोवा में यॉट चाहिए', ['reply' => 'ज़रूर, कितने लोग होंगे?']);
        $this->talk(
            'I am sharing a Pdf which will have overview',
            ['reply' => 'धन्यवाद, कृपया मुख्य जानकारी यहाँ लिख दीजिए।'],
            [],
            ['reply' => 'Thank you. Please type the main details here.']
        );

        $this->assertSame('Thank you. Please type the main details here.', $this->lastText());
        $this->assertStringContainsString('write the whole reply in English', $this->aiRequests()[1]);
        $this->assertCount(3, $this->aiRequests(), 'One rewrite, never more.');
        $this->assertSame('English', $this->conversation()->ai_state['language'] ?? null);
    }

    public function test_a_rewrite_that_changes_a_number_is_not_used(): void
    {
        $this->talk('What are the timings for the ride?', ['reply' => 'राइड 20 मिनट की है और आपका स्वागत है।'], [], ['reply' => 'The ride is 45 minutes long and you are welcome.']);

        $this->assertStringNotContainsString('45', $this->lastText());
    }

    public function test_fixed_price_reply_uses_the_language_of_the_conversation(): void
    {
        $this->talk('Goa yacht ka price kitna hai?', ['reply' => 'Price {{price:99999}} hai.']);

        $this->assertStringStartsWith('Price ye hai:', $this->lastText());
    }

    // Photos -----------------------------------------------------------

    public function test_a_photo_of_the_discussed_yacht_is_sent_with_the_documented_payload(): void
    {
        $this->photo('sea-queen-goa-yacht', 'https://cdn.example.com/yachts/sea-queen.jpg');
        $this->photo('bay-star-goa-yacht', 'https://cdn.example.com/yachts/bay-star.jpg');
        $this->talk('Which yacht do you suggest for 8 people?', ['reply' => 'I suggest *Sea Queen Yacht in Goa* for your group.']);
        $this->talk('Can I see the yacht pictures please?', ['reply' => 'Our team will share the photos with you.', 'needs_human' => true, 'needs_human_reason' => 'photos requested']);

        $this->assertSame([
            'messageObject' => [
                'messaging_product' => 'whatsapp',
                'to' => '919876543219',
                'type' => 'image',
                'image' => [
                    'link' => 'https://cdn.example.com/yachts/sea-queen.jpg',
                    'caption' => 'Here is a photo of *Sea Queen Yacht in Goa*. Does this option suit you?',
                ],
            ],
        ], $this->lastPayload());
        $this->assertSame(2, $this->attempts, 'One response per customer message.');
        $this->assertStillWithAi();
        $this->assertSame('image', WhatsAppMessage::query()->where('direction', 'outgoing')->where('message_type', 'image')->sole()->message_type);
    }

    public function test_a_webp_catalog_image_is_sent_as_metas_jpeg_copy(): void
    {
        config()->set('meta_catalog.access_token', 'test-catalog-token');
        $jpeg = 'https://scontent.example.net/v/bay.jpg?oe='.dechex(now()->addDays(4)->getTimestamp());
        $this->graph = fn ($request) => ['id' => '1', 'retailer_id' => 'bay-star-goa-yacht', 'image_cdn_urls' => [['key' => 'full', 'value' => $jpeg]]];
        $this->photo('bay-star-goa-yacht', 'https://www.accretionaviation.com/images/service/bay-1.webp');
        $this->talk('Bay Star photo please', ['reply' => 'Sure.']);

        $this->assertSame($jpeg, data_get($this->lastPayload(), 'messageObject.image.link'));

        // Another product's answer, or none at all, never becomes a photo.
        foreach ([['retailer_id' => 'other', 'image_cdn_urls' => [['value' => $jpeg]]], ['error' => ['code' => 190]]] as $answer) {
            $this->graph = fn () => $answer;
            $this->talk('Bay Star photo please', ['reply' => 'Sure.']);
            $this->assertStringContainsString('do not have a verified photo', $this->lastText());
        }
    }

    public function test_a_general_word_does_not_pick_another_yacht(): void
    {
        $this->yacht('dream-catamaran-goa', 'Dream Catamaran in Goa, 19 Guests', 4000000);
        MetaCatalogProduct::query()->update(['image_url' => 'https://cdn.example.com/other.jpg']);
        MetaCatalogProduct::query()->where('retailer_id', 'sea-queen-goa-yacht')->update(['name' => 'Sea Queen Yacht in Goa, 8 Guests', 'image_url' => 'https://cdn.example.com/sea-queen.jpg']);
        $this->talk('Yacht for 8 people?', ['reply' => 'I suggest the *Sea Queen Yacht*.']);
        $this->talk('Can I see the yacht pictures please?', ['reply' => 'Sure.']);

        $this->assertSame('https://cdn.example.com/sea-queen.jpg', data_get($this->lastPayload(), 'messageObject.image.link'));
    }

    public function test_yes_after_a_photo_shows_the_offered_one(): void
    {
        $this->photo('sea-queen-goa-yacht', 'https://cdn.example.com/yachts/sea-queen.jpg');
        $this->photo('bay-star-goa-yacht', 'https://cdn.example.com/yachts/bay-star.jpg');
        $this->talk('Show me yacht photos', ['reply' => 'Sure.']);
        $first = data_get($this->lastPayload(), 'messageObject.image.link');
        $this->talk('Yes please', ['reply' => 'Great.']);

        $this->assertNotNull(data_get($this->lastPayload(), 'messageObject.image.link'));
        $this->assertNotSame($first, data_get($this->lastPayload(), 'messageObject.image.link'));
    }

    public function test_a_named_option_and_its_price_are_used_for_the_photo(): void
    {
        $this->photo('sea-queen-goa-yacht', 'https://cdn.example.com/yachts/sea-queen.jpg');
        $this->photo('bay-star-goa-yacht', 'https://cdn.example.com/yachts/bay-star.jpg');
        $this->talk('Bay Star ki photo bhejo aur price batao', ['reply' => 'Ji zaroor.']);

        $this->assertSame('https://cdn.example.com/yachts/bay-star.jpg', data_get($this->lastPayload(), 'messageObject.image.link'));
        $this->assertSame('Ye *Bay Star Yacht in Goa* ki photo hai. Price: ₹12,000. Kya ye option aapko pasand hai?', data_get($this->lastPayload(), 'messageObject.image.caption'));
    }

    public function test_without_a_verified_photo_the_reply_is_honest_and_sends_no_other_photo(): void
    {
        $this->photo('bay-star-goa-yacht', 'https://cdn.example.com/yachts/bay-star.jpg');
        $this->talk('Sea Queen photo please', ['reply' => 'Sending it now!']);

        $this->assertSame('text', data_get($this->lastPayload(), 'messageObject.type'));
        $this->assertStringContainsString('do not have a verified photo', $this->lastText());
        $this->assertStillWithAi();
    }

    public function test_a_payment_problem_keeps_priority_over_a_photo(): void
    {
        $this->photo('bay-star-goa-yacht', 'https://cdn.example.com/yachts/bay-star.jpg');
        $this->talk('My payment failed, also send a photo', ['reply' => 'Our team will check the payment.', 'needs_human' => true, 'needs_human_reason' => 'payment issue']);

        $this->assertSame('HUMAN', strtoupper((string) $this->conversation()->conversation_owner));
        $this->assertStringNotContainsString('"type":"image"', json_encode($this->sentPayloads()));
    }

    public function test_an_unconfirmed_photo_is_never_sent_twice(): void
    {
        $this->photo('bay-star-goa-yacht', 'https://cdn.example.com/yachts/bay-star.jpg');
        $this->provider[] = new ConnectException('timed out', new PsrRequest('POST', 'https://web.airaccretion.com'));
        $this->talk('Bay Star photo please', ['reply' => 'Sure.']);
        $this->process();
        $this->process();

        $this->assertSame(1, $this->attempts);
    }

    /** @dataProvider imageLinks */
    public function test_only_public_https_jpeg_or_png_links_are_used(bool $usable, string $url): void
    {
        $this->assertSame($usable, ProductPhotoService::usableImage($url) !== null);
    }

    public function imageLinks(): array
    {
        return [
            [true, 'https://cdn.example.com/a.jpg'], [true, 'https://cdn.example.com/a.PNG?x=1'],
            [true, 'https://scontent.example.net/a.jpg?oe='.dechex(strtotime('2099-01-01') & 0xFFFFFFFF)],
            [false, 'https://scontent.example.net/a.jpg?oe=5F000000'],
            [false, 'http://cdn.example.com/a.jpg'], [false, 'https://cdn.example.com/a.webp'], [false, 'https://cdn.example.com/a'],
            [false, 'https://127.0.0.1/a.jpg'], [false, 'https://localhost/a.jpg'], [false, 'https://files.internal/a.jpg'], [false, ''],
        ];
    }

    /** @dataProvider photoTexts */
    public function test_photo_requests_are_recognised(bool $expected, string $text): void
    {
        $this->assertSame($expected, ProductPhotoService::isRequest($text));
    }

    public function photoTexts(): array
    {
        return [
            [true, 'Can I see the yacht pictures please?'], [true, 'photo bhejo'], [true, 'yacht ki photos dikhaiye'], [true, 'फोटो भेजिए'], [true, 'Pics?'],
            [false, 'I am sharing a photo of my ticket'], [false, 'Do you provide a photographer?'], [false, 'Can we do a photoshoot on the yacht?'],
            [false, 'Do you need my photo ID?'], [false, 'What is the price?'],
        ];
    }

    // Inbound artefacts -------------------------------------------------

    public function test_the_image_artefact_is_stored_as_an_image_and_never_read_as_text(): void
    {
        $this->talk('img:https://web.airaccretion.com/meta-media/example.jpeg|undefined', ['reply' => 'Thank you for the image. Please type what you need.']);
        $message = WhatsAppMessage::query()->where('direction', 'incoming')->sole();

        $this->assertSame('image', $message->message_type);
        $this->assertNull($message->body);
        $this->assertSame('https://web.airaccretion.com/meta-media/example.jpeg', InboundMessageContent::of($message)['url']);
        $this->assertStringNotContainsString('meta-media', $this->aiRequests()[0]);
        $this->assertStringNotContainsString('undefined', $this->aiRequests()[0]);
        $this->assertStringContainsString('[image]', $this->aiRequests()[0]);
    }

    public function test_an_ignored_attachment_is_acknowledged_in_the_customers_language(): void
    {
        $this->talk('Goa mein yacht chahiye', ['reply' => 'Ji, kitne log honge?']);
        $this->talk('img:https://web.airaccretion.com/meta-media/example.jpeg|undefined', ['reply' => 'Humare paas bahut saare options hain, kaunsa chahiye?']);

        $this->assertSame(\App\Services\WhatsApp\WhatsAppSafeReplies::mediaReceived('hinglish'), $this->lastText());
        $this->assertStillWithAi();
    }

    public function test_a_real_caption_is_kept(): void
    {
        $this->talk('img:https://web.airaccretion.com/meta-media/example.jpeg|Is this yacht available?', ['reply' => 'Our team confirms availability.']);

        $this->assertSame('Is this yacht available?', WhatsAppMessage::query()->where('direction', 'incoming')->sole()->body);
        $this->assertStringContainsString('Is this yacht available?', $this->aiRequests()[0]);
    }

    public function test_an_unfilled_variable_is_not_customer_text(): void
    {
        $this->talk('{{{senderMessage}}}', ['reply' => 'Sorry, I could not read that. Please send it again.']);

        $this->assertNull(WhatsAppMessage::query()->where('direction', 'incoming')->sole()->body);
        $this->assertSame(InboundMessageContent::UNRESOLVED_LABEL, $this->conversation()->last_message === null ? null : WhatsAppMessage::query()->where('direction', 'incoming')->get()->map(fn ($m) => InboundMessageContent::display($m))->first());
        $this->assertStringNotContainsString('senderMessage', $this->aiRequests()[0]);
        $this->assertStringContainsString(InboundMessageContent::UNRESOLVED_LABEL, $this->aiRequests()[0]);
    }

    public function test_the_normalizer_shared_with_operations_is_unchanged(): void
    {
        $body = 'img:https://web.airaccretion.com/meta-media/example.jpeg|undefined';
        $data = app(\App\Services\WhatCrmMessageNormalizer::class)->normalize(['number' => '9876543219', 'message' => $body, 'direction' => 'incoming']);

        $this->assertSame([$body, 'text'], [$data['body'], $data['message_type']]);
        $this->assertArrayNotHasKey('preview', $data);
    }

    public function test_unfilled_ids_do_not_make_two_messages_look_like_duplicates(): void
    {
        $first = $this->inbound('Hello', '{{{messageId}}}');
        Carbon::setTestNow(now()->addMinute());
        $this->inbound('Goa yacht please', '{{{messageId}}}');

        $this->assertSame(2, WhatsAppMessage::query()->where('conversation_id', $first['conversation_id'])->count());
    }

    public function test_a_repeated_webhook_creates_one_message_and_one_reply(): void
    {
        $this->ai[] = ['reply' => 'Hello, how can I help?'];
        $this->inbound('Hello', 'wamid.SAME');
        $this->inbound('Hello', 'wamid.SAME');
        $this->process();
        $this->process();

        $this->assertSame(1, WhatsAppMessage::query()->where('direction', 'incoming')->count());
        $this->assertSame(1, $this->attempts);
    }

    /** @dataProvider mediaShapes */
    public function test_documented_media_shapes_are_described(array $payload, string $type, string $label): void
    {
        $content = InboundMessageContent::parse(null, $type, $payload);

        $this->assertSame($label, InboundMessageContent::label($content));
    }

    public function mediaShapes(): array
    {
        return [
            'pdf' => [['messageObject' => ['type' => 'document', 'document' => ['link' => 'https://x.test/a.pdf', 'filename' => '../../overview.pdf']]], 'document', '[document: overview.pdf]'],
            'audio' => [['messageObject' => ['type' => 'audio', 'audio' => ['link' => 'https://x.test/a.ogg']]], 'audio', '[audio]'],
            'voice' => [[], 'voice', '[voice]'],
            'unfilled name' => [['messageObject' => ['type' => 'document', 'document' => ['filename' => 'undefined']]], 'document', '[document]'],
        ];
    }

    // Provider answers --------------------------------------------------

    /** @dataProvider providerAnswers */
    public function test_each_provider_answer_is_sent_once_and_classified(array $answer, string $status): void
    {
        $this->provider[] = $answer;
        $this->talk('Hello', ['reply' => 'Hello, how can I help?']);
        $this->process();

        $this->assertSame(1, $this->attempts, 'Never retried automatically.');
        $this->assertSame($status, WhatsAppAiReplyBatch::query()->firstOrFail()->delivery_status);
    }

    public function providerAnswers(): array
    {
        return [
            'success' => [['success' => true, 'message' => 'Message sent successfully!'], 'accepted'],
            'refused' => [['success' => false, 'message' => 'REASON'], 'uncertain'],
            'no success field' => [['message' => 'ok'], 'uncertain'],
        ];
    }

    // Helpers -----------------------------------------------------------

    private function talk(string $text, array $reply, array $state = [], ?array $rewrite = null): void
    {
        array_push($this->ai, ...array_filter([$reply, $rewrite]));
        $result = $this->inbound($text, 'wamid.ACC-'.(++$this->sequence));
        $conversation = WhatsAppConversation::findOrFail($result['conversation_id']);
        $conversation->ai_state = array_merge((array) $conversation->ai_state, ['product_id' => (string) $this->goaYacht->id, 'city' => 'Goa'], $state);
        $conversation->save();
        $this->process();
        Carbon::setTestNow(now()->addMinute());
    }

    private function inbound(string $body, string $id): array
    {
        return app(WhatCrmMessageIngestionService::class)->process([
            'message_id' => $id, 'chat_id' => 'chat-acceptance', 'number' => '+91 98765 43219', 'customer_name' => 'Synthetic Customer',
            'message' => $body, 'message_type' => 'text', 'direction' => 'incoming', 'message_at' => now()->toIso8601String(), 'status' => 'delivered',
        ]);
    }

    private function process(): void
    {
        Carbon::setTestNow(now()->addSeconds(11));
        app(WhatsAppAiReplyService::class)->processDue();
    }

    private function yacht(string $retailerId, string $name, int $price): void
    {
        MetaCatalogProduct::query()->create([
            'catalog_id' => self::CATALOG, 'retailer_id' => $retailerId, 'meta_product_id' => (string) (10 ** 15 + crc32($retailerId)),
            'name' => $name, 'availability' => 'in stock', 'visibility' => 'published', 'price_minor' => $price, 'currency' => 'INR',
            'content_hash' => hash('sha256', $retailerId), 'is_present' => true, 'first_seen_at' => now()->subDay(), 'last_seen_at' => now()->subHour(),
            'mapping_status' => MetaCatalogProduct::MAPPING_MAPPED, 'product_id' => (string) $this->goaYacht->id, 'website_service_type_id' => 41,
            'mapping_notes' => ['city:goa'], 'price_conflict' => false,
        ]);
    }

    private function photo(string $retailerId, string $url): void
    {
        MetaCatalogProduct::query()->where('retailer_id', $retailerId)->firstOrFail()->forceFill(['image_url' => $url])->save();
    }

    private function sentPayloads(): array
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'send-message'))->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    private function lastPayload(): array
    {
        return collect($this->sentPayloads())->last() ?? [];
    }

    private function lastText(): string
    {
        return (string) data_get($this->lastPayload(), 'messageObject.text.body');
    }

    /** @return string[] */
    private function aiRequests(): array
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'api.openai.com'))
            ->map(fn ($pair) => json_encode($pair[0]->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->values()->all();
    }

    private function conversation(): WhatsAppConversation
    {
        return WhatsAppConversation::query()->firstOrFail();
    }

    private function assertStillWithAi(): void
    {
        $this->assertNotSame('HUMAN', strtoupper((string) $this->conversation()->conversation_owner), (string) $this->conversation()->handoff_reason);
    }

    private function assertClean(string $text): void
    {
        $this->assertNotSame('', $text);
        $this->assertDoesNotMatchRegularExpression('/[{}]|3da3b3c0|withheld|undefined/', $text);
    }
}
