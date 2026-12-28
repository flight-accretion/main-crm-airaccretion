<?php

namespace App\Services\MetaCatalog;

use App\Models\MetaCatalogProduct;
use App\Services\WhatsApp\MetaCloud\CatalogMessageBuilder;
use App\Services\WhatsApp\MetaCloud\MetaWhatsAppCloudClient;
use App\Services\WhatsApp\WhatsAppHindiTerms;
use Illuminate\Support\Collection;

/**
 * Catalog items that could be offered for the customer's selected service,
 * product and location.
 *
 * Eligible only when: from the configured catalog, present in the last
 * complete sync, mapped (not unmapped/ambiguous/conflict), no price conflict,
 * seen recently, in stock, not hidden or rejected by Meta, for one of the
 * resolved CRM products and one of the customer's locations: the city, or for
 * routes the origin or destination. One website product offered in several
 * cities carries one city note per location. "In stock" never confirms
 * availability for a date or time.
 *
 * The same rules are applied again to each item immediately before a send
 * (isSendable), so a stale candidate list can never authorize a message.
 */
class CatalogEligibilityService
{
    /**
     * @param string[]|null $locations verified locations to use instead of the state's own
     */
    public function eligible(Collection $products, array $state, int $limit = 1, ?array $locations = null): Collection
    {
        $productIds = $products->pluck('id')->map(fn ($id) => (string) $id)->filter()->values()->all();

        if ($productIds === []) {
            return collect();
        }

        $locations = $locations !== null
            ? array_values(array_filter(array_map(fn ($l) => mb_strtolower(trim((string) $l)), $locations)))
            : $this->locations($state);

        // Without a known location the relevant catalog item cannot be chosen.
        if ($locations === []) {
            return collect();
        }

        return MetaCatalogProduct::query()
            ->where('is_present', true)
            ->where('mapping_status', MetaCatalogProduct::MAPPING_MAPPED)
            ->where('price_conflict', false)
            ->where('last_seen_at', '>=', $this->freshAfter())
            ->whereIn('product_id', $productIds)
            ->whereRaw('lower(availability) = ?', ['in stock'])
            ->orderBy('retailer_id')
            ->get()
            ->filter(fn (MetaCatalogProduct $item) => $this->isSendable($item, $locations))
            ->take(max(1, $limit))
            ->values();
    }

    /**
     * Full eligibility of one stored item for the customer's location(s).
     *
     * @param string|string[] $locations a city, or the city/origin/destination set
     */
    public function isSendable(MetaCatalogProduct $item, $locations): bool
    {
        $locations = array_values(array_filter(array_map(fn ($l) => mb_strtolower(trim((string) $l)), (array) $locations)));
        $catalogId = trim((string) config('meta_catalog.catalog_id'));

        return $locations !== []
            && $catalogId !== ''
            && (string) $item->catalog_id === $catalogId
            && $item->is_present === true
            && $item->mapping_status === MetaCatalogProduct::MAPPING_MAPPED
            && $item->price_conflict === false
            && $item->product_id !== null
            && $item->last_seen_at !== null
            && $item->last_seen_at->gte($this->freshAfter())
            && mb_strtolower(trim((string) $item->availability)) === 'in stock'
            && in_array(mb_strtolower(trim((string) ($item->visibility ?? 'published'))), ['published', ''], true)
            && mb_strtolower(trim((string) ($item->review_status ?? ''))) !== 'rejected'
            && CatalogMessageBuilder::validRetailerId($item->retailer_id)
            && $this->matchedLocation($item, $locations) !== null;
    }

    /** The first customer location this item is mapped to, or null. */
    public function matchedLocation(MetaCatalogProduct $item, array $locations): ?string
    {
        foreach ($locations as $location) {
            if (in_array('city:'.mb_strtolower(trim((string) $location)), (array) $item->mapping_notes, true)) {
                return mb_strtolower(trim((string) $location));
            }
        }

        return null;
    }

    /**
     * The customer's known locations, most specific first: city, then the
     * route origin and destination. Empty when none is known.
     *
     * @return string[]
     */
    public function locations(array $state): array
    {
        $locations = [];

        foreach (['city', 'origin', 'destination'] as $key) {
            $value = mb_strtolower(trim((string) ($state[$key] ?? '')));

            if ($value !== '' && !in_array($value, ['n/a', 'na', 'none', 'unknown'], true)) {
                $locations[] = $value;

                // A city the AI recorded in Devanagari (अहमदाबाद) also matches
                // its Latin catalog mapping (city:ahmedabad).
                foreach (array_slice(explode("\n", WhatsAppHindiTerms::withLatin($value, true)), 1) as $latin) {
                    $locations[] = $latin;
                }
            }
        }

        return array_values(array_unique($locations));
    }

    public function city(array $state): string
    {
        return mb_strtolower(trim((string) ($state['city'] ?? $state['origin'] ?? '')));
    }

    /**
     * Native catalog sending needs its own flag, the catalog ID and the
     * direct Meta Cloud API messaging credentials (META_WHATSAPP_*).
     */
    public function sendingEnabled(): bool
    {
        return filter_var(config('meta_catalog.send_enabled', false), FILTER_VALIDATE_BOOLEAN)
            && preg_match('/^[0-9]{5,25}$/', trim((string) config('meta_catalog.catalog_id'))) === 1
            && app(MetaWhatsAppCloudClient::class)->configured();
    }

    private function freshAfter()
    {
        return now()->subHours(max(1, (int) config('meta_catalog.price_max_age_hours', 24)));
    }
}
