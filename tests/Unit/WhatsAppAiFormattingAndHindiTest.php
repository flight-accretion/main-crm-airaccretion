<?php

namespace Tests\Unit;

use App\Models\WhatsAppConversation;
use App\Services\Ai\OpenAiProviderClient;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatsApp\WhatsAppHindiTerms;
use App\Services\WhatsApp\WhatsAppReplyFormatter;
use App\Services\WhatsAppAiReplyService;
use App\Services\WhatsAppDeterministicRouterService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\WhatsAppAiSqliteTestCase;

/**
 * 2026-12-26 corrections: WhatsApp formatting of Sales AI replies, Devanagari
 * spellings of the existing routing phrases, and the Sales-only AI timeout.
 */
class WhatsAppAiFormattingAndHindiTest extends WhatsAppAiSqliteTestCase
{
    private const OPENAI = 'https://api.openai.com/v1/responses';

    /** @var array<int, mixed> */
    private array $aiQueue = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createReadyAiSetting('Reply for Accretion Aviation.', 4, 20);

        Http::fake(function ($request) {
            if (str_starts_with($request->url(), self::OPENAI)) {
                $next = array_shift($this->aiQueue) ?? ['reply' => 'Happy to help.'];

                return Http::response(['output_text' => json_encode($next)], 200);
            }

            if (str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message')) {
                return Http::response(['success' => true, 'metaResponse' => ['messages' => [['id' => 'wamid.OUT-'.Str::random(8), 'message_status' => 'accepted']]]], 200);
            }

            return Http::response(['error' => 'unexpected outbound call'], 599);
        });
    }

    // ------------------------------------------------------------------
    // Formatter
    // ------------------------------------------------------------------

    /** @dataProvider formattedReplies */
    public function test_markdown_becomes_whatsapp_formatting(string $in, string $out): void
    {
        $this->assertSame($out, WhatsAppReplyFormatter::normalize($in));
    }

    public function formattedReplies(): array
    {
        return [
            'bold' => ["1. **Classic Yacht**: ₹12,000 for 1 hour", '1. *Classic Yacht*: ₹12,000 for 1 hour'],
            'triple and underscore bold' => ['***Note*** and __today__', '*Note* and *today*'],
            'strikethrough' => ['~~old~~ new', '~old~ new'],
            'heading' => ["## Our **yacht** options\nPick one", "*Our yacht options*\nPick one"],
            'bullets' => ["* Classic\n+ Sunset\n- Party", "- Classic\n- Sunset\n- Party"],
            'rule removed' => ["Options\n---\nMore", "Options\nMore"],
            'markdown link keeps the exact url' => ['See [our page](https://accretionaviation.com/yacht-in-goa)', 'See our page: https://accretionaviation.com/yacht-in-goa'],
            'link labelled with its url' => ['[https://accretionaviation.com/a](https://accretionaviation.com/a)', 'https://accretionaviation.com/a'],
            'unpaired markers removed' => ['**Important: call us', 'Important: call us'],
            'already whatsapp' => ['*Classic* _private_ ~old~', '*Classic* _private_ ~old~'],
            'hindi untouched' => ['गोवा में **यॉट** ₹12,000', 'गोवा में *यॉट* ₹12,000'],
        ];
    }

    /** @dataProvider untouchedText */
    public function test_words_numbers_urls_and_tokens_are_never_changed(string $text): void
    {
        $this->assertSame($text, WhatsAppReplyFormatter::normalize($text));
    }

    public function untouchedText(): array
    {
        return [
            'url with markdown-like characters' => ['Book at https://accretionaviation.com/a__b__c?x=**y**&z=_1_'],
            'price token' => ['Price {{catalog_price:K1}} per person'],
            'snake case word' => ['Reference file_name__x stays'],
            'arithmetic asterisk' => ['5 * 2 = 10 guests'],
            'code span' => ['Use code `**SAVE**`'],
            'plain hinglish' => ['Goa me yacht ₹1,20,000 tak, 6 log'],
        ];
    }

    public function test_formatting_never_adds_characters_or_digits(): void
    {
        $samples = ["## A\n* **B**: ₹4,500\n---\n[C](https://accretionaviation.com/c)", '***x*** __y__ ~~z~~ 9,999'];

        foreach ($samples as $sample) {
            $out = WhatsAppReplyFormatter::normalize($sample);
            $this->assertLessThanOrEqual(mb_strlen($sample), mb_strlen($out), 'Never longer (catalog body limit).');
            preg_match_all('/\d/u', $sample, $in);
            preg_match_all('/\d/u', $out, $after);
            $this->assertSame($in[0], $after[0], 'Digits unchanged and in order.');
        }
    }

    public function test_ai_reply_is_sent_with_whatsapp_formatting(): void
    {
        $this->inbound('Hi, yachts?', 'wamid.FMT-1');
        $this->aiQueue[] = ['reply' => "We have **Classic** and **Sunset** yachts.\n## Next step\nShare your date."];
        $this->process();

        $this->assertSame(["We have *Classic* and *Sunset* yachts.\n*Next step*\nShare your date."], $this->sentBodies());
    }

    public function test_formatting_can_be_rolled_back(): void
    {
        config()->set('whatcrm.ai_reply_formatting_enabled', false);
        $this->inbound('Hi, yachts?', 'wamid.FMT-2');
        $this->aiQueue[] = ['reply' => 'We have **Classic** yachts.'];
        $this->process();

        $this->assertSame(['We have **Classic** yachts.'], $this->sentBodies());
    }

    public function test_follow_ups_use_the_same_formatting(): void
    {
        $in = $this->inbound('Hi', 'wamid.FMT-3');
        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);
        $this->aiQueue[] = ['reply' => 'Would you like the **Sunset** option?'];
        $result = app(\App\Services\WhatsAppOpenAiClient::class)->generateFollowup(\App\Models\WhatsAppAiAgentSetting::active(), $conversation, $conversation->messages()->get());

        $this->assertSame('Would you like the *Sunset* option?', $result['reply']);
    }

    // ------------------------------------------------------------------
    // Hindi (Devanagari) routing
    // ------------------------------------------------------------------

    public function test_hindi_urgent_air_ambulance_is_handed_over_at_ingestion(): void
    {
        $in = $this->inbound('मरीज़ के लिए तुरंत एयर एम्बुलेंस चाहिए', 'wamid.HI-1');
        $conversation = WhatsAppConversation::findOrFail($in['conversation_id']);

        $this->assertSame('HUMAN', strtoupper((string) $conversation->conversation_owner));
        $this->assertSame('urgent_air_ambulance', $conversation->handoff_reason);
        $this->assertSame(0, Http::recorded(fn ($r) => str_starts_with($r->url(), self::OPENAI))->count(), 'No AI wait.');
    }

    /** @dataProvider hindiRoutes */
    public function test_hindi_spellings_route_like_their_latin_equivalents(string $hindi, string $latin): void
    {
        $router = app(WhatsAppDeterministicRouterService::class);

        $this->assertSame($router->route($latin), $router->route($hindi));
        $this->assertSame($router->serviceFamilyOf($latin), $router->serviceFamilyOf($hindi));
    }

    public function hindiRoutes(): array
    {
        return [
            'urgent air ambulance' => ['मरीज़ के लिए तुरंत एयर एम्बुलेंस चाहिए', 'air ambulance turant'],
            'icu' => ['आईसीयू मरीज़ को इमरजेंसी में ले जाना है', 'icu emergency'],
            'helicopter ride' => ['अहमदाबाद में हेलीकॉप्टर राइड चाहिए', 'helicopter ride'],
            'yacht' => ['गोवा में यॉट चाहिए', 'yacht'],
            'helicopter tour stays a tour' => ['हेलीकॉप्टर टूर और हेलीकॉप्टर राइड', 'helicopter tour and helicopter ride'],
            'pilgrimage' => ['केदारनाथ यात्रा', 'kedarnath'],
        ];
    }

    public function test_single_hindi_words_the_latin_rules_do_not_match_are_not_guessed(): void
    {
        $router = app(WhatsAppDeterministicRouterService::class);

        // "ambulance" or "patient" alone are not air-ambulance rules in Latin either.
        $this->assertNull($router->serviceFamilyOf('मरीज के लिए एम्बुलेंस'));
        $this->assertNull($router->serviceFamilyOf('patient ambulance'));
    }

    public function test_latin_text_is_unchanged_by_the_hindi_terms(): void
    {
        $this->assertSame('Goa me yacht chahiye', WhatsAppHindiTerms::withLatin('Goa me yacht chahiye', true));
        $this->assertStringEndsWith("\nahmedabad", WhatsAppHindiTerms::withLatin('अहमदाबाद में', true));
        $this->assertSame('अहमदाबाद में', WhatsAppHindiTerms::withLatin('अहमदाबाद में'), 'Cities only where asked.');
    }

    // ------------------------------------------------------------------
    // Sales-only AI timeout
    // ------------------------------------------------------------------

    public function test_sales_ai_requests_use_their_own_timeout(): void
    {
        $spy = new class extends OpenAiProviderClient {
            public array $options = [];

            public function generateWithMetadata(string $model, string $apiKey, string $instructions, string $input, array $options = []): array
            {
                $this->options[] = $options;

                return parent::generateWithMetadata($model, $apiKey, $instructions, $input, $options);
            }
        };
        $this->app->instance(OpenAiProviderClient::class, $spy);

        $this->inbound('Hi', 'wamid.TO-1');
        $this->process();
        config()->set('whatcrm.ai_sales_timeout', 300);
        $this->inbound('Hello again', 'wamid.TO-2');
        $this->process();

        $this->assertSame(20, $spy->options[0]['timeout_seconds'] ?? null, 'Default 20 s.');
        $this->assertSame(60, $spy->options[1]['timeout_seconds'] ?? null, 'Capped at 60 s.');
        $this->assertSame(10, config('whatcrm.timeout'), 'The shared timeout used by other AI agents is unchanged.');
    }

    // ------------------------------------------------------------------

    private function inbound(string $body, string $providerId): array
    {
        return app(WhatCrmMessageIngestionService::class)->process([
            'message_id' => $providerId,
            'chat_id' => 'chat-formatting',
            'number' => '+91 98765 43218',
            'customer_name' => 'Synthetic Customer',
            'message' => $body,
            'message_type' => 'text',
            'direction' => 'incoming',
            'message_at' => now()->toIso8601String(),
            'status' => 'delivered',
        ]);
    }

    private function process(): void
    {
        Carbon::setTestNow(now()->addSeconds(11));
        app(WhatsAppAiReplyService::class)->processDue();
    }

    private function sentBodies(): array
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'web.airaccretion.com/api/v1/send-message'))
            ->map(fn ($pair) => (string) data_get($pair[0]->data(), 'messageObject.text.body', data_get($pair[0]->data(), 'message')))
            ->values()
            ->all();
    }
}
