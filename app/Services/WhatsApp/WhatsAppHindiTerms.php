<?php

namespace App\Services\WhatsApp;

/**
 * Devanagari spellings of phrases the deterministic Sales WhatsApp rules
 * already match in Latin script. Each entry maps to an existing Latin phrase
 * or to the city of an existing CRM product, so no new rule is created: a
 * Hindi message is recognised exactly as its Latin-script equivalent would
 * be. Single words the Latin rules do not match on their own (for example
 * "एम्बुलेंस" or "मरीज़" alone) are deliberately absent.
 *
 * Nukta is ignored when matching (मरीज़ = मरीज).
 */
class WhatsAppHindiTerms
{
    /** Service and urgency phrases, mapped to the Latin phrase the router matches. */
    public const PHRASES = [
        // air_ambulance family
        'एयर एम्बुलेंस' => 'air ambulance',
        'एयर एंबुलेंस' => 'air ambulance',
        'एयर ऐम्बुलेंस' => 'air ambulance',
        'मेडिकल फ्लाइट' => 'medical flight',
        'पेशेंट ट्रांसफर' => 'patient transfer',
        'हॉस्पिटल ट्रांसफर' => 'hospital transfer',
        'आईसीयू' => 'icu',
        'आई सी यू' => 'icu',
        'स्ट्रेचर' => 'stretcher',
        'ऑर्गन ट्रांसफर' => 'organ transfer',
        'मेडिकल इवैक्युएशन' => 'medical evacuation',
        // urgency (existing Latin urgency words)
        'वेंटिलेटर' => 'ventilator',
        'इमरजेंसी' => 'emergency',
        'अर्जेंट' => 'urgent',
        'क्रिटिकल' => 'critical',
        // other families
        'यॉट' => 'yacht',
        'याट' => 'yacht',
        'क्रूज़' => 'cruise',
        'स्पीड बोट' => 'speed boat',
        'स्पीडबोट' => 'speedboat',
        'हॉट एयर बैलून' => 'hot air balloon',
        'बैलून राइड' => 'balloon ride',
        'चारधाम' => 'chardham',
        'चार धाम' => 'char dham',
        'वैष्णो देवी' => 'vaishno devi',
        'वैष्णोदेवी' => 'vaishnodevi',
        'उज्जैन' => 'ujjain',
        'ओंकारेश्वर' => 'omkareshwar',
        'केदारनाथ' => 'kedarnath',
        'प्राइवेट जेट' => 'private jet',
        'प्राइवेट एयरक्राफ्ट' => 'private aircraft',
        'एयरक्राफ्ट चार्टर' => 'aircraft charter',
        'प्लेन चार्टर' => 'plane charter',
        'हेलीकॉप्टर चार्टर' => 'helicopter charter',
        'हेलिकॉप्टर चार्टर' => 'helicopter charter',
        'हेली चार्टर' => 'heli charter',
        'प्लेन राइड' => 'plane ride',
        'हवाई जहाज़ राइड' => 'airplane ride',
        'फ्लाइट राइड' => 'flight ride',
        'हेलीकॉप्टर टूर' => 'helicopter tour',
        'हेलिकॉप्टर टूर' => 'helicopter tour',
        'हेलीकॉप्टर राइड' => 'helicopter ride',
        'हेलिकॉप्टर राइड' => 'helicopter ride',
        'हेलीकाप्टर राइड' => 'helicopter ride',
        'हेलीकॉप्टर जॉयराइड' => 'helicopter joyride',
        'हेली राइड' => 'heli ride',
    ];

    /** Hindi names of the cities in existing CRM product names. */
    public const CITIES = [
        'अहमदाबाद' => 'ahmedabad',
        'मुंबई' => 'mumbai',
        'मुम्बई' => 'mumbai',
        'गोवा' => 'goa',
        'पुणे' => 'pune',
        'मसूरी' => 'mussoorie',
        'मंसूरी' => 'mussoorie',
        'बेंगलुरु' => 'bangalore',
        'बेंगलूरु' => 'bangalore',
        'बैंगलोर' => 'bangalore',
        'बंगलौर' => 'bangalore',
        'अलीगढ़' => 'aligarh',
        'हैदराबाद' => 'hyderabad',
        'सूरत' => 'surat',
        'चेन्नई' => 'chennai',
        'गंगटोक' => 'gangtok',
        'बागडोगरा' => 'bagdogra',
        'शिरडी' => 'shirdi',
        'इंदौर' => 'indore',
        'उज्जैन' => 'ujjain',
        'ओंकारेश्वर' => 'omkareshwar',
        // Finding B: the remaining service cities of the production master
        // export (2026-12-26), spelled as the export names them.
        'दिल्ली' => 'delhi',
        'देहली' => 'delhi',
        'जयपुर' => 'jaipur',
        'आगरा' => 'agra',
        'देहरादून' => 'dehradun',
        'जम्मू' => 'jammu',
        'कटरा' => 'katra',
        'दमन' => 'daman',
        'दीव' => 'diu',
        'मुंद्रा' => 'mundra',
        'मुन्द्रा' => 'mundra',
        'राजकोट' => 'rajkot',
        'वडोदरा' => 'vadodara',
        'बड़ौदा' => 'vadodara',
        'भोपाल' => 'bhopal',
        'मैसूर' => 'mysuru',
        'मैसूरु' => 'mysuru',
        'तिरुवनंतपुरम' => 'thiruvananthapuram',
        'त्रिवेंद्रम' => 'thiruvananthapuram',
        'किशनगढ़' => 'kishangarh',
        'पणजी' => 'panaji',
        'पंजिम' => 'panaji',
        'नॉर्थ गोवा' => 'north goa',
        'उत्तर गोवा' => 'north goa',
        'गोवा वेल्हा' => 'goa velha',
        'बेंगलूरू' => 'bangalore',
    ];

    /**
     * The text followed by the Latin equivalents of every Hindi phrase it
     * contains (one per line), so Latin rules can match. Text without
     * Devanagari is returned unchanged.
     */
    public static function withLatin(string $text, bool $cities = false): string
    {
        if (preg_match('/\p{Devanagari}/u', $text) !== 1) {
            return $text;
        }

        $plain = self::withoutNukta($text);
        $found = [];

        foreach ($cities ? self::PHRASES + self::CITIES : self::PHRASES as $hindi => $latin) {
            if (preg_match('/(?<![\p{L}\p{M}\p{N}])'.preg_quote(self::withoutNukta($hindi), '/').'(?![\p{L}\p{M}\p{N}])/u', $plain) === 1) {
                $found[$latin] = $latin;
            }
        }

        return $found === [] ? $text : $text."\n".implode("\n", $found);
    }

    private static function withoutNukta(string $text): string
    {
        // Precomposed nukta letters (U+0958-U+095F) and the combining nukta;
        // no intl extension needed (the production image does not install it).
        return strtr($text, [
            "\u{0958}" => "\u{0915}", "\u{0959}" => "\u{0916}", "\u{095A}" => "\u{0917}", "\u{095B}" => "\u{091C}",
            "\u{095C}" => "\u{0921}", "\u{095D}" => "\u{0922}", "\u{095E}" => "\u{092B}", "\u{095F}" => "\u{092F}",
            "\u{093C}" => '',
        ]);
    }
}
