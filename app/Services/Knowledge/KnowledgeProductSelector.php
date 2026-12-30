<?php

namespace App\Services\Knowledge;

use App\Models\AiKnowledgeItem;
use App\Models\MetaCatalogProduct;
use App\Models\Product;
use App\Services\MetaCatalog\CatalogEligibilityService;
use App\Services\WhatsApp\MetaCloud\CatalogCandidateService;
use App\Services\WhatsApp\ProductServiceFamilyService;
use App\Services\WhatsAppDeterministicRouterService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * CRM products whose Drive knowledge fits a customer message, and the state
 * to select that knowledge with.
 *
 * Website API products keep priority and are used as they are. Without one,
 * the product comes from deterministic facts only: a product named in the
 * message, the product already in the conversation, a route whose places are
 * all verified for one product, the service family in a verified location, or
 * a place that only one product serves. No website_service_type_id is needed.
 *
 * Verified places are the `city:` notes of mapped Meta Catalog items and the
 * cities of reviewed source pages. A product with several verified places is
 * a route: another place the message names is accepted only as where the
 * customer comes from, so "Mumbai to Goa" never selects "Mumbai Shirdi".
 */
class KnowledgeProductSelector
{
    /** Words that say what the customer travels in; used only to rule a product out. */
    private const VEHICLES = [
        'ambulance' => '/\bambulance\b/u',
        'helicopter' => '/\b(?:heli\w*|chopper)\b/u',
        'plane' => '/\b(?:plane|airplane|aeroplane|aircraft|jet|flight)\b/u',
        'speed_boat' => '/\bspeed\s?boat\b/u',
        'yacht' => '/\byacht\b/u',
        'balloon' => '/\bballoon\b/u',
    ];

    private CatalogCandidateService $candidates;

    private CatalogEligibilityService $eligibility;

    private ProductServiceFamilyService $families;

    private WhatsAppDeterministicRouterService $router;

    /** @var array<string, array<int, string>> verified places by CRM product ID */
    private array $places = [];

    /** @var array<string, string> catalog page addresses by CRM product ID */
    private array $addresses = [];

    public function __construct(CatalogCandidateService $candidates, CatalogEligibilityService $eligibility, ProductServiceFamilyService $families, WhatsAppDeterministicRouterService $router)
    {
        $this->candidates = $candidates;
        $this->eligibility = $eligibility;
        $this->families = $families;
        $this->router = $router;
    }

    /**
     * @param array<int, string> $leadProductIds
     * @return array{0: Collection, 1: array}
     */
    public function select(Collection $products, array $state, Collection $websiteProducts, array $leadProductIds = []): array
    {
        if ($websiteProducts->isNotEmpty()) {
            return [$websiteProducts, $state];
        }

        try {
            return $this->resolve($products, $state, $leadProductIds);
        } catch (Throwable $exception) {
            Log::warning('crm.ai_knowledge.product_resolution_failed', ['exception' => get_class($exception)]);

            return [$websiteProducts, $state];
        }
    }

    /**
     * Where the service asked for is on record, for an enquiry no product
     * knowledge was found for. Without it the model only sees the product name
     * ("Hot Air Balloon") and may offer it in any city the customer names.
     */
    public function locationNote(Collection $products, array $state): ?string
    {
        try {
            $family = $this->router->serviceFamilyOf((string) ($state['current_customer_message'] ?? ''))
                ?? ($state['service_family'] ?? null);

            if (!$family) {
                return null;
            }

            $this->loadPlaces($products);
            $offered = $products->filter(fn (Product $product) => $this->families->familyOf($product) === $family);

            // Charters and ambulances have no fixed places: nothing to say.
            if ($offered->every(fn (Product $product) => empty($this->places[(string) $product->id]))) {
                return null;
            }

            $lines = $offered->map(function (Product $product) {
                $places = $this->places[(string) $product->id] ?? [];

                return '- '.$product->product.($places === [] ? '' : ': '.implode(', ', array_map([Str::class, 'title'], $places)));
            });

            return 'Service locations on record for '.str_replace('_', ' ', $family).':'.PHP_EOL
                .$lines->implode(PHP_EOL).PHP_EOL
                .'If the customer asks for this service in any other place, do not say or imply that it is offered there. Say our team will check that location, and mention a location on record as an alternative.';
        } catch (Throwable $exception) {
            Log::warning('crm.ai_knowledge.location_note_failed', ['exception' => get_class($exception)]);

            return null;
        }
    }

    private function resolve(Collection $products, array $state, array $leadProductIds): array
    {
        $this->loadPlaces($products);

        $raw = (string) ($state['current_customer_message'] ?? '');
        $message = KnowledgeProductResolver::place($raw);
        $family = $this->router->serviceFamilyOf($raw);
        $mentioned = $this->mentionedPlaces($message);
        $known = array_values(array_unique(array_map(fn ($place) => KnowledgeProductResolver::place($place), $this->eligibility->locations($state))));

        // "Where do we report in Mumbai?" during a Mumbai to Shirdi enquiry is
        // about that journey, not a new one.
        if (!empty($state['origin']) && !empty($state['destination']) && $mentioned !== [] && array_diff($mentioned, $known) === []) {
            $mentioned = [];
        }

        $selectable = $products->reject(fn (Product $product) => $this->differentVehicle($product, $message))->values();
        $serving = fn (Collection $items) => $items->filter(fn (Product $product) => $mentioned !== []
            ? $this->serves($product, $mentioned, $message)
            : !$this->destinationElsewhere($product, $state))->values();

        $named = $this->namedIn($selectable, $raw);

        if ($named->isNotEmpty()) {
            if ($mentioned === [] && !$named->contains(fn (Product $product) => $known === [] || $this->covered($product, $known) !== [])) {
                $state = array_merge($state, ['city' => null, 'origin' => null, 'destination' => null]);
            }

            return [$named, $this->withPlaces($state, $mentioned)];
        }

        $sameService = fn (Product $product) => !KnowledgeProductResolver::contradictoryFamilies($family, $this->families->familyOf($product));
        $current = $this->candidates->resolvedProducts($selectable, $state)->filter($sameService)->values();

        if ($serving($current)->isNotEmpty()) {
            return [$serving($current), $this->withPlaces($state, $mentioned)];
        }

        // A route is one product verified for every place of the journey.
        $journey = $mentioned !== [] ? $mentioned : array_values(array_unique(array_filter([
            KnowledgeProductResolver::place($state['origin'] ?? null),
            KnowledgeProductResolver::place($state['destination'] ?? null),
        ])));

        if (count($journey) >= 2) {
            $route = $selectable->filter($sameService)->filter(fn (Product $product) => $this->coversVerified($product, $journey))->values();

            if ($route->isNotEmpty()) {
                return [$route, $this->withPlaces($state, $mentioned)];
            }
        }

        // The message's own service first, then the current product's, then the state's.
        $wanted = $family ?? ($current->isNotEmpty() ? $this->families->familyOf($current->first()) : null);
        $discovered = $serving($this->candidates->discoveredProducts($selectable, $wanted !== null ? array_merge($state, ['service_family' => $wanted]) : $state));

        if ($mentioned === []) {
            $discovered = $known === []
                ? ($discovered->count() === 1 ? $discovered : collect())
                : $discovered->filter(fn (Product $product) => $this->covered($product, $known) !== [])->values();
        }

        // A place only one product serves ("helicopter from Gangtok"), for a
        // product whose service family is not confirmed yet. On a follow-up
        // question the recorded destination decides, so a misspelled origin
        // does not lose the route.
        $target = $mentioned !== [] ? $mentioned : array_filter([KnowledgeProductResolver::place($state['destination'] ?? null)]);

        if ($discovered->isEmpty() && $target !== []) {
            $only = $products->filter(fn (Product $product) => $this->coversVerified($product, $target))->values();
            $asked = $family ?? ($mentioned === [] ? ($state['service_family'] ?? null) : null);
            $recorded = $mentioned === [] ? KnowledgeProductResolver::place(($state['service_family'] ?? '').' '.($state['service'] ?? '')) : '';

            if (
                $only->count() === 1
                && ($mentioned !== [] || count($this->places[(string) $only[0]->id] ?? []) >= 2)
                && $selectable->contains('id', $only[0]->id)
                && !$this->differentVehicle($only[0], str_replace('_', ' ', $recorded))
                && !KnowledgeProductResolver::contradictoryFamilies($asked, $this->families->familyOf($only[0]))
                && ($family === null || $this->families->familyOf($only[0]) === null)
            ) {
                $discovered = $only;
            }
        }

        // The lead's products only when the message names no service or place itself.
        if ($discovered->isEmpty() && $family === null && $mentioned === []) {
            $discovered = $serving($selectable->filter(fn (Product $product) => in_array((string) $product->id, $leadProductIds, true)));
        }

        return [$discovered, $this->withPlaces($state, $mentioned)];
    }

    private function loadPlaces(Collection $products): void
    {
        $this->places = [];
        $this->addresses = [];
        $ids = $products->pluck('id')->map(fn ($id) => (string) $id)->all();

        foreach (MetaCatalogProduct::query()->whereIn('product_id', $ids)
            ->where('mapping_status', MetaCatalogProduct::MAPPING_MAPPED)
            ->get(['product_id', 'mapping_notes', 'url']) as $row) {
            $id = (string) $row->product_id;
            $this->addPlaces($id, KnowledgeProductResolver::notedPlaces((array) $row->mapping_notes));
            $this->addresses[$id] = ($this->addresses[$id] ?? '').' '.str_replace(['-', '/', '.'], ' ', (string) parse_url((string) $row->url, PHP_URL_PATH));
        }

        foreach (AiKnowledgeItem::query()->where('knowledge_type', KnowledgePageMappingService::TYPE)
            ->where('approval_status', AiKnowledgeItem::STATUS_APPROVED)
            ->whereIn('product_id', $ids)
            ->get(['product_id', 'metadata']) as $page) {
            $this->addPlaces((string) $page->product_id, (array) data_get($page->metadata, 'cities', []));
        }
    }

    private function addPlaces(string $id, array $places): void
    {
        $places = array_filter(array_map(fn ($place) => KnowledgeProductResolver::place($place), $places));
        $this->places[$id] = array_values(array_unique(array_merge($this->places[$id] ?? [], $places)));
    }

    /** @return array<int, string> verified places the message names */
    private function mentionedPlaces(string $message): array
    {
        return collect($this->places)->flatten()->unique()
            ->filter(fn ($place) => preg_match($this->word($place), $message) === 1)
            ->values()->all();
    }

    private function word(string $place): string
    {
        return '/(?<![\p{L}\p{N}])'.preg_quote($place, '/').'(?![\p{L}\p{N}])/u';
    }

    /** The given places this product covers by a verified place or its own name. */
    private function covered(Product $product, array $places): array
    {
        $own = array_merge($this->places[(string) $product->id] ?? [], [KnowledgeProductResolver::place($product->product)]);

        return array_values(array_filter($places, fn ($place) => collect($own)->contains(fn ($mine) => KnowledgeProductResolver::samePlace($mine, $place))));
    }

    private function coversVerified(Product $product, array $places): bool
    {
        $own = collect($this->places[(string) $product->id] ?? []);

        return collect($places)->every(fn ($place) => $own->contains(fn ($mine) => KnowledgeProductResolver::samePlace($mine, $place)));
    }

    private function serves(Product $product, array $mentioned, string $message): bool
    {
        $covered = $this->covered($product, $mentioned);
        $outside = array_diff($mentioned, $covered);

        $elsewhere = collect($outside)->contains(fn ($place) => !$this->isStart($place, $message));

        // "Pune to Ujjain" only starts where a Pune joyride is offered.
        if ($elsewhere && collect($covered)->every(fn ($place) => $this->isStart($place, $message))) {
            return false;
        }

        if ($covered === [] || $outside === [] || count($this->places[(string) $product->id] ?? []) < 2) {
            return $covered !== [];
        }

        // "Surat se Chardham", "Vaishno Devi from Surat": the other place is
        // only where the customer starts, and the rest belongs to this product.
        return !$elsewhere
            && collect($covered)->contains(fn ($place) => !$this->servedElsewhere($product, $place));
    }

    private function isStart(string $place, string $message): bool
    {
        $place = preg_quote($place, '/');

        return preg_match('/(?<![\p{L}\p{N}])(?:from\s+'.$place.'(?![\p{L}\p{N}])|'.$place.'\s+(?:to|se|से)(?![\p{L}\p{M}\p{N}]))/u', $message) === 1;
    }

    private function servedElsewhere(Product $product, string $place): bool
    {
        return collect($this->places)->except((string) $product->id)->flatten()
            ->contains(fn ($other) => KnowledgeProductResolver::samePlace($other, $place));
    }

    /** The recorded destination is a verified place of other products, not of this route. */
    private function destinationElsewhere(Product $product, array $state): bool
    {
        $destination = KnowledgeProductResolver::place($state['destination'] ?? null);

        return $destination !== ''
            && count($this->places[(string) $product->id] ?? []) >= 2
            && $this->covered($product, [$destination]) === []
            && $this->servedElsewhere($product, $destination);
    }

    private function differentVehicle(Product $product, string $message): bool
    {
        $of = fn (string $text) => array_keys(array_filter(self::VEHICLES, fn ($pattern) => preg_match($pattern, $text) === 1));
        $asked = $of($message);
        $offered = $of(KnowledgeProductResolver::place($product->product).($this->addresses[(string) $product->id] ?? ''));

        if ($asked === [] || $offered === []) {
            return false;
        }

        return in_array('ambulance', $asked, true) !== in_array('ambulance', $offered, true) || array_intersect($asked, $offered) === [];
    }

    /**
     * Products whose every significant name word is in the message ("yacht in
     * goa" names "Yacht in Goa"). A one-word name ("Hotel") proves nothing.
     */
    private function namedIn(Collection $products, string $message): Collection
    {
        $words = fn ($text) => array_values(array_unique(array_map(
            fn ($word) => mb_strlen($word) > 3 && str_ends_with($word, 's') ? mb_substr($word, 0, -1) : $word,
            array_filter(preg_split('/[^\p{L}\p{M}\p{N}]+/u', KnowledgeProductResolver::place($text)) ?: [], fn ($word) => mb_strlen($word) >= 3 && !in_array($word, ['and', 'for', 'from', 'the'], true))
        )));
        $said = $words($message);

        return $products->filter(function (Product $product) use ($words, $said) {
            $name = $words((string) $product->product);

            return count($name) >= 2 && array_diff($name, $said) === [];
        })->values();
    }

    private function withPlaces(array $state, array $mentioned): array
    {
        return $mentioned === [] ? $state : array_merge($state, [
            'city' => count($mentioned) === 1 ? $mentioned[0] : null,
            'origin' => $mentioned[0],
            'destination' => $mentioned[1] ?? null,
            'mentioned_places' => $mentioned,
        ]);
    }
}
