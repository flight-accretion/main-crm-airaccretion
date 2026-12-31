<?php

namespace App\Services\Knowledge;

use App\Models\AiKnowledgeItem;
use App\Models\MetaCatalogProduct;
use App\Models\Product;
use App\Services\WhatsApp\ProductServiceFamilyService;
use App\Services\WhatsApp\WhatsAppHindiTerms;
use App\Services\WhatsAppDeterministicRouterService;
use Illuminate\Support\Facades\Schema;

/**
 * Deterministic mapping of an n8n knowledge item to CRM/website identifiers.
 *
 * Order: identifiers supplied by n8n (verified against the website index),
 * then the exact canonical page URL. Service and product names and the city
 * are never used to decide a mapping (they are ambiguous); ambiguous and
 * conflicting candidates are reported, never resolved by guessing.
 *
 * When the website index has nothing for the page, the exact canonical URL of
 * a Meta Catalog item that is already mapped to one active CRM product links
 * the page to that product (CRM products need no website_service_type_id).
 * A page mapping a reviewer confirmed (KnowledgePageMappingService) does the
 * same. Service and city are used only to reject such a link.
 *
 * Only when none of these knows the page, an owner-approved address rule
 * (KnowledgePageRules) decides, unless a reviewer withdrew that page's mapping.
 *
 * Scope levels: company (global), service (website service type), location
 * (service type in one website location), product (one website service product).
 */
class KnowledgeProductResolver
{
    /** Mapping note of every link that did not come from the website index. */
    public const NOTE_CATALOG_URL = 'meta_catalog_url';

    public const NOTE_SOURCE_PAGE = 'reviewed_page_mapping';

    /** Services that can never describe the same product; other families are not compared. */
    private const SERVICE_GROUPS = [
        'yacht' => 'yacht',
        'speed_boat' => 'speed_boat',
        'hot_air_balloon' => 'balloon',
        'air_ambulance' => 'ambulance',
        'helicopter_joyride' => 'helicopter',
        'private_helicopter_charter' => 'helicopter',
        'plane_joyride' => 'plane',
        'private_aircraft_charter' => 'plane',
    ];

    /** One spelling per place; the website, the staging documents and customers use both. */
    private const PLACE_NAMES = [
        'bengaluru' => 'bangalore', 'allahabad' => 'prayagraj', 'cochin' => 'kochi', 'calicut' => 'kozhikode', 'bhatinda' => 'bathinda',
        'nasik' => 'nashik', 'mysore' => 'mysuru', 'trivandrum' => 'thiruvananthapuram', 'mangaluru' => 'mangalore', 'hubballi' => 'hubli',
        'trichy' => 'tiruchirappalli', 'thoothukudi' => 'tuticorin', 'pondicherry' => 'puducherry', 'vizag' => 'visakhapatnam', 'baroda' => 'vadodara',
        'belgaum' => 'belagavi', 'gulbarga' => 'kalaburagi', 'kalaburgi' => 'kalaburagi', 'kadapa' => 'cuddapah', 'ayodhya' => 'faizabad',
        'bombay' => 'mumbai', 'calcutta' => 'kolkata', 'madras' => 'chennai', 'gurgaon' => 'gurugram', 'banaras' => 'varanasi', 'benares' => 'varanasi',
        'simla' => 'shimla', 'guwhati' => 'guwahati',
    ];

    private WebsiteCatalogIndex $index;

    private KnowledgePageRules $rules;

    /** @var array<string, array<int, MetaCatalogProduct>>|null catalog items by canonical URL */
    private ?array $catalogByUrl = null;

    public function __construct(WebsiteCatalogIndex $index, KnowledgePageRules $rules)
    {
        $this->index = $index;
        $this->rules = $rules;
    }

    /**
     * @return array{mapping_status: string, scope_level: ?string, product_id: ?string, website_service_type_id: ?int, website_location_id: ?int, website_service_product_id: ?int, website_product_slug: ?string, notes: array<int, string>}
     */
    public function resolve(array $item, string $documentUrl): array
    {
        $unresolved = [
            'mapping_status' => AiKnowledgeItem::MAPPING_UNMAPPED,
            'scope_level' => null,
            'product_id' => null,
            'website_service_type_id' => null,
            'website_location_id' => null,
            'website_service_product_id' => null,
            'website_product_slug' => null,
            'notes' => [],
        ];

        if (($item['knowledge_type'] ?? null) === 'company') {
            return array_merge($unresolved, ['mapping_status' => AiKnowledgeItem::MAPPING_GLOBAL, 'scope_level' => 'company']);
        }

        $explicit = $this->explicitCandidates($item);
        $byUrl = $this->index->byUrl($item['source_url'] ?? $documentUrl);

        if ($byUrl === [] && ($item['source_url'] ?? null) !== null && WebsiteUrl::canonical($item['source_url']) !== WebsiteUrl::canonical($documentUrl)) {
            $byUrl = $this->index->byUrl($documentUrl);
        }

        if ($byUrl === [] && ($explicit === null || $explicit === [])) {
            $linked = $this->linkedProduct($item, $documentUrl);

            if ($linked !== null) {
                return array_merge($unresolved, $linked);
            }
        }

        if ($explicit !== null) {
            if ($explicit === []) {
                return array_merge($unresolved, ['notes' => ['identifier_not_verified']]);
            }

            $candidates = $explicit;

            if ($byUrl !== [] && !$this->sameEntity($explicit, $byUrl)) {
                return array_merge($unresolved, ['mapping_status' => AiKnowledgeItem::MAPPING_CONFLICT, 'notes' => ['identifier_url_conflict']]);
            }
        } else {
            $candidates = $byUrl;
        }

        if ($candidates === []) {
            return array_merge($unresolved, ['notes' => ['no_verified_identifier_or_url_match']]);
        }

        $distinct = $this->distinctEntities($candidates);

        if (count($distinct) !== 1) {
            return array_merge($unresolved, ['mapping_status' => AiKnowledgeItem::MAPPING_AMBIGUOUS, 'notes' => ['multiple_catalog_entries_for_url']]);
        }

        $entry = $distinct[0];

        // One website service type mapped to several CRM products: the service
        // scope is verified but the CRM product is ambiguous.
        $productId = count($entry['product_ids']) === 1 ? $entry['product_ids'][0] : null;
        $notes = $productId === null ? ['multiple_crm_products_for_service_type'] : [];

        return [
            'mapping_status' => $productId === null ? AiKnowledgeItem::MAPPING_AMBIGUOUS : AiKnowledgeItem::MAPPING_MAPPED,
            'scope_level' => $entry['level'] === 'product' ? 'product' : 'location',
            'product_id' => $productId,
            'website_service_type_id' => $entry['website_service_type_id'],
            'website_location_id' => $entry['website_location_id'],
            'website_service_product_id' => $entry['website_service_product_id'],
            'website_product_slug' => $entry['level'] === 'product' ? $entry['slug'] : null,
            'notes' => $notes,
        ];
    }

    /** Whether a mapping came from the page itself: catalog URL, reviewed page or approved rule. */
    public static function isLinkedByPage(array $mapping): bool
    {
        return array_intersect([self::NOTE_CATALOG_URL, self::NOTE_SOURCE_PAGE, KnowledgePageRules::NOTE], (array) ($mapping['notes'] ?? [])) !== [];
    }

    /**
     * The CRM product verified for this exact page outside the website index.
     *
     * @return array|null null = no relation known for this page
     */
    private function linkedProduct(array $item, string $documentUrl): ?array
    {
        $url = WebsiteUrl::canonical($item['source_url'] ?? null) ?? WebsiteUrl::canonical($documentUrl);

        if ($url === null) {
            return null;
        }

        $conflict = fn (string $note) => ['mapping_status' => AiKnowledgeItem::MAPPING_CONFLICT, 'notes' => [$note]];
        $ambiguous = fn (string $note) => ['mapping_status' => AiKnowledgeItem::MAPPING_AMBIGUOUS, 'notes' => [$note]];
        $rows = collect($this->catalogRows($url));

        if ($rows->contains('mapping_status', MetaCatalogProduct::MAPPING_CONFLICT)) {
            return $conflict('catalog_mapping_conflict');
        }

        if ($rows->contains('mapping_status', MetaCatalogProduct::MAPPING_AMBIGUOUS)) {
            return $ambiguous('catalog_mapping_ambiguous');
        }

        $mapped = $rows->filter(fn ($row) => $row->mapping_status === MetaCatalogProduct::MAPPING_MAPPED && $row->product_id !== null);
        $productIds = $mapped->map(fn ($row) => (string) $row->product_id)->unique()->values();
        $cities = $mapped->flatMap(fn ($row) => self::notedPlaces((array) $row->mapping_notes));
        $notes = $productIds->isEmpty() ? [] : [self::NOTE_CATALOG_URL];
        $page = $this->confirmedPage($url);

        if ($page !== null) {
            if ($productIds->isNotEmpty() && $productIds->all() !== [$page['product_id']]) {
                return $conflict('reviewed_page_and_catalog_disagree');
            }

            $productIds = collect([$page['product_id']]);
            $cities = $cities->merge($page['cities']);
            $notes[] = self::NOTE_SOURCE_PAGE;
        }

        $nearby = [];

        if ($productIds->isEmpty()) {
            $rule = $this->pageMappingWithdrawn($url) ? null : $this->rules->forPage($url, $item);

            if ($rule === null || isset($rule['mapping_status'])) {
                return $rule;
            }

            $productIds = collect([$rule['product_id']]);
            $cities = collect($rule['cities']);
            $nearby = $rule['nearby'];
            $notes[] = KnowledgePageRules::NOTE;
        }

        if ($productIds->count() !== 1) {
            return $ambiguous('multiple_crm_products_for_catalog_url');
        }

        $product = Product::query()->whereKey($productIds[0])->where('status', 1)->first();

        if ($product === null) {
            return ['notes' => ['catalog_crm_product_inactive_or_missing']];
        }

        // Identifiers n8n supplied must agree; one the CRM cannot verify is not accepted.
        if (($item['product_id'] ?? null) !== null && strcasecmp((string) $item['product_id'], (string) $product->id) !== 0) {
            return $conflict('identifier_catalog_conflict');
        }

        $websiteIds = [];

        foreach (['website_service_type_id', 'website_location_id', 'website_service_product_id'] as $field) {
            $known = $mapped->pluck($field)->filter()->unique()->values();
            $websiteIds[$field] = $known->count() === 1 ? (int) $known[0] : null;

            if (($item[$field] ?? null) !== null && $websiteIds[$field] !== (int) $item[$field]) {
                return null;
            }
        }

        $cities = $cities->map(fn ($city) => self::place($city))->filter()->unique()->values();
        $itemCity = self::place($item['city'] ?? null);

        // A service with one page per city: the page's own city keeps the fact in
        // place. It never decides whether the service is offered elsewhere.
        if ($this->rules->isPageServiceProduct($product)) {
            $page = $this->rules->pagePlaces($url);
            $cities = collect(KnowledgePageRules::withoutCountry($cities->all()));
            $places = $cities->merge($page['places'])->unique()->values();
            $placeNotes = KnowledgePageRules::placeNotes($page['places'], $page['route']);
            // The address is verified; the city label was read from the page text.
            $foreignCity = $itemCity !== '' && $places->isNotEmpty() && !$places->contains(fn ($place) => self::samePlace($place, $itemCity));
            $pageCity = $places->count() === 1 ? mb_convert_case($places[0], MB_CASE_TITLE, 'UTF-8') : null;

            return $this->differentService($item, $product) ? $conflict('catalog_service_conflict') : array_merge($websiteIds, [
                'mapping_status' => AiKnowledgeItem::MAPPING_MAPPED,
                'scope_level' => 'product',
                'product_id' => (string) $product->id,
                'website_product_slug' => null,
                'city' => $pageCity,
                'replaces_city' => $foreignCity,
                'notes' => array_merge($notes, $placeNotes, $cities->map(fn ($city) => 'city:'.$city)->all()),
            ]);
        }

        if ($itemCity !== '' && $cities->isNotEmpty() && !$cities->concat($nearby)->contains(fn ($city) => self::samePlace($city, $itemCity))) {
            return $conflict('catalog_location_conflict');
        }

        if ($this->differentService($item, $product)) {
            return $conflict('catalog_service_conflict');
        }

        return array_merge($websiteIds, [
            'mapping_status' => AiKnowledgeItem::MAPPING_MAPPED,
            'scope_level' => 'product',
            'product_id' => (string) $product->id,
            'website_product_slug' => $websiteIds['website_service_product_id'] !== null ? $mapped->pluck('website_slug')->filter()->first() : null,
            // Only a single verified city can stand in for a city the page did not state.
            'city' => $cities->count() === 1 ? mb_convert_case($cities[0], MB_CASE_TITLE, 'UTF-8') : null,
            // Every verified place of the page's product, so retrieval knows a
            // Mumbai speed boat fact also serves an Alibaug customer.
            'notes' => array_merge($notes, $cities->map(fn ($city) => 'city:'.$city)->all()),
        ]);
    }

    /** @return array<int, string> places of `city:` mapping notes */
    public static function notedPlaces(array $notes): array
    {
        return array_values(array_map(
            fn ($note) => substr($note, 5),
            array_filter($notes, fn ($note) => is_string($note) && str_starts_with($note, 'city:'))
        ));
    }

    /** @return array<int, string> CRM products the Meta Catalog verifies for this exact page */
    public function catalogProductIds(string $canonicalUrl): array
    {
        return collect($this->catalogRows($canonicalUrl))
            ->filter(fn ($row) => $row->mapping_status === MetaCatalogProduct::MAPPING_MAPPED && $row->product_id !== null)
            ->map(fn ($row) => (string) $row->product_id)->unique()->values()->all();
    }

    /**
     * Catalog items with this exact canonical URL. Items present in the
     * catalog decide; one that is temporarily absent keeps its verified
     * mapping only while no present item has the same URL.
     *
     * @return array<int, MetaCatalogProduct>
     */
    private function catalogRows(string $url): array
    {
        if ($this->catalogByUrl === null) {
            $this->catalogByUrl = [];

            if (Schema::hasTable('meta_catalog_products')) {
                $catalogId = trim((string) config('meta_catalog.catalog_id'));

                foreach (MetaCatalogProduct::query()
                    ->whereNotNull('url')
                    ->when($catalogId !== '', fn ($query) => $query->where('catalog_id', $catalogId))
                    ->get() as $row) {
                    $canonical = WebsiteUrl::canonical($row->url);
                    $canonical !== null && $this->catalogByUrl[$canonical][] = $row;
                }
            }
        }

        $rows = $this->catalogByUrl[$url] ?? [];
        $present = array_values(array_filter($rows, fn ($row) => $row->is_present));

        return $present !== [] ? $present : $rows;
    }

    /** @return array{product_id: string, cities: array<int, string>}|null the reviewer's decision for this exact page */
    private function confirmedPage(string $url): ?array
    {
        $decision = AiKnowledgeItem::query()
            ->where('item_key', KnowledgePageMappingService::key($url))
            ->where('approval_status', AiKnowledgeItem::STATUS_APPROVED)
            ->first(['product_id', 'metadata']);

        return $decision === null ? null : [
            'product_id' => (string) $decision->product_id,
            'cities' => array_values(array_filter((array) data_get($decision->metadata, 'cities', []), 'is_string')),
        ];
    }

    /** A reviewer said this page is not that product: no rule may map it again. */
    private function pageMappingWithdrawn(string $url): bool
    {
        return AiKnowledgeItem::query()
            ->where('item_key', KnowledgePageMappingService::key($url))
            ->where('approval_status', AiKnowledgeItem::STATUS_RETIRED)
            ->exists();
    }

    private function differentService(array $item, Product $product): bool
    {
        $label = data_get($item, 'metadata.service_name') ?: data_get($item, 'metadata.product_name');

        if (!is_string($label) || trim($label) === '') {
            return false;
        }

        return self::contradictoryFamilies(
            app(WhatsAppDeterministicRouterService::class)->serviceFamilyOf($label),
            app(ProductServiceFamilyService::class)->familyOf($product)
        );
    }

    /** Two service families that cannot mean the same product; an unknown one contradicts nothing. */
    public static function contradictoryFamilies(?string $left, ?string $right): bool
    {
        $left = self::SERVICE_GROUPS[(string) $left] ?? null;
        $right = self::SERVICE_GROUPS[(string) $right] ?? null;

        return $left !== null && $right !== null && $left !== $right;
    }

    /** Comparable form of a city: lower case, Hindi names in Latin, one spelling per place. */
    public static function place($value): string
    {
        $value = is_string($value) ? WhatsAppHindiTerms::withLatin($value, true) : '';

        return preg_replace_callback(
            '/(?<![\p{L}\p{N}])(?:'.implode('|', array_keys(self::PLACE_NAMES)).')(?![\p{L}\p{N}])/u',
            fn ($match) => self::PLACE_NAMES[$match[0]],
            mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? ''))
        ) ?? '';
    }

    /** "goa" and "panjim, goa" are the same place; "goa" and "goalpara" are not. */
    public static function samePlace(string $left, string $right): bool
    {
        $contains = fn ($text, $word) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/u', $text) === 1;

        return $left !== '' && $right !== '' && ($contains($left, $right) || $contains($right, $left));
    }

    /** null = no identifiers supplied; [] = supplied but not found in the index. */
    private function explicitCandidates(array $item): ?array
    {
        $serviceProductId = $item['website_service_product_id'] ?? null;
        $locationId = $item['website_location_id'] ?? null;
        $typeId = $item['website_service_type_id'] ?? null;
        $productId = $item['product_id'] ?? null;

        if ($serviceProductId === null && $locationId === null && $typeId === null && $productId === null) {
            return null;
        }

        return array_values(array_filter($this->index->entries(), function ($entry) use ($serviceProductId, $locationId, $typeId, $productId) {
            if ($serviceProductId !== null) {
                if ($entry['level'] !== 'product' || $entry['website_service_product_id'] !== (int) $serviceProductId) {
                    return false;
                }
            } elseif ($entry['level'] !== 'location') {
                return false;
            }

            if ($locationId !== null && $entry['website_location_id'] !== (int) $locationId) {
                return false;
            }

            if ($typeId !== null && $entry['website_service_type_id'] !== (int) $typeId) {
                return false;
            }

            if ($productId !== null && !in_array((string) $productId, $entry['product_ids'], true)) {
                return false;
            }

            return $serviceProductId !== null || $locationId !== null;
        }));
    }

    private function distinctEntities(array $entries): array
    {
        $unique = [];

        foreach ($entries as $entry) {
            $key = implode('|', [$entry['level'], $entry['website_service_type_id'], $entry['website_location_id'], $entry['website_service_product_id']]);
            $unique[$key] = $entry;
        }

        return array_values($unique);
    }

    private function sameEntity(array $left, array $right): bool
    {
        $keys = fn ($entries) => array_map(
            fn ($entry) => implode('|', [$entry['level'], $entry['website_service_type_id'], $entry['website_location_id'], $entry['website_service_product_id']]),
            $entries
        );

        return array_intersect($keys($left), $keys($right)) !== [];
    }
}
