<?php

namespace App\Services\WhatsApp;

use App\Models\MetaCatalogProduct;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\MetaCatalog\CatalogEligibilityService;
use App\Services\MetaCatalog\MetaGraphCatalogClient;
use App\Services\WhatsApp\MetaCloud\CatalogChoiceResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * "Can I see the yacht pictures please?": the verified Meta Catalog photo of
 * the option this conversation is about, sent as an ordinary WhatCRM image.
 *
 * Only options already matched to the customer's service and location are
 * considered, each checked again for mapping, freshness and price conflicts.
 * The catalog images are WebP, which WhatsApp does not accept, so Meta's JPEG
 * copy of the same product image is looked up (one GET, nothing is stored).
 * One photo per reply. Without a verified photo the text says so; a photo is
 * never promised, and never replaced by the photo of another option.
 */
class ProductPhotoService
{
    private const NOUN = '(?:photos?|pictures?|pics?|images?|snaps?|fotos?|tasv?ee?re?i?n?|फोटो|फ़ोटो|तस्वीर(?:ें)?|पिक्चर)';

    private const ASKS = '(?:see|show|send|share|have|any|view|look|get|need|want|provide|please|pls|plz|can|could|dekh\w*|dikha\w*|bhej\w*|chahiye|chaiye|milega|milegi|hai|do|दिखा\S*|देख\S*|भेज\S*|चाहिए|है)';

    private CatalogEligibilityService $eligibility;

    private const YES = '/^(?:yes|yeah|yep|sure|ok|okay|please|ha+n?|haanji|ji|zaroor|हाँ|हां|जी|ज़रूर)(?:\s+(?:please|pls|sure|ji|haan|dikhao|bhejo|show|send|जी|दिखाइए))*[\s.!]*$/iu';

    private CatalogChoiceResolver $choices;

    private MetaGraphCatalogClient $catalog;

    public function __construct(CatalogEligibilityService $eligibility, CatalogChoiceResolver $choices, MetaGraphCatalogClient $catalog)
    {
        $this->eligibility = $eligibility;
        $this->choices = $choices;
        $this->catalog = $catalog;
    }

    /** "Yes" right after a photo whose caption offered to show another one. */
    public static function acceptsOffer(WhatsAppConversation $conversation, string $text): bool
    {
        if (preg_match(self::YES, trim($text)) !== 1) {
            return false;
        }

        $last = WhatsAppMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outgoing')
            ->orderByDesc('message_at')->orderByDesc('created_at')
            ->first(['id', 'message_type', 'body']);

        return $last !== null && $last->message_type === 'image' && preg_match('/see one of these|inki photo|इनकी फोटो/u', (string) $last->body) === 1;
    }

    public static function isRequest(?string $text): bool
    {
        $text = mb_strtolower(trim((string) $text));

        // The customer's own pictures, or a photographer / photoshoot, are something else.
        if (preg_match('/\b(?:photo\s*shoot|photograph(?:y|er|ers))\b|\b(?:i\s+am|i\'?m|i\s+have|i\'?ve|i\s+will|i\'?ll|we\s+are)\s+(?:sharing|sent|shared|send|share|attached|attaching)\b|\b(?:my|our|passport|id)\s+(?:photo|picture|pic|image)/u', $text) === 1) {
            return false;
        }

        return preg_match('/(?<![\p{L}])'.self::NOUN.'(?![\p{L}])/u', $text) === 1
            && (preg_match('/(?<![\p{L}])'.self::ASKS.'(?![\p{L}])/u', $text) === 1 || str_contains($text, '?') || str_word_count($text) <= 4);
    }

    /**
     * @param array $catalog the reply's catalog meta (refs and locations)
     * @return array{text: string, image: ?array{url: string, name: string}}
     */
    public function plan(WhatsAppConversation $conversation, array $catalog, array $state, string $customerText, string $language): array
    {
        $items = $this->items($catalog, $state);
        $chosen = $this->discussed($conversation, $items, $state, $customerText);

        if (preg_match(self::YES, trim($customerText)) === 1) {
            $chosen = $chosen->slice(1)->values();
        }

        $item = null;
        $url = null;

        foreach ($chosen->take(2) as $candidate) {
            if (($url = $this->imageFor($candidate)) !== null) {
                $item = $candidate;
                break;
            }
        }

        if (!$item) {
            return ['text' => $this->noPhoto($language), 'image' => null];
        }

        $others = $chosen->reject(fn (MetaCatalogProduct $other) => $other->id === $item->id)
            ->filter(fn (MetaCatalogProduct $other) => trim((string) $other->image_url) !== '')
            ->take(3)->map(fn (MetaCatalogProduct $other) => $this->name($other))->values()->all();
        $price = preg_match('/\b(?:price|cost|rate|kitna|kitne|charges?)\b|कीमत|कितन|रेट/iu', $customerText) === 1
            ? collect((array) ($catalog['refs'] ?? []))->firstWhere('retailer_id', (string) $item->retailer_id)['price_minor'] ?? null
            : null;

        return [
            'text' => $this->caption($this->name($item), is_numeric($price) ? (int) $price : null, $others, $language),
            'image' => ['url' => $url, 'name' => $this->name($item)],
        ];
    }

    /** A public HTTPS JPEG or PNG link whose signed address has not expired; else null. */
    public static function usableImage(?string $url): ?string
    {
        $url = trim((string) $url);
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (
            !filter_var($url, FILTER_VALIDATE_URL) || mb_strlen($url) > 2000
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)
            || !str_contains($host, '.') || preg_match('/\.(?:local|internal|test|localhost)$/', $host) === 1
            // WhatsApp accepts JPEG and PNG images only.
            || preg_match('/\.(?:jpe?g|png)$/i', (string) ($parts['path'] ?? '')) !== 1
        ) {
            return null;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);

        // Meta CDN links carry their expiry as a hexadecimal timestamp.
        if (is_string($query['oe'] ?? null) && ctype_xdigit($query['oe']) && hexdec($query['oe']) < now()->addMinutes(5)->getTimestamp()) {
            return null;
        }

        return $url;
    }

    /** The catalog's own link when WhatsApp accepts it, else Meta's JPEG copy of that same image. */
    private function imageFor(MetaCatalogProduct $item): ?string
    {
        if (trim((string) $item->image_url) === '') {
            return null;
        }

        $url = self::usableImage($item->image_url);

        if ($url !== null || trim((string) $item->meta_product_id) === '') {
            return $url;
        }

        try {
            foreach ($this->catalog->productImageUrls((string) $item->meta_product_id, (string) $item->retailer_id) as $copy) {
                if (($url = self::usableImage($copy)) !== null) {
                    return $url;
                }
            }
        } catch (\Throwable $exception) {
            Log::warning('crm.whatsapp.product_photo_lookup_failed', ['exception' => get_class($exception)]);
        }

        return null;
    }

    private function items(array $catalog, array $state): Collection
    {
        $retailerIds = collect((array) ($catalog['refs'] ?? []))->pluck('retailer_id')->filter()->map(fn ($id) => (string) $id)->values()->all();
        $locations = array_values(array_unique(array_merge((array) ($catalog['locations'] ?? []), $this->eligibility->locations($state))));

        if ($retailerIds === []) {
            return collect();
        }

        return MetaCatalogProduct::query()
            ->where('catalog_id', trim((string) config('meta_catalog.catalog_id')))
            ->whereIn('retailer_id', $retailerIds)
            ->get()
            ->filter(fn (MetaCatalogProduct $item) => $this->eligibility->isSendable($item, $locations))
            ->sortBy(fn (MetaCatalogProduct $item) => array_search((string) $item->retailer_id, $retailerIds, true))
            ->values();
    }

    /** The option named now, chosen earlier or last recommended; else the matched options. */
    private function discussed(WhatsAppConversation $conversation, Collection $items, array $state, string $customerText): Collection
    {
        if ($items->count() < 2) {
            return $items;
        }

        $named = $this->choices->named($customerText, $items);

        if ($named->isNotEmpty()) {
            return $named;
        }

        $recent = WhatsAppMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outgoing')
            ->orderByDesc('message_at')->orderByDesc('created_at')
            ->limit(6)->pluck('body');
        $shown = collect();

        foreach ($recent as $body) {
            $body = mb_strtolower((string) $body);
            $shown = $items
                ->map(fn (MetaCatalogProduct $item) => ['item' => $item, 'at' => mb_strpos($body, mb_strtolower($this->choices::shortName((string) $item->name)))])
                ->filter(fn ($row) => $row['at'] !== false)
                ->sortBy('at')->pluck('item')->values();

            if ($shown->isNotEmpty()) {
                break;
            }
        }

        $position = $this->choices->atPosition($customerText, $shown);

        if ($position) {
            return collect([$position]);
        }

        $preferred = trim((string) ($state['preferred_option'] ?? ''));
        $preferred = $preferred !== '' ? $this->choices->named($preferred, $items) : collect();

        if ($preferred->count() === 1 && ($shown->isEmpty() || $shown->contains('id', $preferred->first()->id))) {
            return $preferred;
        }

        return $shown->isNotEmpty() ? $shown : $items;
    }

    private function name(MetaCatalogProduct $item): string
    {
        return trim((string) preg_replace('/\s*\([^)]*\)\s*$/u', '', explode(',', (string) $item->name)[0]));
    }

    private function caption(string $name, ?int $price, array $others, string $language): string
    {
        $price = $price !== null && $price > 0 ? '₹'.number_format($price / 100, $price % 100 === 0 ? 0 : 2) : null;
        $others = implode(', ', array_map(fn ($other) => '*'.$other.'*', $others));

        return match ($language) {
            CustomerLanguage::HI => '*'.$name.'* की फोटो।'.($price ? ' कीमत: '.$price.'।' : '')
                .($others !== '' ? ' क्या आप इनकी फोटो भी देखना चाहेंगे: '.$others.'?' : ' क्या यह विकल्प आपको पसंद है?'),
            CustomerLanguage::HINGLISH => 'Ye *'.$name.'* ki photo hai.'.($price ? ' Price: '.$price.'.' : '')
                .($others !== '' ? ' Kya aap inki photo bhi dekhna chahenge: '.$others.'?' : ' Kya ye option aapko pasand hai?'),
            default => 'Here is a photo of *'.$name.'*.'.($price ? ' Price: '.$price.'.' : '')
                .($others !== '' ? ' Would you like to see one of these too: '.$others.'?' : ' Does this option suit you?'),
        };
    }

    private function noPhoto(string $language): string
    {
        return match ($language) {
            CustomerLanguage::HI => 'इस विकल्प की सत्यापित फोटो अभी मेरे पास यहाँ भेजने के लिए नहीं है। आप इसके बारे में क्या जानना चाहेंगे? मैं जानकारी दे सकता हूँ।',
            CustomerLanguage::HINGLISH => 'Is option ki verified photo abhi mere paas yahan bhejne ke liye nahi hai. Aap iske baare mein kya jaanna chahenge? Main details bata sakta hoon.',
            default => 'I do not have a verified photo of this option to send here right now. What would you like to know about it? I can share the details.',
        };
    }
}
