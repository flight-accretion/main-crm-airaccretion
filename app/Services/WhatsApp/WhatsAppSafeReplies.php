<?php

namespace App\Services\WhatsApp;

/**
 * Fixed customer texts used when an AI reply must not or cannot be used:
 * the availability-safe fallback and the closing acknowledgement on a
 * handoff. They make no claim about price, availability, booking or payment,
 * and exist in English, Hindi and Roman Hindi (Hinglish).
 */
class WhatsAppSafeReplies
{
    public const LANG_EN = 'en';

    public const LANG_HI = 'hi';

    public const LANG_HINGLISH = 'hinglish';

    private const HANDOFF = [
        'urgent' => [
            self::LANG_EN => 'We have alerted our air ambulance team and a specialist will contact you as quickly as possible. In a medical emergency, please also contact local emergency services.',
            self::LANG_HI => 'हमने अपनी एयर एम्बुलेंस टीम को सूचित कर दिया है, हमारे विशेषज्ञ जल्द से जल्द आपसे संपर्क करेंगे। मेडिकल इमरजेंसी में कृपया स्थानीय आपातकालीन सेवाओं से भी संपर्क करें।',
            self::LANG_HINGLISH => 'Humne apni air ambulance team ko alert kar diya hai, hamare specialist jald se jald aapse contact karenge. Medical emergency mein please local emergency services se bhi contact karein.',
        ],
        'booking' => [
            self::LANG_EN => 'Thank you! I am connecting you with our booking team. They will confirm availability, the final price and payment details with you here shortly.',
            self::LANG_HI => 'धन्यवाद! मैं आपको हमारी बुकिंग टीम से जोड़ रहा हूँ। वे उपलब्धता, अंतिम कीमत और भुगतान की जानकारी जल्द ही यहीं आपसे कन्फर्म करेंगे।',
            self::LANG_HINGLISH => 'Thank you! Main aapko hamari booking team se connect kar raha hoon. Woh availability, final price aur payment details jaldi hi yahin aapse confirm karenge.',
        ],
        'human' => [
            self::LANG_EN => 'Sure, I am connecting you with a member of our team. They will reply to you here shortly.',
            self::LANG_HI => 'ज़रूर, मैं आपको हमारी टीम के एक सदस्य से जोड़ रहा हूँ। वे जल्द ही यहीं आपको जवाब देंगे।',
            self::LANG_HINGLISH => 'Zaroor, main aapko hamari team ke ek member se connect kar raha hoon. Woh jaldi hi yahin aapko reply karenge.',
        ],
        'discount' => [
            self::LANG_EN => 'Thank you for asking. Offers and discounts are decided by our sales team, so I am connecting you with them. They will reply here shortly.',
            self::LANG_HI => 'पूछने के लिए धन्यवाद। ऑफ़र और डिस्काउंट हमारी सेल्स टीम तय करती है, इसलिए मैं आपको उनसे जोड़ रहा हूँ। वे जल्द ही यहीं जवाब देंगे।',
            self::LANG_HINGLISH => 'Poochne ke liye thank you. Offers aur discounts hamari sales team decide karti hai, isliye main aapko unse connect kar raha hoon. Woh jaldi hi yahin reply karenge.',
        ],
        'cancellation' => [
            self::LANG_EN => 'I have passed your request to our team. They will contact you here shortly.',
            self::LANG_HI => 'मैंने आपका अनुरोध हमारी टीम तक पहुँचा दिया है। वे जल्द ही यहीं आपसे संपर्क करेंगे।',
            self::LANG_HINGLISH => 'Maine aapki request hamari team tak pahuncha di hai. Woh jaldi hi yahin aapse contact karenge.',
        ],
        'general' => [
            self::LANG_EN => 'Thank you. A member of our team will continue this conversation with you here shortly.',
            self::LANG_HI => 'धन्यवाद। हमारी टीम के एक सदस्य जल्द ही यहीं आपसे बातचीत जारी रखेंगे।',
            self::LANG_HINGLISH => 'Thank you. Hamari team ka ek member jaldi hi yahin aapse baat aage badhayega.',
        ],
    ];

    private const AVAILABILITY_FALLBACK = [
        self::LANG_EN => 'Thank you! Availability for your preferred date and time is confirmed by our team at the time of booking, so I cannot confirm a slot here. I am happy to help you choose a suitable option meanwhile.',
        self::LANG_HI => 'धन्यवाद! आपकी पसंद की तारीख और समय की उपलब्धता बुकिंग के समय हमारी टीम कन्फर्म करती है, इसलिए मैं यहाँ स्लॉट कन्फर्म नहीं कर सकता। तब तक मैं आपके लिए सही विकल्प चुनने में मदद कर सकता हूँ।',
        self::LANG_HINGLISH => 'Thank you! Aapki date aur time ki availability booking ke time hamari team confirm karti hai, isliye main yahan slot confirm nahi kar sakta. Tab tak main aapke liye sahi option chunne mein help kar sakta hoon.',
    ];

    private const AVAILABILITY_FALLBACK_WITH_OPTIONS = [
        self::LANG_EN => 'Here are suitable options for you. Availability for your date and time is confirmed by our team at the time of booking.',
        self::LANG_HI => 'आपके लिए उपयुक्त विकल्प ये हैं। आपकी तारीख और समय की उपलब्धता बुकिंग के समय हमारी टीम कन्फर्म करती है।',
        self::LANG_HINGLISH => 'Aapke liye suitable options ye hain. Aapki date aur time ki availability booking ke time hamari team confirm karti hai.',
    ];

    /** Finding C: an explicit resend was refused (just sent, uncertain or daily cap). */
    private const RESEND_REFUSED = [
        self::LANG_EN => 'I shared these options with you a little earlier in this chat, so please scroll up to see them. Which of them would you like to know more about?',
        self::LANG_HI => 'मैंने ये विकल्प इसी चैट में थोड़ी देर पहले भेजे हैं, कृपया ऊपर स्क्रॉल करके देखें। इनमें से किसके बारे में आप और जानना चाहेंगे?',
        self::LANG_HINGLISH => 'Maine ye options isi chat mein thodi der pehle bheje hain, please upar scroll karke dekhiye. Inmein se kis option ke baare mein aap aur jaanna chahenge?',
    ];

    /** A refused resend after an uncertain or unconfirmed send: no delivery is claimed. */
    private const RESEND_REFUSED_UNCONFIRMED = [
        self::LANG_EN => 'I am not able to send the option cards again just now. Tell me what matters most to you, such as your date or group size, and I will help you choose.',
        self::LANG_HI => 'मैं अभी विकल्प कार्ड दोबारा नहीं भेज पा रहा हूँ। आपके लिए सबसे ज़रूरी क्या है, जैसे तारीख या लोगों की संख्या, बताइए, मैं सही विकल्प चुनने में मदद करूँगा।',
        self::LANG_HINGLISH => 'Main abhi option cards dobara nahi bhej pa raha hoon. Aapke liye sabse zaroori kya hai, jaise date ya kitne log, bataiye, main sahi option chunne mein help karunga.',
    ];

    /** Finding F: a budget question kept with the AI when its draft was a handoff closing. */
    private const BUDGET_KEEP_HELPING = [
        self::LANG_EN => 'Thank you for sharing your budget. I will suggest the options that come closest to it. How many people will be joining?',
        self::LANG_HI => 'अपना बजट बताने के लिए धन्यवाद। मैं इसके सबसे करीब वाले विकल्प सुझाऊँगा। कितने लोग साथ होंगे?',
        self::LANG_HINGLISH => 'Budget batane ke liye thank you. Main iske sabse kareeb wale options suggest karunga. Kitne log saath honge?',
    ];

    /** Phrases of a handoff closing ("I am connecting you with our team"). */
    private const HANDOFF_ANNOUNCEMENT = '/\bconnect(?:ing)?\s+you\b|\b(?:our|the)\s+(?:sales\s+|booking\s+)?team\s+(?:member\s+)?will\s+(?:contact|continue|reach|call|get\s+back|reply|assist)\b|\b(?:team|executive|expert|someone)\s+will\s+(?:contact|call|reach)\s+you\b|\bhanding\s+(?:you\s+)?over\b|\bconnect\s+kar\s+(?:raha|rahi|rahe)\b|\bteam\s+(?:aapse|aapko)\s+(?:contact|call)\b|जोड़\s*रह|संपर्क\s*करेंगे/iu';

    public static function resendRefused(string $language, bool $previousConfirmed = true): string
    {
        $texts = $previousConfirmed ? self::RESEND_REFUSED : self::RESEND_REFUSED_UNCONFIRMED;

        return $texts[$language] ?? $texts[self::LANG_EN];
    }

    /** One opt-out confirmation (policy D2). No question, no selling. */
    private const OPT_OUT_CONFIRMATION = [
        self::LANG_EN => 'Understood. We will not send you any more promotional messages. You will still receive updates about any booking you have with us.',
        self::LANG_HI => 'ठीक है। हम आपको आगे कोई प्रमोशनल मैसेज नहीं भेजेंगे। आपकी किसी बुकिंग से जुड़े अपडेट आपको मिलते रहेंगे।',
        self::LANG_HINGLISH => 'Theek hai. Hum aapko aage koi promotional message nahi bhejenge. Aapki kisi booking se jude updates aapko milte rahenge.',
    ];

    public static function optOutConfirmation(string $language): string
    {
        return self::OPT_OUT_CONFIRMATION[$language] ?? self::OPT_OUT_CONFIRMATION[self::LANG_EN];
    }

    public static function budgetKeepHelping(string $language): string
    {
        return self::BUDGET_KEEP_HELPING[$language] ?? self::BUDGET_KEEP_HELPING[self::LANG_EN];
    }

    /** Safe continuation only when a pricing draft was a handoff closing. */
    public static function priceKeepHelping(string $language): string
    {
        return match ($language) {
            self::LANG_HI => 'मैं कीमत और विकल्पों की जानकारी यहीं देने में मदद कर सकता हूँ। सही कीमत चुने गए विकल्प पर निर्भर करती है।',
            self::LANG_HINGLISH => 'Main price aur options ki details yahin dene mein help kar sakta hoon. Sahi price selected option par depend karta hai.',
            default => 'I can help with pricing and options here. The exact price depends on the option selected.',
        };
    }

    /** The customer's own words ask about a price (English, Hindi, Hinglish). */
    public static function asksPrice(string $text): bool
    {
        return preg_match('/\b(?:price|pricing|prices|cost|costs|rate|rates|charges?|fare|quote|quotation|kitna|kitne|kitni|ketla|daam|paisa|budget|how\s+much)\b|कीमत|कितना|कितने|कितनी|रेट|चार्ज|दाम|खर्च|किराया/iu', $text) === 1;
    }

    /**
     * The AI's free-text reason for wanting a person is only about an
     * ordinary price. Custom, bulk, charter, discount, conflict and every
     * mandatory category (booking, payment, complaint, ...) stay with people.
     */
    public static function isOrdinaryPriceReason(string $reason): bool
    {
        $plain = trim((string) preg_replace('/[_-]+/u', ' ', mb_strtolower($reason)));

        return preg_match('/\b(?:price|prices|pricing|cost|costs|rates?|charges?|fare|quote|quotation)\b/u', $plain) === 1
            && preg_match('/conflict|budget|charter|\bcustom(?!er)|corporate|group|bulk|b2b|agent|commission|net rate|discount|offer|negotiat|cheaper|best price|book|reserv|pay|invoice|advance|refund|cancel|complain|unhappy|angry|human|(?<!per )person\b|executive|\bcall|urgent|emergency|medical|ambulance/u', $plain) !== 1;
    }

    public static function announcesHandoff(string $text): bool
    {
        return preg_match(self::HANDOFF_ANNOUNCEMENT, $text) === 1;
    }

    /**
     * The customer's language from their own latest text, then the AI state.
     */
    public static function language(?string $customerText, array $state = []): string
    {
        return self::supported(CustomerLanguage::effective([$customerText], (string) ($state['language'] ?? '')));
    }

    /** The fixed texts exist in three languages; any other customer gets English. */
    public static function supported(string $language): string
    {
        return in_array($language, [self::LANG_HI, self::LANG_HINGLISH], true) ? $language : self::LANG_EN;
    }

    /**
     * Verified prices given by the CRM when the AI's own draft could not be
     * used. The basis is not claimed: the catalog does not state it.
     *
     * @param array<int, array{name: string, price: string}> $options
     */
    public static function verifiedPrices(string $language, array $options, bool $lowest = false): string
    {
        $list = implode("\n", array_map(fn ($option) => '• *'.$option['name'].'*: '.$option['price'], $options));

        return match ($language) {
            self::LANG_HI => ($lowest ? 'सबसे कम कीमत यह है:' : 'कीमत यह है:')."\n".$list."\nकीमत में क्या शामिल है और उपलब्धता, बुकिंग से पहले हमारी टीम कन्फर्म करती है। आपको कौन सा विकल्प पसंद है?",
            self::LANG_HINGLISH => ($lowest ? 'Sabse kam price ye hai:' : 'Price ye hai:')."\n".$list."\nPrice mein kya included hai aur availability, booking se pehle hamari team confirm karti hai. Aapko kaunsa option pasand hai?",
            default => ($lowest ? 'The lowest price is:' : 'Here is the current price:')."\n".$list."\nOur team confirms what is included and the availability before booking. Which option do you prefer?",
        };
    }

    /** An attachment without words: received, not seen, and what is needed instead. */
    public static function mediaReceived(string $language): string
    {
        return match ($language) {
            self::LANG_HI => 'आपकी फ़ाइल मिल गई, धन्यवाद। मैं इसे यहाँ देख या सुन नहीं सकता। कृपया ज़रूरी जानकारी लिखकर भेज दीजिए।',
            self::LANG_HINGLISH => 'Aapki file mil gayi, thank you. Main ise yahan dekh ya sun nahi sakta. Please zaroori details type karke bhej dijiye.',
            default => 'Thank you, I received your file. I cannot open or listen to it here, so please type the key details for me.',
        };
    }

    private const QUOTE_FIELDS = [
        'service_family' => ['the service and the city', 'सेवा और शहर', 'kaunsi service aur city'],
        'origin' => ['the starting city', 'कहाँ से', 'starting city'],
        'destination' => ['the destination', 'कहाँ तक', 'destination'],
        'city' => ['the city', 'शहर', 'city'],
        'date' => ['the date', 'तारीख', 'date'],
        'passengers' => ['the number of people', 'लोगों की संख्या', 'kitne log'],
        'patient_location' => ['where the patient is now', 'मरीज़ अभी कहाँ हैं', 'patient abhi kahan hai'],
        'date_or_urgency' => ['when it is needed', 'कब चाहिए', 'kab chahiye'],
        'product_name' => ['which yatra or package', 'कौन सी यात्रा या पैकेज', 'kaunsi yatra ya package'],
    ];

    /**
     * No verified price exists: says so and asks for what a quotation needs.
     *
     * @param string[] $missing required fields the customer has not given
     */
    public static function quotationDetails(string $language, array $missing): ?string
    {
        $column = $language === self::LANG_HI ? 1 : ($language === self::LANG_HINGLISH ? 2 : 0);
        $fields = array_slice(array_values(array_filter(array_map(fn ($field) => self::QUOTE_FIELDS[$field][$column] ?? null, $missing))), 0, 3);

        if ($fields === []) {
            return null;
        }

        $list = implode(', ', $fields);

        return match ($language) {
            self::LANG_HI => 'इसकी सही कीमत आपकी ज़रूरत के अनुसार हमारी टीम बताती है। कृपया बताइए: '.$list.'।',
            self::LANG_HINGLISH => 'Iska exact price aapki requirement ke hisaab se hamari team batati hai. Please ye bataiye: '.$list.'.',
            default => 'The exact price for this is prepared by our team for your requirement. Please share: '.$list.'.',
        };
    }

    /**
     * The acknowledgement category for a handoff reason.
     */
    public static function handoffCategory(string $reason): string
    {
        $reason = mb_strtolower($reason);

        return match (true) {
            str_contains($reason, 'urgent') || str_contains($reason, 'ambulance') || str_contains($reason, 'medical') => 'urgent',
            str_contains($reason, 'discount') => 'discount',
            str_contains($reason, 'cancel') || str_contains($reason, 'refund') || str_contains($reason, 'complaint') => 'cancellation',
            str_contains($reason, 'ready_to_') || str_contains($reason, 'booking') || str_contains($reason, 'payment') || str_contains($reason, 'catalog_order') => 'booking',
            str_contains($reason, 'human') || str_contains($reason, 'agent') => 'human',
            default => 'general',
        };
    }

    public static function handoffAcknowledgement(string $reason, string $language): string
    {
        $texts = self::HANDOFF[self::handoffCategory($reason)];

        return $texts[$language] ?? $texts[self::LANG_EN];
    }

    public static function availabilityFallback(string $language, bool $withOptions): string
    {
        $texts = $withOptions ? self::AVAILABILITY_FALLBACK_WITH_OPTIONS : self::AVAILABILITY_FALLBACK;

        return $texts[$language] ?? $texts[self::LANG_EN];
    }
}
