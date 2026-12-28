<?php

namespace Tests\Unit;

use App\Services\WhatsApp\WhatsAppAiSalesPrompt;
use App\Services\WhatsApp\WhatsAppGenericEndingFilter;
use App\Services\WhatsApp\WhatsAppHindiTerms;
use Tests\TestCase;

/**
 * Finding B (Hindi spellings of every production service city), finding G
 * (generic endings removed, never added) and the safeguard layer v3 that
 * carries the E/F/G rules. End-to-end flows: tests/Unit/MetaCatalog/MetaCatalogMessagingTest.php.
 */
class WhatsAppAiFindingsBGTest extends TestCase
{
    /** Every city of the production master export (2026-12-26) has a Latin form the catalog notes can match. */
    public function test_b_every_production_service_city_is_recognised_in_hindi(): void
    {
        $cities = [
            'दिल्ली' => 'delhi', 'जयपुर' => 'jaipur', 'आगरा' => 'agra', 'देहरादून' => 'dehradun', 'जम्मू' => 'jammu',
            'कटरा' => 'katra', 'दमन' => 'daman', 'दीव' => 'diu', 'मुंद्रा' => 'mundra', 'राजकोट' => 'rajkot',
            'वडोदरा' => 'vadodara', 'बड़ौदा' => 'vadodara', 'भोपाल' => 'bhopal', 'मैसूर' => 'mysuru', 'तिरुवनंतपुरम' => 'thiruvananthapuram',
            'किशनगढ़' => 'kishangarh', 'पणजी' => 'panaji', 'उत्तर गोवा' => 'north goa', 'गोवा वेल्हा' => 'goa velha',
            'अहमदाबाद' => 'ahmedabad', 'मसूरी' => 'mussoorie', 'बागडोगरा' => 'bagdogra', 'शिरडी' => 'shirdi', 'चेन्नई' => 'chennai',
            'पुणे' => 'pune', 'सूरत' => 'surat', 'गंगटोक' => 'gangtok', 'हैदराबाद' => 'hyderabad', 'इंदौर' => 'indore',
            'मुंबई' => 'mumbai', 'उज्जैन' => 'ujjain', 'बेंगलुरु' => 'bangalore',
        ];

        foreach ($cities as $hindi => $latin) {
            $this->assertContains($latin, explode("\n", WhatsAppHindiTerms::withLatin('मुझे '.$hindi.' में हेलीकॉप्टर राइड चाहिए', true)), $hindi);
        }
    }

    public function test_b_nukta_variants_and_word_boundaries(): void
    {
        $this->assertStringContainsString("\nvadodara", WhatsAppHindiTerms::withLatin('बडौदा से', true), 'Without the nukta.');
        $this->assertStringNotContainsString('diu', WhatsAppHindiTerms::withLatin('दीवार', true), 'Part of another word is not a city.');
        $this->assertSame('Daman se Diu plane', WhatsAppHindiTerms::withLatin('Daman se Diu plane', true), 'Latin text is unchanged.');
    }

    /** @dataProvider genericEndings */
    public function test_g_generic_endings_are_removed(string $in, string $out): void
    {
        $this->assertSame($out, WhatsAppGenericEndingFilter::strip($in));
    }

    public function genericEndings(): array
    {
        return [
            'english with emoji' => ["Bay Star suits a group of 4. Which date are you planning?\nLet me know if you need anything else! 😊", 'Bay Star suits a group of 4. Which date are you planning?'],
            'two generic lines' => ['The yacht seats 8 guests comfortably. I am happy to help! Hope this helps.', 'The yacht seats 8 guests comfortably.'],
            'hinglish' => ['Yeh option 6 logon ke liye sahi hai. Koi aur sawal ho to bataiye.', 'Yeh option 6 logon ke liye sahi hai.'],
            'hindi' => ['यह विकल्प आपके परिवार के लिए अच्छा है। कोई और सवाल हो तो बताइए।', 'यह विकल्प आपके परिवार के लिए अच्छा है।'],
            'feel free' => ['Sunset cruises are the most popular choice. Feel free to reach out anytime.', 'Sunset cruises are the most popular choice.'],
            'dont hesitate' => ['Sea Queen has a shaded deck for the afternoon. Don\'t hesitate to ask.', 'Sea Queen has a shaded deck for the afternoon.'],
        ];
    }

    /** @dataProvider keptEndings */
    public function test_g_specific_endings_tokens_and_short_replies_are_never_changed(string $text): void
    {
        $this->assertSame($text, WhatsAppGenericEndingFilter::strip($text));
    }

    public function keptEndings(): array
    {
        return [
            'specific question' => ['Two yachts fit your group. Would you prefer the sunset or the morning cruise?'],
            'specific let me know' => ['Two yachts fit your group. Let me know if you would like the sunset slot or the morning one?'],
            'only a generic line' => ['Let me know if you need anything else.'],
            'too short a remainder' => ['Great choice. Feel free to ask if you have questions.'],
            'handoff closing' => ['Thank you! Our team will continue with you here shortly.'],
            'thank-you acknowledgement' => ['You are welcome!'],
            'price token' => ['Bay Star suits you. Feel free to ask about {{catalog_price:K1}}.'],
            'link' => ['Here is the page for Bay Star. Feel free to check https://example.invalid/yacht'],
            'number' => ['Bay Star suits you. Let me know if you need anything else for your 6 guests.'],
        ];
    }

    public function test_g_filter_can_be_rolled_back(): void
    {
        config()->set('whatcrm.ai_generic_ending_filter_enabled', false);
        $this->assertFalse(WhatsAppGenericEndingFilter::enabled());
    }

    public function test_safeguards_v3_is_the_default_and_v2_stays_available_for_rollback(): void
    {
        config()->set('whatcrm.ai_sales_prompt_version', '');
        config()->set('whatcrm.ai_sales_safeguards_version', WhatsAppAiSalesPrompt::SAFEGUARDS_V3);
        $this->assertSame(WhatsAppAiSalesPrompt::SAFEGUARDS_V3, WhatsAppAiSalesPrompt::safeguardsVersion());

        $v2 = WhatsAppAiSalesPrompt::safeguardLines(WhatsAppAiSalesPrompt::SAFEGUARDS_V2);
        $v3 = WhatsAppAiSalesPrompt::safeguardLines(WhatsAppAiSalesPrompt::SAFEGUARDS_V3);

        $this->assertCount(count($v2) + 3, $v3);
        $this->assertStringContainsString(WhatsAppAiSalesPrompt::SAFEGUARDS_V3, $v3[0]);
        $this->assertSame(end($v2), end($v3), 'The JSON/formatting line stays last.');
        $this->assertSame(array_slice($v2, 1, -1), array_slice($v3, 1, count($v2) - 2), 'Every v2 rule is kept unchanged.');
        $text = implode("\n", $v3);
        $this->assertStringContainsString('is not a reason to set needs_human', $text);
        $this->assertStringContainsString('at most three of the closest options', $text);
        $this->assertStringContainsString('Never end with a generic line', $text);
        $this->assertStringContainsString('Do not add a question to a handoff closing', $text);

        config()->set('whatcrm.ai_sales_safeguards_version', WhatsAppAiSalesPrompt::SAFEGUARDS_V2);
        $this->assertSame(WhatsAppAiSalesPrompt::SAFEGUARDS_V2, WhatsAppAiSalesPrompt::safeguardsVersion());
        config()->set('whatcrm.ai_sales_safeguards_version', 'legacy');
        $this->assertSame('legacy', WhatsAppAiSalesPrompt::safeguardsVersion());
        config()->set('whatcrm.ai_sales_safeguards_version', 'unknown');
        $this->assertSame(WhatsAppAiSalesPrompt::SAFEGUARDS_V3, WhatsAppAiSalesPrompt::safeguardsVersion());
    }
}
