<?php

namespace App\Services\WhatsApp;

/**
 * The language a reply must use, decided from the customer's own messages.
 *
 * Order: an explicit wish ("please reply in English"), else the latest
 * message that shows a language, else the language recorded earlier, else
 * English. Phone numbers, emails, dates, links, emojis, attachments,
 * unresolved webhook variables and bare names show no language and never
 * change it. Our own outgoing messages are never considered.
 */
class CustomerLanguage
{
    public const EN = 'en';

    public const HI = 'hi';

    public const HINGLISH = 'hinglish';

    /** Another language (Gujarati, Marathi, Tamil, ...): the model follows the customer. */
    public const OTHER = 'other';

    private const HINGLISH_WORDS = 'hai|hain|h[ou]n|hoon|hu|ho|hoga|hogi|honge|tha|thi|chahiye|chaiye|chahie|chahte|chahta|chahti|kya|kyu|kyun|kyon|kaise|kaisa|kaisi|kab|kahan|kaha|kidhar|kaun|kaunsa|konsa|kitna|kitne|kitni|'
        .'aap|aapka|aapke|aapki|aapko|aapse|apka|apke|apko|mujhe|mujhko|mera|mere|meri|main|mein|humein|hume|hum|hamara|hamare|hamari|humko|tum|tumhara|ke|ki|ka|ko|se|bhi|aur|nahi|nahin|nhi|'
        .'karna|karni|karne|karo|kariye|karenge|kar|krna|karke|bhejo|bhej|bhejiye|dikhao|dikha|dikhaiye|batao|bataye|bataiye|bata|dena|dijiye|dedo|lena|lenge|leni|milega|milegi|milenge|chalega|chalegi|'
        .'jana|jaana|jayenge|acha|accha|achha|theek|thik|haan|haanji|ji|abhi|kal|parso|log|logo|logon|liye|wala|wali|wale|yeh|woh|ye|kuch|sirf|matlab|samajh|bolo|poora|pura|paisa|kam|zyada|jyada|tak|pe|par|mat|rakho|hota|hoti|raha|rahi|rahe';

    /** These alone never prove Hinglish: they are also English words or names. */
    private const WEAK_HINGLISH = ['main', 'log', 'logo', 'kal', 'par', 'pe', 'ho', 'hu', 'ye', 'ka', 'ki', 'ke', 'ko', 'se', 'ji', 'kam', 'mat', 'hum', 'mere', 'kar', 'tak', 'mein', 'tha', 'thi', 'hun', 'hon', 'raha', 'aur', 'lena', 'bolo', 'bata'];

    private const ENGLISH_WORDS = 'the|a|an|i|am|is|are|was|were|be|been|have|has|had|do|does|did|can|could|will|would|shall|should|may|you|your|we|our|us|my|me|it|its|this|that|these|those|there|here|and|or|but|if|for|from|with|without|of|in|on|at|to|by|about|'
        .'what|when|where|which|who|how|why|want|need|looking|like|know|tell|send|share|sharing|show|see|give|get|book|please|thanks|thank|many|much|any|some|more|not|no|yes|people|person|persons|price|cost|available|interested|help|also|just|only|let|going|planning|next|details';

    /** Markers of other Indian languages written in Latin letters. */
    private const OTHER_LATIN = '/(?<![\p{L}])(?:che|chhe|ketla|ketlu|ketli|joie|joiye|joiyee|nathi|tamare|tamaru|amne|mane|kevi|kem|shu|aahe|ahe|pahije|kiti|tumhi|amhala|aamhala|naahi|venum|evlo|irukku|enna|kavali|entha|undi|beku|yeshtu|eshtu)(?![\p{L}])/iu';

    private const OTHER_SCRIPT = '/[\p{Gujarati}\p{Bengali}\p{Gurmukhi}\p{Tamil}\p{Telugu}\p{Kannada}\p{Malayalam}\p{Oriya}\p{Arabic}\p{Cyrillic}\p{Han}]/u';

    /**
     * @param iterable<string|null> $newestFirst the customer's own messages
     */
    public static function effective(iterable $newestFirst, ?string $recorded = null): string
    {
        $detected = null;

        foreach ($newestFirst as $text) {
            $wish = self::explicitWish((string) $text);

            if ($wish !== null) {
                return $wish;
            }

            $detected = $detected ?? self::detect((string) $text);
        }

        return $detected ?? self::fromRecorded($recorded) ?? self::EN;
    }

    /** The language this one message shows, or null when it shows none. */
    public static function detect(string $text): ?string
    {
        $text = self::meaningful($text);

        if ($text === '') {
            return null;
        }

        if (preg_match('/\p{Devanagari}/u', $text) === 1) {
            return self::HI;
        }

        if (preg_match(self::OTHER_SCRIPT, $text) === 1) {
            return self::OTHER;
        }

        $words = preg_split('/[^\p{L}\']+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $hinglish = array_values(array_intersect($words, explode('|', str_replace('h[ou]n', 'hun|hon', self::HINGLISH_WORDS))));
        $strong = array_diff($hinglish, self::WEAK_HINGLISH);
        $english = array_intersect($words, explode('|', self::ENGLISH_WORDS));

        if (preg_match_all(self::OTHER_LATIN, $text) >= 1 && count($strong) < 2) {
            return self::OTHER;
        }

        // One clear Hindi word is enough, unless the sentence around it is English.
        if (($strong !== [] && count($english) < 3 * count($hinglish) + 1) || ($strong === [] && count($hinglish) >= 2 && count($hinglish) > count($english))) {
            return self::HINGLISH;
        }

        // A bare name or place ("Goa", "Rahul Shah") shows no language.
        return $english !== [] || count($words) >= 5 ? self::EN : null;
    }

    /** "Reply in English", "hindi me baat karo", "I don't understand Hindi". */
    public static function explicitWish(string $text): ?string
    {
        $text = mb_strtolower(self::meaningful($text));
        $name = '(english|inglish|angrezi|अंग्रेज़ी|अंग्रेजी|इंग्लिश|hinglish|roman hindi|hindi|हिंदी|हिन्दी)';

        if (preg_match('/(?:don\'?t|do not|can\'?t|cannot|not)\s+(?:understand|know|read|speak|write)\s+(?:in\s+)?'.$name.'|'.$name.'\s+(?:nahi|nahin|nhi|नहीं|समझ नहीं)/u', $text, $m) === 1) {
            $refused = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');

            if (self::named($refused, $text) !== self::EN) {
                return self::EN;
            }

            return preg_match('/\p{Devanagari}/u', $text) === 1 ? self::HI : self::HINGLISH;
        }

        $verb = '(?:reply|respond|answer|speak|talk|write|chat|message|continue|communicate|explain|tell|send|share|batao|bataye|bataiye|likho|likhiye|bolo|boliye|baat|jawab|बात|बताइए|बताओ|जवाब|लिखिए|लिखो|बोलिए)';

        if (
            preg_match('/'.$verb.'[^.?!\n]{0,30}?(?:\bin\s+)?'.$name.'(?![\p{L}])/u', $text, $m) === 1
            || preg_match('/(?<![\p{L}])'.$name.'\s*(?:me|mein|mai|में)\s[^.?!\n]{0,20}'.$verb.'/u', $text, $m) === 1
            || preg_match('/^(?:(?:in|only)\s+)?'.$name.'(?:\s+(?:please|pls|plz|only|me|mein|में))*$/u', trim($text, " .!?"), $m) === 1
        ) {
            return self::named($m[1], $text);
        }

        return null;
    }

    public static function label(string $language): ?string
    {
        return [
            self::EN => 'English',
            self::HI => 'Hindi (Devanagari script)',
            self::HINGLISH => 'Hinglish (Hindi written in Latin letters)',
        ][$language] ?? null;
    }

    /** Whether a drafted reply is clearly not in the language it must use. */
    public static function mismatch(string $reply, string $language): bool
    {
        $reply = (string) preg_replace('/\*[^*\n]{1,80}\*|\{\{[^}]*\}\}/u', ' ', $reply);
        $text = self::meaningful($reply);
        $devanagari = preg_match_all('/\p{Devanagari}/u', $text);
        $words = preg_split('/[^\p{L}\']+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($words) < 4 && $devanagari === 0) {
            return false;
        }

        return match ($language) {
            self::EN => $devanagari > 0 || self::detect($text) === self::HINGLISH,
            self::HI => $devanagari === 0,
            self::HINGLISH => $devanagari > 0 || self::detect($text) === self::EN,
            default => false,
        };
    }

    private static function named(string $name, string $text): string
    {
        if (in_array($name, ['english', 'inglish', 'angrezi', 'अंग्रेज़ी', 'अंग्रेजी', 'इंग्लिश'], true)) {
            return self::EN;
        }

        // "Hindi me batao" in Latin letters asks for the way the customer writes.
        return in_array($name, ['hinglish', 'roman hindi'], true)
            || preg_match('/(?<![\p{L}])hindi\s+(?:me|mein|mai)(?![\p{L}])/u', $text) === 1
            ? self::HINGLISH
            : self::HI;
    }

    public static function fromRecorded(?string $recorded): ?string
    {
        $recorded = mb_strtolower(trim((string) $recorded));

        return match (true) {
            $recorded === '' => null,
            in_array($recorded, ['hinglish', 'roman hindi', 'hi-latn', 'hindi (roman)', 'hinglish (hindi written in latin letters)'], true) => self::HINGLISH,
            in_array($recorded, ['hi', 'hindi', 'हिंदी', 'हिन्दी', 'hindi (devanagari script)'], true) => self::HI,
            in_array($recorded, ['en', 'english'], true) => self::EN,
            default => null,
        };
    }

    /** The message without parts that carry no language. */
    private static function meaningful(string $text): string
    {
        $text = InboundMessageContent::isUnresolved($text) ? '' : (string) InboundMessageContent::parse($text)['body'];

        return trim((string) preg_replace([
            '~(?:https?://|www\.)\S+~iu',
            // An attachment's name is not a sentence.
            '/^[^\n?!]{1,120}\.(?:pdf|jpe?g|png|docx?|xlsx?|mp[34]|ogg)\s*$/iu',
            '/[^\s@]+@[^\s@]+\.[^\s@]+/u',
            '/^\s*\[[^\]\n]{1,60}\]\s*$/mu',
            '/\S+\.(?:pdf|jpe?g|png|docx?|xlsx?|mp[34]|ogg)\b/iu',
            '/(?<![\p{L}])(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?|mon(?:day)?|tue(?:sday)?|wed(?:nesday)?|thu(?:rsday)?|fri(?:day)?|sat(?:urday)?|sun(?:day)?|am|pm|ist)(?![\p{L}])/iu',
            '/(?<![\p{L}])\d[\d\s:.,\/+()-]*(?:st|nd|rd|th|k)?(?![\p{L}])/iu',
            '/(?<![\p{L}])(?:ok|okay|hi|hello|hey|hii+|namaste|thanks|thank you|thx)(?![\p{L}])/iu',
        ], ' ', $text));
    }
}
