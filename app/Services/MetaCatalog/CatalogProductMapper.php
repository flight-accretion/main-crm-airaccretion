<?php

namespace App\Services\MetaCatalog;

use App\Models\MetaCatalogProduct;
use App\Services\Knowledge\WebsiteCatalogIndex;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic mapping of a Meta Catalog item to the website catalog and CRM.
 * Keys: exact retailer_id = website service-product slug, and canonical
 * product URL. When both resolve they must agree. Names, labels and cities
 * are never used to decide a mapping. Not every catalog item is assumed to
 * follow the slug convention: unmatched items stay unmapped for review.
 *
 * Without a website entry, the owner-confirmed meta_catalog.url_folder_map
 * links an item to one existing CRM product by its accretionaviation.com URL
 * folder (the URL file name must equal the retailer ID). No match, or more
 * or fewer than one CRM product with that exact name, stays unmapped.
 */
class CatalogProductMapper
{
    private WebsiteCatalogIndex $index;

    public function __construct(WebsiteCatalogIndex $index)
    {
        $this->index = $index;
    }

    public function index(): WebsiteCatalogIndex
    {
        return $this->index;
    }

    public function map(MetaCatalogProduct $product): array
    {
        $bySlug = $this->distinct(array_filter($this->index->bySlug($product->retailer_id), fn ($entry) => $entry['level'] === 'product'));
        $byUrl = $this->distinct(array_filter($this->index->byUrl($product->url), fn ($entry) => $entry['level'] === 'product'));
        $notes = [];

        if ($bySlug !== [] && $byUrl !== []) {
            $candidates = array_values(array_intersect_key($bySlug, $byUrl));

            if ($candidates === []) {
                return $this->result(MetaCatalogProduct::MAPPING_CONFLICT, null, ['retailer_id_and_url_disagree']);
            }

            $notes[] = 'retailer_id_and_url_agree';
        } elseif ($bySlug !== []) {
            $candidates = array_values($bySlug);
            $notes[] = 'retailer_id_matches_slug';
        } elseif ($byUrl !== []) {
            $candidates = array_values($byUrl);
            $notes[] = 'url_matches_retailer_id_differs';
        } else {
            $folder = $this->folderEntry($product);

            if ($folder !== null) {
                return $folder;
            }

            return $this->result(MetaCatalogProduct::MAPPING_UNMAPPED, null, ['no_website_product_for_retailer_id_or_url']);
        }

        if (count($candidates) !== 1) {
            return $this->result(MetaCatalogProduct::MAPPING_AMBIGUOUS, null, ['multiple_website_products']);
        }

        $entry = $candidates[0];

        if (count($entry['product_ids']) !== 1) {
            return $this->result(MetaCatalogProduct::MAPPING_AMBIGUOUS, $entry, ['multiple_crm_products_for_service_type']);
        }

        return array_merge($this->result(MetaCatalogProduct::MAPPING_MAPPED, $entry, $notes), [
            'price_conflict' => $this->priceConflict($product, $entry),
        ]);
    }

    /**
     * Meta Catalog is the commercial price source, but a catalog price that
     * disagrees with the verified website price is a recorded conflict and is
     * never used or sent until resolved.
     */
    private function priceConflict(MetaCatalogProduct $product, array $entry): bool
    {
        $website = is_scalar($entry['price'] ?? null) ? CatalogPrice::parse((string) $entry['price'], $product->currency) : null;
        $catalogMinor = $product->sale_price_minor ?? $product->price_minor;

        if ($website === null || $catalogMinor === null) {
            return false;
        }

        if ($website['currency'] !== null && $product->currency !== null && $website['currency'] !== $product->currency) {
            return true;
        }

        return $website['minor'] !== (int) $catalogMinor && $website['minor'] !== (int) $product->price_minor;
    }

    /**
     * Owner-confirmed URL folder fallback (see class docblock).
     */
    public function mapByUrlFolder(MetaCatalogProduct $product): ?array
    {
        return $this->folderEntry($product);
    }

    private function folderEntry(MetaCatalogProduct $product): ?array
    {
        $retailerId = trim((string) $product->retailer_id);
        $url = trim((string) $product->url);
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
        $segments = array_values(array_filter(explode('/', (string) parse_url($url, PHP_URL_PATH)), fn ($s) => $s !== ''));

        if ($retailerId === '' || !in_array($host, ['accretionaviation.com', 'www.accretionaviation.com'], true) || count($segments) !== 2
            || preg_replace('/\.php$/i', '', $segments[1]) !== $retailerId) {
            return null;
        }

        $rule = (array) (config('meta_catalog.retailer_overrides.'.$retailerId) ?: config('meta_catalog.url_folder_map.'.$segments[0]) ?: []);
        $name = trim((string) ($rule['product'] ?? ''));
        $cities = array_values(array_unique(array_filter(array_map(fn ($c) => mb_strtolower(trim((string) $c)), (array) ($rule['cities'] ?? [])))));

        if ($name === '' || $cities === []) {
            return null;
        }

        $ids = DB::table('products')->where('product', $name)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $entry = ['product_ids' => $ids, 'slug' => $retailerId, 'cities' => $cities,
            'website_service_type_id' => null, 'website_service_product_id' => null, 'website_location_id' => null];

        if (count($ids) !== 1) {
            return $this->result(count($ids) === 0 ? MetaCatalogProduct::MAPPING_UNMAPPED : MetaCatalogProduct::MAPPING_AMBIGUOUS, null,
                [count($ids) === 0 ? 'url_folder_map_product_not_found' : 'url_folder_map_product_ambiguous']);
        }

        // Meta Catalog is the price authority; there is no website price to compare.
        return $this->result(MetaCatalogProduct::MAPPING_MAPPED, $entry, ['url_folder_map:'.$segments[0]]);
    }

    private function distinct(array $entries): array
    {
        $unique = [];

        foreach ($entries as $entry) {
            $key = $entry['website_service_type_id'].'|'.$entry['website_service_product_id'];
            // The same website product listed in several cities is one product
            // with several locations, not an ambiguity: keep every city.
            $cities = array_merge((array) ($unique[$key]['cities'] ?? []), !empty($entry['city']) ? [mb_strtolower(trim((string) $entry['city']))] : []);
            $unique[$key] = array_merge($entry, ['cities' => array_values(array_unique($cities))]);
        }

        return $unique;
    }

    /** @return string[] */
    private function cities(?array $entry): array
    {
        if (!$entry) {
            return [];
        }

        $cities = (array) ($entry['cities'] ?? []);

        if ($cities === [] && !empty($entry['city'])) {
            $cities = [mb_strtolower(trim((string) $entry['city']))];
        }

        return array_values(array_unique(array_filter($cities)));
    }

    private function result(string $status, ?array $entry, array $notes): array
    {
        return [
            'mapping_status' => $status,
            'product_id' => $entry && count($entry['product_ids']) === 1 ? $entry['product_ids'][0] : null,
            'website_service_type_id' => $entry['website_service_type_id'] ?? null,
            'website_service_product_id' => $entry['website_service_product_id'] ?? null,
            'website_location_id' => $entry['website_location_id'] ?? null,
            'website_slug' => $entry['slug'] ?? null,
            'mapping_notes' => array_merge($notes, array_map(fn ($city) => 'city:'.$city, $this->cities($entry))),
            'price_conflict' => false,
        ];
    }
}
