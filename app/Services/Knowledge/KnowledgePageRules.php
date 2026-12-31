<?php

namespace App\Services\Knowledge;

use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Owner-approved rules that link a website page to a CRM product by its
 * address, so a new city or yacht page needs no manual mapping.
 *
 * Two kinds of service:
 * - Page services (ai_knowledge.page_rules.services): one CRM product with
 *   many city pages. Air ambulance, aircraft charter and helicopter charter
 *   are nationwide (Pan India). Facts stay with the city of their page.
 * - Location services (yachts, joyrides, routes): the approved folder rules of
 *   meta_catalog.url_folder_map, else the one product whose service and
 *   approved places both match the address.
 *
 * Exact words of the address decide; similar names never do. An address that
 * names another service or place than its folder is a conflict, and one that
 * fits several products is ambiguous: both stay unpublished.
 */
class KnowledgePageRules
{
    public const NOTE = 'approved_page_rule';

    private const PLACE_NOTE = 'page_place:';

    private const ROUTE_NOTE = 'page_route:';

    /** Services an address, a label or a customer message can name. */
    private const SERVICES = [
        'ground_ambulance' => '/\b(?:ground|road) ambulances?\b|\bambulances? by road\b/u',
        'train_ambulance' => '/\b(?:train|rail|railway) ambulances?\b|\bambulances? (?:by|in|on) (?:a )?(?:train|rail)\b/u',
        'commercial_plane_ambulance' => '/\bcommercial\b.*\b(?:ambulances?|medical|patients?|stretcher)\b|\b(?:ambulances?|medical|patients?|stretcher)\b.*\bcommercial\b|\bmedical air transport\b/u',
        'air_ambulance' => '/\bair ambulances?\b|\bmedical (?:flight|evacuation|charter)\b|\bmedevac\b/u',
        'helicopter_charter' => '/\b(?:helicopters?|heli|choppers?)\b.*\b(?:charters?|chartered|rent|rental|hire)\b|\b(?:charters?|chartered|rent|hire)\b.*\b(?:helicopters?|choppers?)\b/u',
        'aircraft_charter' => '/\b(?:privat|private)? ?jets?\b(?! ?ski)|\bair charters?\b|\bprivate aircraft\b|\b(?:planes?|aircraft|aeroplanes?|airplanes?|flights?)\b.*\b(?:charters?|chartered|rent|rental|hire)\b|\b(?:charters?|chartered|rent|hire)\b.*\b(?:planes?|aircraft|aeroplanes?|airplanes?|flights?)\b/u',
        'helicopter_joyride' => '/\b(?:helicopters?|heli|choppers?)\b.*\b(?:joy ?rides?|rides?|tours?|sightseeing)\b/u',
        'plane_joyride' => '/\b(?:planes?|aeroplanes?|airplanes?|flights?)\b.*\b(?:joy ?rides?|rides?|tours?|sightseeing)\b|\bsightseeing planes?\b/u',
        'speed_boat' => '/\bspeed ?boats?\b/u',
        'yacht' => '/\b(?:yachts?|catamarans?)\b/u',
        'hot_air_balloon' => '/\bballoons?\b|\bhot ?air ?balloon/u',
        'do_dham' => '/\b(?:do|two) ?dham\b/u',
        'char_dham' => '/\bchar ?dham\b/u',
        'vaishno_devi' => '/\bvaishno ?devi\b/u',
        'flower_shower' => '/\bflower (?:shower|drop)/u',
    ];

    /** The more specific service of a text that matches both. */
    private const INCLUDES = [
        'commercial_plane_ambulance' => ['air_ambulance'],
        'air_ambulance' => ['aircraft_charter'],
    ];

    /** Services that need no place: the destination is the service. */
    private const DESTINATIONS = ['do_dham', 'char_dham', 'vaishno_devi'];

    private const FAMILIES = [
        'air_ambulance' => 'air_ambulance',
        'private_aircraft_charter' => 'aircraft_charter',
        'private_helicopter_charter' => 'helicopter_charter',
        'ground_ambulance' => 'ground_ambulance',
        'train_ambulance' => 'train_ambulance',
    ];

    /** Address words that are never a place. */
    private const NOT_PLACES = [
        'air', 'ambulance', 'ambulances', 'commercial', 'plane', 'planes', 'aircraft', 'airplane', 'flight', 'flights', 'private', 'privat', 'jet', 'jets',
        'privatejet', 'privatjet', 'charter', 'charters', 'chartered', 'helicopter', 'helicopters', 'chopper', 'heli', 'train', 'rail', 'railway', 'ground', 'road',
        'medical', 'transport', 'service', 'services', 'price', 'prices', 'cost', 'rate', 'rates', 'fare', 'ticket', 'rent', 'rental', 'hire', 'book', 'booking', 'online',
        'in', 'at', 'on', 'by', 'for', 'of', 'the', 'a', 'and', 'with', 'from', 'to', 'near', 'me', 'my', 'best', 'top', 'cheap', 'low', 'emergency', 'icu', '24x7', '247',
        'india', 'indian', 'pan', 'all', 'over', 'business', 'corporate', 'wedding', 'guide', 'faq', 'about', 'contact', 'enquiry', 'details', 'same', 'day',
        'multi', 'engine', 'single', 'twin', 'luxury', 'ride', 'rides', 'joyride', 'tour',
    ];

    /** Place names that are also common Hindi words: only with an English preposition. */
    private const WORD_LIKE_PLACES = ['gaya'];

    /**
     * The approved product of one page.
     *
     * @return array|null null = no rule; else product_id, page_service, cities,
     *                    or mapping_status (ambiguous|conflict) with a note
     */
    public function forPage(string $canonicalUrl, array $item = []): ?array
    {
        [$folder, $slug, $text] = $this->address($canonicalUrl);

        if ($slug === null) {
            return null;
        }

        $products = Product::query()->where('status', 1)->get();
        $rule = $this->folderRule($folder, $slug);
        $found = null;

        if ($rule !== null) {
            $named = $products->filter(fn ($product) => $product->product === $rule['product'])->values();

            if ($named->count() !== 1) {
                return $this->unresolved('ambiguous', $named->isEmpty() ? 'approved_rule_product_missing' : 'approved_rule_product_duplicated');
            }

            $found = ['product' => $named[0], 'cities' => $rule['cities']];
            $mismatch = $this->addressMismatch($named[0], $rule, $text, $slug);

            // "chardham-…/do-dham-yatra": the page's own name may still prove
            // another product; if not, the folder and the page disagree.
            if ($mismatch !== null) {
                $found = $this->byAddress($products, $text, $slug);

                if (!isset($found['product'])) {
                    return $this->unresolved('conflict', $mismatch);
                }
            }
        }

        $found = $found ?? $this->byAddress($products, $text, $slug);

        if ($found === null || isset($found['mapping_status'])) {
            return $found;
        }

        if ($this->labelContradicts($item, $found['product'])) {
            return $this->unresolved('conflict', 'page_rule_service_conflict');
        }

        return [
            'product_id' => (string) $found['product']->id,
            'cities' => $found['cities'],
            'nearby' => array_values((array) data_get(config('ai_knowledge.page_rules.nearby_places'), $found['product']->product, [])),
        ];
    }

    /** Products with one page per city (nationwide or not), by CRM product ID. */
    public function pageServiceProducts(Collection $products): Collection
    {
        $names = collect((array) config('ai_knowledge.page_rules.services', []))->pluck('product')->all();

        return $products->filter(fn ($product) => in_array($product->product, $names, true))
            ->keyBy(fn ($product) => (string) $product->id);
    }

    public function isPageServiceProduct(?Product $product): bool
    {
        return $product !== null && $this->pageServiceProducts(collect([$product]))->isNotEmpty();
    }

    public function isNationwide(Product $product): bool
    {
        return collect((array) config('ai_knowledge.page_rules.services', []))
            ->contains(fn ($service) => $service['product'] === $product->product && ($service['nationwide'] ?? false));
    }

    /**
     * The page-service products a customer message asks for, else the one the
     * conversation is already about. Empty = another service or none.
     */
    public function requested(Collection $products, string $message, array $state, bool $namesOtherService): Collection
    {
        $services = (array) config('ai_knowledge.page_rules.services', []);
        $asked = $this->servicesIn($message);

        if ($asked === [] && !$namesOtherService) {
            $current = trim((string) ($state['product_id'] ?? ''));

            if ($current !== '') {
                return $this->pageServiceProducts($products)->only([$current])->values();
            }

            $asked = array_filter([self::FAMILIES[$state['service_family'] ?? ''] ?? null]);
        }

        if ($asked === [] || array_diff($asked, array_keys($services)) !== []) {
            return collect();
        }

        $names = array_map(fn ($service) => $services[$service]['product'], $asked);

        return $products->filter(fn ($product) => in_array($product->product, $names, true))->values();
    }

    /** @return string[] */
    public function servicesIn(string $text): array
    {
        $text = KnowledgeProductResolver::place(str_replace(['-', '_', '/'], ' ', $text));
        $found = array_keys(array_filter(self::SERVICES, fn ($pattern) => preg_match($pattern, $text) === 1));

        foreach (self::INCLUDES as $specific => $general) {
            in_array($specific, $found, true) && $found = array_diff($found, $general);
        }

        return array_values($found);
    }

    /** Approved places of location products, by CRM product ID. */
    public function approvedPlaces(Collection $products): array
    {
        $places = [];

        foreach ($this->locationRules() as $rule) {
            foreach ($products->where('product', $rule['product']) as $product) {
                $places[(string) $product->id] = array_merge($places[(string) $product->id] ?? [], $rule['cities']);
            }
        }

        return $places;
    }

    /**
     * The places a page-service page is about: ["adampur"], ["mumbai", "delhi"]
     * for a from-to page, [] for a page about the whole service.
     *
     * @return array{places: array<int, string>, route: bool}
     */
    public function pagePlaces(string $canonicalUrl): array
    {
        [, , $text] = $this->address($canonicalUrl);
        $route = preg_match('/\bfrom (.+?) to (.+)$/u', $text, $match) === 1;
        $parts = $route ? [$match[1], $match[2]] : [preg_match('/^.*\bin (.+)$/u', $text, $match) === 1 ? $match[1] : $text];
        $places = [];

        foreach ($parts as $part) {
            $words = array_filter(explode(' ', $part), fn ($word) => !in_array($word, self::NOT_PLACES, true) && !preg_match('/\d/', $word));
            count($words) <= 3 && $places[] = implode(' ', $words);
        }

        $places = array_values(array_unique(array_filter($places)));

        return ['places' => $places, 'route' => $route && count($places) === 2];
    }

    /** @return string[] mapping notes that keep a page-service fact with the places of its page */
    public static function placeNotes(array $places, bool $route): array
    {
        return $route ? [self::ROUTE_NOTE.implode('|', $places)] : array_map(fn ($place) => self::PLACE_NOTE.$place, $places);
    }

    /** @return string[] every place a page-service fact is about */
    public static function placesOf(array $notes, ?string $city): array
    {
        $places = [];

        foreach (array_filter($notes, 'is_string') as $note) {
            foreach ([self::PLACE_NOTE, self::ROUTE_NOTE, 'city:'] as $prefix) {
                str_starts_with($note, $prefix) && $places = array_merge($places, explode('|', substr($note, strlen($prefix))));
            }
        }

        return self::withoutCountry(array_map(fn ($place) => KnowledgeProductResolver::place($place), $places ?: [$city]));
    }

    /** "India" as a city means the whole service area, not a place. */
    public static function withoutCountry(array $places): array
    {
        return array_values(array_unique(array_diff(array_filter($places), ['india', 'pan india', 'all india', 'across india', 'all over india'])));
    }

    /**
     * Whether a page-service fact may be shown to a customer in these places.
     * A fact about a city needs that city; a from-to fact needs both ends; a
     * fact of the whole service is always relevant.
     */
    public static function relevantTo(array $notes, ?string $city, array $customerPlaces): bool
    {
        $places = self::placesOf($notes, $city);
        $has = fn ($place) => collect($customerPlaces)->contains(fn ($own) => KnowledgeProductResolver::samePlace($own, $place));
        $route = collect($notes)->contains(fn ($note) => is_string($note) && str_starts_with($note, self::ROUTE_NOTE));

        return $places === [] || ($route ? collect($places)->every($has) : collect($places)->contains($has));
    }

    /** @return string[] the known places a customer message names */
    public static function placesIn(string $message, array $known): array
    {
        $message = KnowledgeProductResolver::place($message);

        return array_values(array_filter(array_unique($known), function ($place) use ($message) {
            $word = '(?<![\p{L}\p{N}])'.preg_quote($place, '/').'(?![\p{L}\p{N}])';

            return preg_match(in_array($place, self::WORD_LIKE_PLACES, true)
                ? '/(?:from|to|in|at|near) '.$word.'|'.$word.' (?:to|airport)/u'
                : '/'.$word.'/u', $message) === 1;
        }));
    }

    /** @return array{0: ?string, 1: ?string, 2: string} folder, page name, page name as words */
    private function address(string $canonicalUrl): array
    {
        $segments = array_values(array_filter(explode('/', (string) parse_url($canonicalUrl, PHP_URL_PATH))));
        $rules = (array) config('ai_knowledge.page_rules', []);

        if (
            parse_url($canonicalUrl, PHP_URL_HOST) !== ($rules['host'] ?? null)
            || $segments === [] || count($segments) > 2
            || in_array($segments[0], (array) ($rules['excluded_folders'] ?? []), true)
        ) {
            return [null, null, ''];
        }

        $name = fn ($segment) => strtolower(preg_replace('/\.php$/i', '', $segment) ?? '');
        $slug = $name(end($segments));

        // Copies and form handlers left on the website are nobody's product page.
        if (preg_match('/(?:^|-)(?:backup|copy|old|test|draft|submit|enquiry)(?:-|$)/', $slug) === 1) {
            return [null, null, ''];
        }

        return [$name($segments[0]), $slug, KnowledgeProductResolver::place(str_replace(['-', '_'], ' ', $slug))];
    }

    /** @return array{product: string, cities: string[]}|null */
    private function folderRule(string $folder, string $slug): ?array
    {
        $service = config('ai_knowledge.page_rules.service_folders.'.$folder);
        $rule = $service !== null
            ? config('ai_knowledge.page_rules.services.'.$service)
            : (config('meta_catalog.retailer_overrides.'.$slug)
                ?: config('ai_knowledge.page_rules.location_folders.'.$folder)
                ?: config('meta_catalog.url_folder_map.'.$folder));

        return is_array($rule) && ($rule['product'] ?? '') !== ''
            ? ['product' => $rule['product'], 'cities' => $this->places($rule['cities'] ?? [])]
            : null;
    }

    /** @return array<int, array{product: string, cities: string[], folder: string}> */
    private function locationRules(): array
    {
        $rules = (array) config('meta_catalog.url_folder_map', [])
            + (array) config('ai_knowledge.page_rules.location_folders', [])
            + (array) config('meta_catalog.retailer_overrides', []);

        return collect($rules)->map(fn ($rule, $folder) => [
            'product' => (string) ($rule['product'] ?? ''), 'cities' => $this->places($rule['cities'] ?? []), 'folder' => (string) $folder,
        ])->values()->all();
    }

    private function places($cities): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($city) => KnowledgeProductResolver::place($city), (array) $cities))));
    }

    /** Why a page name does not belong to the product of its folder; null = it does. */
    private function addressMismatch(Product $product, array $rule, string $text, string $slug): ?string
    {
        $named = $this->servicesIn($text);
        $own = $this->productServices($product);

        if ($named !== [] && $own !== [] && array_intersect($named, $own) === []) {
            return 'page_rule_service_conflict';
        }

        if ($own === [] && $this->otherVehicle($text, $product->product.' '.$this->foldersOf($product))) {
            return 'page_rule_service_conflict';
        }

        // "motor-yacht-goa/yacht-in-dubai": only for products with fixed places.
        // One letter may differ ("mumnai"): the folder already names the place.
        if ($rule['cities'] === [] || preg_match('/^.*\bin ([\p{L} ]+)$/u', $text, $match) !== 1) {
            return null;
        }

        $place = trim(implode(' ', array_filter(explode(' ', $match[1]), fn ($word) => !in_array($word, self::NOT_PLACES, true))));

        return $place === '' || collect($rule['cities'])->contains(fn ($city) => KnowledgeProductResolver::samePlace($city, $place)
            || (strlen($city) >= 5 && levenshtein($city, $place) <= 1)) ? null : 'page_rule_location_conflict';
    }

    /**
     * An address without a usable folder rule: exactly one page service, else
     * the one location product whose service and approved places all match.
     */
    private function byAddress(Collection $products, string $text, string $slug): ?array
    {
        $named = $this->servicesIn($text);
        $services = (array) config('ai_knowledge.page_rules.services', []);

        if (count($named) === 1 && isset($services[$named[0]])) {
            $matches = $products->where('product', $services[$named[0]]['product'])->values();

            return $matches->count() === 1 ? ['product' => $matches[0], 'cities' => []] : null;
        }

        if (count($named) > 1 || array_intersect($named, array_keys($services)) !== []) {
            return null;
        }

        $approved = $this->approvedPlaces($products);
        $known = collect($approved)->flatten()->merge($products->flatMap(fn ($product) => $this->nameWords($product)))->unique()->all();
        $places = self::placesIn($text, $known);
        $matches = $products->filter(function ($product) use ($named, $approved, $places, $text) {
            $own = $this->productServices($product);
            $cities = $approved[(string) $product->id] ?? [];

            if ($named !== [] && array_intersect($named, self::DESTINATIONS) !== []) {
                return array_intersect($named, $own) !== [];
            }

            $covers = $places !== [] && collect($places)->every(fn ($place) => in_array($place, array_merge($cities, $this->nameWords($product)), true));

            // A route product has no service word of its own ("Mumbai Shirdi Mumbai").
            return $covers && ($own !== []
                ? array_intersect($named, $own) !== []
                : count($places) >= 2 && count($cities) >= 2 && !$this->otherVehicle($text, $product->product.' '.$this->foldersOf($product)));
        })->values();

        if ($matches->count() > 1) {
            return $this->unresolved('ambiguous', 'several_products_match_page_address');
        }

        return $matches->isEmpty() ? null : ['product' => $matches[0], 'cities' => $approved[(string) $matches[0]->id] ?? []];
    }

    /** The page text's own label names another service ("Speed boat" on a yacht page). */
    private function labelContradicts(array $item, Product $product): bool
    {
        $label = data_get($item, 'metadata.service_name') ?: data_get($item, 'metadata.product_name');

        if (!is_string($label) || trim($label) === '') {
            return false;
        }

        $named = $this->servicesIn($label);
        $own = $this->productServices($product);

        // "Private plane ride" is used for charters and joyrides alike.
        if (preg_match('/\bprivate\b/iu', $label) === 1 && preg_match('/\b(?:joy ?ride|tour|sightseeing)/iu', $label) !== 1) {
            $named = array_diff($named, ['plane_joyride', 'helicopter_joyride']);
        }

        return $named !== [] && $own !== []
            ? array_intersect($named, $own) === []
            : $own === [] && $this->otherVehicle($label, $product->product.' '.$this->foldersOf($product));
    }

    private function productServices(Product $product): array
    {
        $byConfig = array_keys(array_filter((array) config('ai_knowledge.page_rules.services', []), fn ($service) => $service['product'] === $product->product));

        return $byConfig ?: $this->servicesIn((string) $product->product);
    }

    private function foldersOf(Product $product): string
    {
        return collect($this->locationRules())->where('product', $product->product)->pluck('folder')->map(fn ($folder) => str_replace('-', ' ', $folder))->implode(' ');
    }

    /** Helicopter against plane, for routes whose name says neither. */
    private function otherVehicle(string $text, string $offered): bool
    {
        $of = fn ($value) => array_keys(array_filter([
            'ambulance' => preg_match('/\bambulance/iu', $value) === 1,
            'helicopter' => preg_match('/\b(?:heli|chopper)/iu', $value) === 1,
            'plane' => preg_match('/\b(?:plane|airplane|aeroplane|aircraft|jet|flight)/iu', $value) === 1,
            'water' => preg_match('/\b(?:yacht|boat|catamaran)/iu', $value) === 1,
        ]));
        $left = $of($text);
        $right = $of($offered);

        return $left !== [] && $right !== [] && array_intersect($left, $right) === [];
    }

    /** Words of a product name that may be its place ("Plane Ride in Aligarh"). */
    private function nameWords(Product $product): array
    {
        $words = preg_split('/[^\p{L}]+/u', KnowledgeProductResolver::place((string) $product->product), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn ($word) => mb_strlen($word) >= 4
            && !in_array($word, array_merge(self::NOT_PLACES, KnowledgePageMappingService::GENERIC_WORDS), true)));
    }

    private function unresolved(string $status, string $note): array
    {
        return ['mapping_status' => $status, 'notes' => [$note]];
    }
}
