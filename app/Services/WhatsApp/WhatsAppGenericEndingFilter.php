<?php

namespace App\Services\WhatsApp;

/**
 * Finding G: removes a generic closing sentence from a Sales AI reply
 * ("Let me know if you need anything else.", "Feel free to ask!",
 * "Koi aur sawal ho to bataiye.").
 *
 * It only removes text, never adds any, so it can never put a question into
 * a handoff closing, an acknowledgement or an opt-out reply. At most the last
 * two sentences are removed, and only when they consist of a generic line;
 * a reply that is nothing but such a line is left unchanged. URLs, {{...}}
 * tokens, prices and product names are never touched: a sentence containing
 * a digit, a token, a URL or a currency sign is never removed.
 *
 * Used only for Sales AI-generated replies, after the WhatsApp formatter.
 * Human messages, templates, Lead Scoring, Review AI and Operations WhatsApp
 * never pass through it.
 */
class WhatsAppGenericEndingFilter
{
    private const GENERIC = '(?:'
        .'let\s+(?:me|us)\s+know\s+if\s+(?:you\s+)?(?:have\s+any(?:\s+(?:other|more|further))?\s+(?:questions?|queries|doubts)|need\s+any(?:thing)?(?:\s+(?:else|more|further))?(?:\s+(?:help|assistance|information|info|details))?|need\s+(?:more|further)\s+(?:help|assistance|information|details)|(?:would\s+like|want)\s+(?:any\s+)?(?:more|further)\s+(?:help|assistance|information|details)|there\s+is\s+anything\s+else)'
        .'|feel\s+free\s+to\s+(?:ask|reach\s+out|contact\s+us|message\s+us|let\s+(?:me|us)\s+know|get\s+in\s+touch)'
        .'|(?:please\s+)?do\s*n[o\']?t\s+hesitate\s+to\s+(?:ask|reach\s+out|contact|let)'
        .'|(?:i\s*\'?m|i\s+am|we\s*\'?re|we\s+are)\s+(?:always\s+)?(?:here|happy|glad)\s+to\s+(?:help|assist)(?:\s+(?:you|with\s+anything(?:\s+else)?))?'
        .'|hope\s+(?:this|that)\s+helps'
        .'|is\s+there\s+anything\s+else\s+(?:i|we)\s+can\s+(?:help|assist|do)'
        .'|anything\s+else\s+(?:i|we)\s+can\s+(?:help|assist)\s+(?:you\s+)?with'
        .'|koi\s+(?:aur|bhi)\s+(?:sawal|savaal|question|query|madad|help|jaankari|jankari)\s+(?:ho|chahiye)\s+(?:to|toh)\s+(?:zaroor\s+|jaroor\s+)?(?:batayein|bataiye|batao|bataiyega|poochiye|puchiye|puchhiye)'
        .'|कोई\s+(?:और|भी)\s+(?:सवाल|प्रश्न|मदद|जानकारी)\s+(?:हो|चाहिए)\s+तो\s+(?:ज़रूर\s+|जरूर\s+)?(?:बताइए|बताएं|बताएँ|पूछिए|पूछें)'
        .')';

    public static function enabled(): bool
    {
        return (bool) config('whatcrm.ai_generic_ending_filter_enabled', true);
    }

    public static function strip(string $text): string
    {
        $result = $text;

        for ($i = 0; $i < 2; $i++) {
            $next = self::stripOnce($result);

            if ($next === $result) {
                break;
            }

            $result = $next;
        }

        return $result;
    }

    private static function stripOnce(string $text): string
    {
        // Trailing punctuation, emoji and spaces are not a sentence.
        $core = (string) preg_replace('/[\s\p{So}\p{Sk}\x{FE0F}\x{200D}.!?।]+$/u', '', $text);

        // The last sentence: everything after the last sentence boundary.
        if (preg_match('/^(.*[.!?।\n])([^.!?।\n]+)$/su', $core, $m) !== 1) {
            return $text;
        }

        [$head, $last] = [$m[1], $m[2]];

        if (preg_match('/[\d₹$€]|\{\{|https?:|www\./u', $last) === 1) {
            return $text;
        }

        $pattern = '/^[\s*_~]*(?:(?:and|also|so|please|aur|ji)\s*,?\s+)*'.self::GENERIC.'[^.!?।\n]{0,60}[\s*_~]*$/iu';

        if (preg_match($pattern, $last) !== 1) {
            return $text;
        }

        $head = rtrim($head);

        // Never leave an empty or near-empty reply.
        if (mb_strlen(trim($head)) < 20) {
            return $text;
        }

        return $head;
    }
}
