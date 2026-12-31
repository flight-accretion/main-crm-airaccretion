<?php

namespace App\Services\WhatsApp\MetaCloud;

use App\Models\MetaCatalogProduct;
use App\Services\MetaCatalog\CatalogEligibilityService;
use App\Services\WhatsAppDeterministicRouterService;
use Illuminate\Support\Collection;

/**
 * The catalog items the AI may choose from for one reply.
 *
 * Items come from verified mappings only:
 *  - the CRM product the conversation has resolved (or its website product); or,
 *    when no product is resolved yet (the customer need not name one),
 *  - service discovery: the CRM products whose names the deterministic router
 *    classifies as the customer's service family.
 * Either way each item must be mapped to one of those CRM products, present,
 * fresh, conflict-free and offered at the customer's city, origin or
 * destination (or, before any location is in state, at a catalog city the
 * customer's own message names). Nothing here writes to the conversation,
 * the lead or the selected product.
 *
 * Capacity and budget filter only when the catalog states them; occasion,
 * duration and preferences are judged by the AI from the short details. The
 * AI sees opaque references (K1, K2...): never retailer IDs, Meta IDs or
 * prices.
 */
class CatalogCandidateService
{
    private CatalogEligibilityService $eligibility;

    public function __construct(CatalogEligibilityService $eligibility)
    {
        $this->eligibility = $eligibility;
    }

    /**
     * @return array{map: array<string, string>, lines: string[], meta: array}
     */
    public function forReply(Collection $products, array $state, ?string $customerText = null): array
    {
        $empty = ['map' => [], 'lines' => [], 'meta' => []];

        // Reading verified catalog options is independent of native card delivery.
        // CatalogEligibilityService still enforces mapping, freshness and location.

        $mode = 'resolved_product';
        $resolved = $this->resolvedProducts($products, $state);

        if ($resolved->isEmpty()) {
            $mode = 'service_discovery';
            $resolved = $this->discoveredProducts($products, $state, $customerText);
        }

        if ($resolved->isEmpty()) {
            return $empty;
        }

        $locations = $this->eligibility->locations($state);

        if ($locations === []) {
            $locations = $this->mentionedLocations($resolved, (string) $customerText);
        }

        if ($locations === []) {
            return $empty;
        }

        $items = $this->eligibility->eligible($resolved, $state, 200, $locations);
        if (empty($state['passengers']) && ($stated = $this->statedGroupSize((string) $customerText)) !== null) {
            // The group size the customer just wrote, before the reply records it.
            $state['passengers'] = (string) $stated;
        }

        if (empty($state['budget']) && ($statedBudget = $this->statedBudget((string) $customerText)) !== null) {
            // Likewise the budget just written ("budget around 10k").
            $state['budget'] = $statedBudget;
        }

        // The wording of the new message decides strict / per-person budgets
        // as well as the recorded budget text does.
        $state['_budget_text'] = (string) $customerText;

        [$items, $excluded] = $this->fit($items, $state);
        $websiteProductId = (int) ($state['website_service_product_id'] ?? 0);

        if ($websiteProductId > 0) {
            // The exact website product the customer chose comes first.
            $items = $items->sortBy(fn (MetaCatalogProduct $item) => (int) $item->website_service_product_id === $websiteProductId ? 0 : 1)->values();
        }

        // The lowest price among everything that fits, not only the options shown.
        $priced = $items->filter(fn (MetaCatalogProduct $item) => (int) $this->priceMinor($item) > 0)->sortBy(fn (MetaCatalogProduct $item) => $this->priceMinor($item))->values();
        $lowest = $priced->filter(fn (MetaCatalogProduct $item) => $this->priceMinor($item) === $this->priceMinor($priced->first()))->take(3)
            ->map(fn (MetaCatalogProduct $item) => ['name' => (string) $item->name, 'price_minor' => $this->priceMinor($item)])->values()->all();

        if ($priced->isNotEmpty() && self::meansCheapest((string) $customerText)) {
            $items = $priced->concat($items->diff($priced))->values();
        }

        $items = $items->take(max(1, (int) config('meta_whatsapp.catalog.max_candidates', 8)))->values();

        if ($items->isEmpty()) {
            return $empty;
        }

        $map = [];
        $lines = [];
        $refs = [];
        $passengers = $this->passengers($state['passengers'] ?? null);
        $budget = $this->budgetMinor($state['budget'] ?? null);
        $comparable = $budget !== null && empty($excluded['budget_per_person']);

        foreach ($items as $index => $item) {
            $ref = 'K'.($index + 1);
            $map[$ref] = (string) $item->id;
            $price = $this->priceMinor($item);
            $refs[$ref] = [
                'retailer_id' => (string) $item->retailer_id,
                'crm_product_id' => (string) $item->product_id,
                'name' => (string) $item->name,
                // Fresh, conflict-free INR price (eligibility already required
                // freshness and no conflict); rendered only from a token.
                'price_minor' => $price,
                // How far above the stated budget (paise); rendered only from
                // {{catalog_budget_gap:K1}}, never typed by the AI.
                'budget_gap_minor' => $comparable && $price !== null && $price > $budget ? $price - $budget : null,
                // The catalog itself says the price is for the whole boat or aircraft.
                'whole_price' => preg_match('/\bprice\b[^.\n]{0,40}\b(?:whole|entire|full)\s+(?:boat|yacht|vessel|aircraft|helicopter|group)\b/iu', (string) $item->description) === 1,
            ];
            $capacity = $this->capacity($item);
            $details = $this->text((string) $item->description, 140);
            $capacityText = $capacity !== null ? ' | capacity: up to '.$capacity : ($passengers !== null ? ' | capacity: not stated' : '');
            $budgetText = match (true) {
                $budget === null => '',
                !$comparable => ' | budget: per-person budget, price basis not confirmed',
                $price === null => ' | budget: price not stated',
                $price <= $budget => ' | budget: within your budget',
                !empty($excluded['budget_strict']) => ' | budget: above your stated maximum by {{catalog_budget_gap:'.$ref.'}}',
                default => ' | budget: above your budget by {{catalog_budget_gap:'.$ref.'}}',
            };
            $lines[] = $ref.' | '.$this->text($item->name, 80)
                .' | '.$this->text((string) $item->product_type ?: '', 40)
                .' | '.ucfirst((string) $this->eligibility->matchedLocation($item, $locations))
                .$capacityText
                .$budgetText
                .($price !== null ? ' | price: {{catalog_price:'.$ref.'}}' : '')
                .($details !== '' ? ' | details: '.$details : '');
        }

        return ['map' => $map, 'lines' => $lines, 'meta' => [
            'mode' => $mode,
            'service_family' => $state['service_family'] ?? null,
            'crm_product_ids' => $resolved->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
            'locations' => $locations,
            'excluded' => $excluded,
            'refs' => $refs,
            'lowest' => $lowest,
        ]];
    }

    /** "Which one is cheapest?", "sabse sasta", "सबसे सस्ती". */
    public static function meansCheapest(string $text): bool
    {
        return preg_match('/\b(?:cheapest|lowest[ -](?:price|priced|cost|rate)|least expensive|most affordable|sab\s?se\s+(?:sasta|sasti|saste|kam))\b|सबसे\s+(?:सस्त|कम)/iu', $text) === 1;
    }

    /**
     * Service discovery for an unresolved selection: active CRM products of
     * the customer's service family (products.ai_service_family when set,
     * otherwise the product name; ai_discoverable = false excludes).
     */
    public function discoveredProducts(Collection $products, array $state, ?string $customerText = null): Collection
    {
        $router = app(WhatsAppDeterministicRouterService::class);
        $family = trim((string) ($state['service_family'] ?? ''));

        if ($family === '' && trim((string) $customerText) !== '') {
            $family = (string) $router->serviceFamilyOf((string) $customerText);
        }

        if ($family === '') {
            return collect();
        }

        // The reviewed family stored on the product first, then its name.
        $families = app(\App\Services\WhatsApp\ProductServiceFamilyService::class);

        return $products
            ->filter(fn ($product) => $families->familyOf($product) === $family)
            ->values();
    }

    /**
     * Catalog cities (from verified `city:` notes of items mapped to these
     * CRM products) that the customer's own message names.
     *
     * @return string[]
     */
    public function mentionedLocations(Collection $products, string $text): array
    {
        // Hindi city names (अहमदाबाद) match the Latin city notes (ahmedabad).
        $text = mb_strtolower(\App\Services\WhatsApp\WhatsAppHindiTerms::withLatin($text, true));
        $productIds = $products->pluck('id')->map(fn ($id) => (string) $id)->filter()->values()->all();

        if (trim($text) === '' || $productIds === []) {
            return [];
        }

        $cities = MetaCatalogProduct::query()
            ->whereIn('product_id', $productIds)
            ->where('mapping_status', MetaCatalogProduct::MAPPING_MAPPED)
            ->pluck('mapping_notes')
            ->flatMap(fn ($notes) => (array) $notes)
            ->filter(fn ($note) => is_string($note) && str_starts_with($note, 'city:'))
            ->map(fn ($note) => mb_strtolower(trim(substr($note, 5))))
            ->filter()
            ->unique();

        return $cities
            ->filter(fn ($city) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($city, '/').'(?![\p{L}\p{N}])/u', $text) === 1)
            ->values()
            ->all();
    }

    /** Most alternatives offered when nothing fits the stated budget. */
    public const MAX_BUDGET_ALTERNATIVES = 3;

    /**
     * A budget stated as a hard ceiling ("max 10k", "not more than",
     * "10k tak hi", "से ज़्यादा नहीं"). "Around", "under", "within", "up to"
     * and a bare amount are flexible.
     */
    private const STRICT_BUDGET_PATTERN = '/\b(?:max(?:imum)?|not\s+more\s+than|no\s+more\s+than|at\s+most|strict(?:ly)?|hard\s+limit|cannot\s+exceed|can\'?t\s+exceed|can\'?t\s+go\s+(?:above|beyond|over)|not\s+above|not\s+beyond)\b|\btak\s+hi\b|\bse\s+(?:zyada|jyada|jada|upar)\s+nahi[n]?\b|अधिकतम|से\s*(?:ज़्यादा|ज्यादा|ऊपर)\s*नहीं/iu';

    /** A budget per person ("10k per person", "5000 each", "प्रति व्यक्ति"). */
    private const PER_PERSON_BUDGET_PATTERN = '/\bper\s*(?:person|head|pax|passenger|guest|adult)\b|\beach\b|\bpp\b|\/\s*(?:person|pax|head)\b|\bper\s+bande\b|प्रति\s*व्यक्ति/iu';

    public function budgetIsStrict(array $state): bool
    {
        return preg_match(self::STRICT_BUDGET_PATTERN, $this->budgetWording($state)) === 1;
    }

    public function budgetIsPerPerson(array $state): bool
    {
        return preg_match(self::PER_PERSON_BUDGET_PATTERN, $this->budgetWording($state)) === 1;
    }

    private function budgetWording(array $state): string
    {
        $text = (string) ($state['_budget_text'] ?? '');

        // Only the part of the new message around the amount, so "max" in
        // "max 6 people" does not make a later budget strict.
        if ($text !== '' && preg_match('/[^.!?\n।]*(?:budget|बजट|₹|rs\.?|inr|\d\s*(?:k|thousand|lakhs?|lacs?)\b|\d{3,})[^.!?\n।]*/iu', $text, $m) === 1) {
            $text = $m[0];
        } else {
            $text = '';
        }

        return trim((string) ($state['budget'] ?? '').' '.$text);
    }

    /**
     * Drop items that cannot seat the group; keep only items within budget
     * when at least one is. Unknown capacity or price never excludes.
     *
     * When nothing fits: at most MAX_BUDGET_ALTERNATIVES priced options,
     * closest first, each marked with how far above the budget it is. A
     * strict budget is flagged so no cards are sent before the customer
     * agrees to see options above it. A per-person budget is never compared
     * with catalog prices, whose basis is not known.
     *
     * @return array{0: Collection, 1: array}
     */
    public function fit(Collection $items, array $state): array
    {
        $excluded = ['capacity' => 0, 'budget' => 0];
        $passengers = $this->passengers($state['passengers'] ?? null);

        if ($passengers !== null) {
            $before = $items->count();
            $items = $items->filter(function (MetaCatalogProduct $item) use ($passengers) {
                $capacity = $this->capacity($item);

                return $capacity === null || $capacity >= $passengers;
            })->values();
            $excluded['capacity'] = $before - $items->count();
        }

        $budget = $this->budgetMinor($state['budget'] ?? null);

        if ($budget !== null && $this->budgetIsPerPerson($state)) {
            $excluded['budget_per_person'] = true;
            $budget = null;
        }

        if ($budget !== null) {
            $within = $items->filter(function (MetaCatalogProduct $item) use ($budget) {
                $price = $this->priceMinor($item);

                return $price !== null && $price <= $budget;
            })->values();

            if ($within->isNotEmpty()) {
                $excluded['budget'] = $items->count() - $within->count();
                $items = $within;
            } else {
                // Nothing fits: up to three of the closest priced options.
                // Unknown prices are kept only when no option has a price.
                $priced = $items->filter(fn (MetaCatalogProduct $item) => $this->priceMinor($item) !== null);
                $pool = $priced->isNotEmpty() ? $priced : $items;
                $before = $items->count();
                $items = $pool->sortBy(fn (MetaCatalogProduct $item) => $this->priceMinor($item) ?? PHP_INT_MAX)
                    ->take(self::MAX_BUDGET_ALTERNATIVES)
                    ->values();
                $excluded['budget'] = $before - $items->count();
                $excluded['budget_none_within'] = true;

                if ($this->budgetIsStrict($state)) {
                    $excluded['budget_strict'] = true;
                }
            }
        }

        return [$items, $excluded];
    }

    /**
     * Seating stated in the item's own catalog text ("up to 10 guests",
     * "8 pax", "capacity: 12"). Minimums are ignored; null when not stated.
     */
    public function capacity(MetaCatalogProduct $item): ?int
    {
        $text = mb_strtolower(implode(' ', array_filter([
            (string) $item->name,
            (string) $item->description,
            implode(' ', array_map('strval', array_filter((array) $item->custom_labels, 'is_scalar'))),
        ])));
        $found = [];

        if (preg_match_all('/(?:up\s*to|upto|max(?:imum)?|capacity(?:\s*of)?|accommodates|seats?)\s*:?\s*(\d{1,3})/u', $text, $m)) {
            $found = array_merge($found, $m[1]);
        }

        if (preg_match_all('/(?<!min\s)(?<!minimum\s)(?<![\d.])(\d{1,3})\s*(?:pax|guests?|people|persons?|passengers?|seater)(?![\p{L}])/u', $text, $m)) {
            $found = array_merge($found, $m[1]);
        }

        $found = array_filter(array_map('intval', $found), fn ($n) => $n > 0);

        return $found === [] ? null : max($found);
    }

    /**
     * An explicit group size in the customer's own words ("6 people",
     * "8 log", "4 pax"); null when not stated.
     */
    /**
     * An amount the customer explicitly calls a budget or limit in this
     * message ("budget around 10k", "under ₹20,000", "5000 tak"). A bare
     * number is never read as a budget.
     */
    public function statedBudget(string $text): ?string
    {
        $amount = '((?:₹|rs\.?|inr)?\s*\d[\d,]*(?:\.\d+)?\s*(?:k|thousand|lakhs?|lacs?|l)?)(?![\p{L}\d])';
        $patterns = [
            '/(?:budget|बजट)[^\d₹]{0,20}'.$amount.'/iu',
            '/(?:under|within|below|upto|up\s+to|max(?:imum)?|less\s+than|not\s+more\s+than)\s*'.$amount.'/iu',
            '/'.$amount.'\s*(?:tak|ke\s+andar|se\s+kam|तक)(?![\p{L}])/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m) === 1 && $this->budgetMinor($m[1]) !== null) {
                return trim($m[1]);
            }
        }

        return null;
    }

    public function statedGroupSize(string $text): ?int
    {
        if (preg_match_all('/(?<![\d.])(\d{1,3})\s*(?:people|persons?|pax|guests?|adults?|members|passengers?|log|logon|jan|लोग)(?![\p{L}])/u', mb_strtolower($text), $m) === 0) {
            return null;
        }

        $sizes = array_filter(array_map('intval', $m[1]), fn ($n) => $n > 0);

        return $sizes === [] ? null : max($sizes);
    }

    private function passengers($value): ?int
    {
        if (preg_match('/\d{1,3}/', (string) $value, $m) !== 1) {
            return null;
        }

        return (int) $m[0] > 0 ? (int) $m[0] : null;
    }

    /**
     * The customer's stated budget in paise ("20k", "₹20,000", "1.5 lakh",
     * "15-20k" takes the upper figure). Null when no clear amount.
     */
    public function budgetMinor($value): ?int
    {
        $text = str_replace([',', '₹'], '', mb_strtolower(trim((string) $value)));

        if ($text === '' || preg_match_all('/(\d+(?:\.\d+)?)\s*(k|thousand|lakhs?|lacs?|l)?(?![\p{L}])/u', $text, $m, PREG_SET_ORDER) === 0) {
            return null;
        }

        $amounts = [];

        foreach ($m as $match) {
            $multiplier = match (true) {
                in_array($match[2] ?? '', ['k', 'thousand'], true) => 1000,
                ($match[2] ?? '') !== '' => 100000,
                default => 1,
            };
            $amounts[] = (float) $match[1] * $multiplier;
        }

        $amount = max($amounts);

        // A bare small number ("5") is not a rupee budget.
        return $amount >= 500 ? (int) round($amount * 100) : null;
    }

    private function priceMinor(MetaCatalogProduct $item): ?int
    {
        if (strtoupper((string) $item->currency) !== 'INR') {
            return null;
        }

        $prices = array_filter([$item->price_minor, $item->sale_price_minor], fn ($p) => $p !== null && (int) $p > 0);

        return $prices === [] ? null : (int) min($prices);
    }
    /**
     * CRM products the conversation has deterministically resolved.
     */
    public function resolvedProducts(Collection $products, array $state): Collection
    {
        $productId = trim((string) ($state['product_id'] ?? ''));

        if ($productId !== '') {
            return $products->filter(fn ($product) => (string) $product->id === $productId)->values();
        }

        $websiteProductId = (int) ($state['website_service_product_id'] ?? 0);

        if ($websiteProductId > 0) {
            $productIds = MetaCatalogProduct::query()
                ->where('website_service_product_id', $websiteProductId)
                ->whereNotNull('product_id')
                ->pluck('product_id')
                ->map(fn ($id) => (string) $id)
                ->unique()
                ->all();

            return $products->filter(fn ($product) => in_array((string) $product->id, $productIds, true))->values();
        }

        $name = mb_strtolower(trim((string) ($state['product_name'] ?? '')));

        if ($name === '') {
            return collect();
        }

        $matches = $products->filter(fn ($product) => mb_strtolower(trim((string) $product->product)) === $name)->values();

        // A name shared by several CRM products is ambiguous: offer nothing.
        return $matches->count() === 1 ? $matches : collect();
    }

    private function text(?string $value, int $max): string
    {
        $value = trim(preg_replace('/[\r\n|]+/u', ' ', (string) $value) ?? '');

        return mb_substr($value, 0, $max);
    }
}
