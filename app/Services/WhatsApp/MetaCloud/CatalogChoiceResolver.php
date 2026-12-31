<?php

namespace App\Services\WhatsApp\MetaCloud;

use App\Models\MetaCatalogProduct;
use App\Models\WhatsAppAiReplyBatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves a customer's choice ("the sunset one looks good", "I want the
 * second yacht", "let's book the classic yacht") against the catalog items
 * this conversation was actually shown.
 *
 * The offered items come from the conversation's accepted catalog messages
 * (whatsapp_ai_reply_batches.catalog_retailer_ids, in card order), never
 * from per-reply K1/K2 labels. Only mapped items with a verified CRM product
 * can be selected. A recommendation alone selects nothing: the customer's
 * own words must show a choice.
 *
 * Result status: selected | ambiguous | none.
 */
class CatalogChoiceResolver
{
    private const DELIVERED = ['accepted', 'sent', 'delivered', 'read'];

    private const CHOICE = '/(?<![\p{L}])(?:want|wanna|take|taking|book|booking|go\s+with|go\s+for|choose|chose|select|prefer|pick|finali[sz]e|confirm|interested\s+in|looks?\s+(?:good|great|nice|perfect)|sounds?\s+(?:good|great|perfect)|seems?\s+good|works\s+for|let\'?s\s+(?:do|book|go)|i\'?ll\s+have|we\'?ll\s+have|chahiye|chaiye|lena|lenge|le\s+lenge|book\s+kar|pasand|chalega|chalegi|final\s+kar|done)(?![\p{L}])|चाहिए|लेंगे|लेना|बुक|पसंद|चलेगा/iu';

    private const NEGATION = '/(?<![\p{L}])(?:not|don\'?t|do\s+not|doesn\'?t|no(?!\.?\s*\d)|nahi|nahin|mat|instead\s+of)(?![\p{L}])|नहीं/iu';

    private const ORDINALS = [
        0 => ['first', '1st', 'pehla', 'pehli', 'pehle', 'pahla', 'pahli', 'पहला', 'पहली', 'पहले'],
        1 => ['second', '2nd', 'dusra', 'doosra', 'dusri', 'doosri', 'dusre', 'doosre', 'दूसरा', 'दूसरी', 'दूसरे'],
        2 => ['third', '3rd', 'teesra', 'tisra', 'teesri', 'tisri', 'तीसरा', 'तीसरी'],
        3 => ['fourth', '4th', 'chautha', 'chauthi', 'चौथा', 'चौथी'],
        4 => ['fifth', '5th', 'paanchva', 'panchva', 'पांचवा', 'पाँचवाँ'],
    ];

    private const LAST = ['last', 'aakhri', 'akhri', 'aakhiri', 'आखिरी', 'अंतिम'];

    /**
     * Words that only point at "it" / "that one". Anything else left in a
     * choice message may name an option that was never shown.
     */
    private const REFERENTIAL = ['yes', 'yeah', 'yep', 'okay', 'sure', 'great', 'nice', 'good', 'perfect', 'fine', 'this', 'that', 'these', 'those', 'same', 'then', 'please', 'plz', 'pls', 'thanks', 'thank', 'you', 'will', 'would', 'like', 'want', 'wanna', 'take', 'book', 'booking', 'select', 'choose', 'prefer', 'pick', 'confirm', 'looks', 'look', 'sounds', 'seems', 'works', 'let', 'lets', 'haan', 'han', 'theek', 'thik', 'hai', 'hain', 'karna', 'karo', 'kar', 'lenge', 'lena', 'chahiye', 'chaiye', 'pasand', 'chalega', 'chalegi', 'yeh', 'woh', 'isko', 'usko', 'wahi', 'yahi', 'हाँ', 'हां', 'यह', 'ये', 'वाला', 'वाली', 'चाहिए', 'लेंगे', 'ठीक', 'है'];

    private const STOPWORDS = ['the', 'a', 'an', 'of', 'in', 'for', 'with', 'and', 'one', 'option', 'options', 'synthetic', 'wala', 'wali', 'vala', 'vali'];

    /**
     * @return array{latest: Collection, all: Collection} items in card order, latest offer first
     */
    public function offered(string $conversationId, int $days = 7): array
    {
        $empty = ['latest' => collect(), 'all' => collect()];

        if (!Schema::hasTable('meta_catalog_products') || !Schema::hasColumn('whatsapp_ai_reply_batches', 'catalog_retailer_ids')) {
            return $empty;
        }

        $offers = WhatsAppAiReplyBatch::query()
            ->where('conversation_id', $conversationId)
            ->where('delivery_channel', 'meta_catalog')
            ->whereIn('catalog_delivery_status', self::DELIVERED)
            ->where('send_started_at', '>=', now()->subDays(max(1, $days)))
            ->orderByDesc('send_started_at')
            ->get(['catalog_retailer_ids'])
            ->map(fn (WhatsAppAiReplyBatch $batch) => array_values(array_filter((array) $batch->catalog_retailer_ids, 'is_string')))
            ->filter()
            ->values();

        if ($offers->isEmpty()) {
            return $empty;
        }

        $items = MetaCatalogProduct::query()
            ->where('catalog_id', (string) config('meta_catalog.catalog_id'))
            ->whereIn('retailer_id', $offers->flatten()->unique()->values()->all())
            ->where('mapping_status', MetaCatalogProduct::MAPPING_MAPPED)
            ->whereNotNull('product_id')
            ->get()
            ->keyBy('retailer_id');

        $inOrder = fn (array $retailerIds) => collect($retailerIds)->map(fn ($id) => $items->get($id))->filter()->values();

        return [
            'latest' => $inOrder($offers->first()),
            'all' => $offers->flatMap(fn ($set) => $set)->unique()->values()->map(fn ($id) => $items->get($id))->filter()->values(),
        ];
    }

    /**
     * @param string|null $aiItemId  a meta_catalog_products id the AI picked this reply (from its own K-ref)
     * @param string|null $aiName    the option name the AI recorded as the customer's choice
     * @return array{status: string, item: ?MetaCatalogProduct, options: string[], basis: ?string, offered: int}
     */
    public function resolve(string $conversationId, string $customerText, ?string $aiItemId = null, ?string $aiName = null): array
    {
        $offered = $this->offered($conversationId);
        $count = $offered['all']->count();
        $none = ['status' => 'none', 'item' => null, 'options' => [], 'basis' => null, 'offered' => $count];

        // "Please send those options again" asks for the cards, not for one of them.
        if ($count === 0 || CatalogSelectionService::isExplicitResendRequest($customerText)) {
            return $none;
        }

        $text = mb_strtolower(trim($customerText));
        // "Bay Star please" names and requests an option; a question does not.
        $choosing = preg_match(self::CHOICE, $text) === 1
            || (!str_contains($text, "?") && preg_match('/(?<![\p{L}])(?:please|pls|plz|kar\s+do|de\s+do|dedo|kardo)(?![\p{L}])|कृपया/iu', $text) === 1);
        $negated = preg_match(self::NEGATION, $text) === 1;
        $byPosition = $this->byPosition($text, $offered['latest']);
        $byName = $this->byName($text, $offered['all']);
        $referenced = collect([$byPosition])->filter()->merge($byName)->unique('id')->values();

        if ($referenced->isNotEmpty()) {
            if (!$choosing) {
                return $none;
            }

            if ($negated || $referenced->count() > 1) {
                return ['status' => 'ambiguous', 'item' => null, 'options' => $referenced->pluck('name')->map(fn ($n) => (string) $n)->all(), 'basis' => 'customer_text', 'offered' => $count];
            }

            return ['status' => 'selected', 'item' => $referenced->first(), 'options' => [], 'basis' => $byPosition ? 'position' : 'name', 'offered' => $count];
        }

        if (!$choosing || $negated) {
            return $none;
        }

        // "We will take that": the customer chose, the text alone does not say
        // which. The AI's pick counts only if it is one of the offered items.
        $aiItem = $aiItemId !== null ? $offered['all']->firstWhere('id', $aiItemId) : null;

        if (!$aiItem && trim((string) $aiName) !== '') {
            $named = $this->byName(mb_strtolower((string) $aiName), $offered['all']);
            $aiItem = $named->count() === 1 ? $named->first() : null;
        }

        if ($aiItem) {
            return ['status' => 'selected', 'item' => $aiItem, 'options' => [], 'basis' => 'ai_reference', 'offered' => $count];
        }

        // One option shown and "we'll take it": that option. "The sunset one
        // looks good" when only Classic was shown names something else.
        if ($offered['latest']->count() === 1 && !$this->namesSomethingElse($text, $offered['latest']->first())) {
            return ['status' => 'selected', 'item' => $offered['latest']->first(), 'options' => [], 'basis' => 'single_offer', 'offered' => $count];
        }

        return ['status' => 'ambiguous', 'item' => null, 'options' => $offered['latest']->pluck('name')->map(fn ($n) => (string) $n)->all(), 'basis' => 'unspecified', 'offered' => $count];
    }

    private function namesSomethingElse(string $text, MetaCatalogProduct $shown): bool
    {
        $left = array_diff($this->tokens($text), $this->tokens((string) $shown->name), self::REFERENTIAL);

        return $left !== [];
    }

    /** "Bay Star Yacht in Goa, 10 Guests" as people write it: "Bay Star Yacht". */
    public static function shortName(string $name): string
    {
        $name = (string) preg_replace('/\s*\([^)]*\)\s*$/u', '', explode(',', $name)[0]);
        $short = trim((string) preg_replace('/\s+in\s+[\p{L} ]+$/iu', '', $name));

        return $short !== '' ? $short : trim($name);
    }

    /** Items the text names by their distinctive words. */
    public function named(string $text, Collection $items): Collection
    {
        // "Yacht" is in most names and points at none of them.
        $shared = $items->flatMap(fn (MetaCatalogProduct $item) => $this->tokens((string) $item->name))->countBy()->filter(fn ($count) => $count > 1)->keys();
        $text = mb_strtolower($text);

        foreach ($shared as $word) {
            $text = (string) preg_replace('/(?<![\p{L}\p{N}])'.preg_quote((string) $word, '/').'(?![\p{L}\p{N}])/u', ' ', $text);
        }

        return $this->byName($text, $items);
    }

    /** The item a text points at by its place in the list ("the second one"). */
    public function atPosition(string $text, Collection $items): ?MetaCatalogProduct
    {
        return $this->byPosition(mb_strtolower($text), $items);
    }

    private function byPosition(string $text, Collection $latest): ?MetaCatalogProduct
    {
        if ($latest->isEmpty()) {
            return null;
        }

        foreach (self::ORDINALS as $index => $words) {
            foreach ($words as $word) {
                if ($this->hasWord($text, $word)) {
                    return $latest->get($index);
                }
            }
        }

        foreach (self::LAST as $word) {
            if ($this->hasWord($text, $word)) {
                return $latest->last();
            }
        }

        if (preg_match('/(?:option|number|no\.?|#)\s*([1-5])(?!\d)/u', $text, $m) === 1) {
            return $latest->get(((int) $m[1]) - 1);
        }

        return null;
    }

    /**
     * Items whose distinctive name words (words not shared by every offered
     * item, e.g. "sunset", "classic") appear in the text; the most hits win.
     */
    private function byName(string $text, Collection $items): Collection
    {
        if ($items->isEmpty()) {
            return collect();
        }

        $tokens = $items->mapWithKeys(fn (MetaCatalogProduct $item) => [$item->id => $this->tokens((string) $item->name)]);
        $common = $items->count() > 1 ? array_values(array_intersect(...$tokens->values()->all())) : [];
        $scores = [];

        foreach ($tokens as $id => $words) {
            $distinctive = array_diff($words, $common);
            $hits = array_filter($distinctive, fn ($word) => $this->hasWord($text, $word));

            if ($hits !== []) {
                $scores[$id] = count($hits);
            }
        }

        if ($scores === []) {
            return collect();
        }

        $best = max($scores);
        $winners = array_keys(array_filter($scores, fn ($score) => $score === $best));

        return $items->filter(fn (MetaCatalogProduct $item) => in_array($item->id, $winners, true))->values();
    }

    /** @return string[] */
    private function tokens(string $name): array
    {
        $name = mb_strtolower(preg_replace('/\([^)]*\)/u', ' ', $name) ?? '');
        $words = preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, fn ($word) => mb_strlen($word) >= 3 && !in_array($word, self::STOPWORDS, true))));
    }

    private function hasWord(string $text, string $word): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/u', $text) === 1;
    }
}
