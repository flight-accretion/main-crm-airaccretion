<?php

namespace App\Services\Knowledge;

use App\Models\Product;
use App\Services\WebsiteCatalogDataService;

/**
 * Deterministic identifier index of the website catalog, built in the
 * background from the Website Catalog API for every active CRM product with a
 * website_service_type_id. One CRM product (website service type) can hold many
 * website locations and service products. Never built per customer message.
 */
class WebsiteCatalogIndex
{
    private WebsiteCatalogDataService $websiteCatalog;

    /** @var array<int, array>|null */
    private ?array $entries = null;

    private array $diagnostics = [];

    public function __construct(WebsiteCatalogDataService $websiteCatalog)
    {
        $this->websiteCatalog = $websiteCatalog;
    }

    /**
     * @return array<int, array{level: string, url: ?string, slug: ?string, product_ids: array<int, string>, website_service_type_id: int, website_location_id: ?int, website_service_product_id: ?int, city: ?string, name: ?string, price: ?string}>
     */
    public function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        $productsByType = Product::query()
            ->where('status', 1)
            ->where('website_service_type_id', '>', 0)
            ->get(['id', 'website_service_type_id'])
            ->groupBy(fn ($product) => (int) $product->website_service_type_id);

        $limit = max(1, (int) config('ai_knowledge.website_index.limit_per_type', 50));
        $entries = [];
        $this->diagnostics = ['types' => $productsByType->count(), 'unavailable_types' => [], 'capped_types' => []];

        foreach ($productsByType as $typeId => $products) {
            $result = $this->websiteCatalog->catalogIndex([(int) $typeId], $limit);

            if (($result['status'] ?? '') !== 'ok') {
                $this->diagnostics['unavailable_types'][] = (int) $typeId;

                continue;
            }

            $productIds = $products->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
            $serviceCount = 0;

            foreach ($result['catalog'] as $entry) {
                if ((int) ($entry['website_service_type_id'] ?? 0) !== (int) $typeId) {
                    continue;
                }

                $location = $entry['location'] ?? null;

                if (is_array($location) && !empty($location['location_id'])) {
                    $entries[] = [
                        'level' => 'location',
                        'url' => WebsiteUrl::canonical($location['url'] ?? null),
                        'slug' => !empty($location['slug']) ? strtolower((string) $location['slug']) : WebsiteUrl::slug($location['url'] ?? null),
                        'product_ids' => $productIds,
                        'website_service_type_id' => (int) $typeId,
                        'website_location_id' => (int) $location['location_id'],
                        'website_service_product_id' => null,
                        'city' => $location['city'] ?? null,
                        'name' => $location['name'] ?? null,
                        'price' => null,
                    ];
                }

                foreach ($entry['services'] ?? [] as $service) {
                    if (empty($service['website_service_product_id'])) {
                        continue;
                    }

                    $serviceCount++;
                    $entries[] = [
                        'level' => 'product',
                        'url' => WebsiteUrl::canonical($service['url'] ?? null),
                        'slug' => !empty($service['slug']) ? strtolower((string) $service['slug']) : WebsiteUrl::slug($service['url'] ?? null),
                        'product_ids' => $productIds,
                        'website_service_type_id' => (int) $typeId,
                        'website_location_id' => is_array($location) && !empty($location['location_id']) ? (int) $location['location_id'] : null,
                        'website_service_product_id' => (int) $service['website_service_product_id'],
                        'city' => $service['city'] ?? ($location['city'] ?? null),
                        'name' => $service['name'] ?? null,
                        'price' => $service['price'] ?? null,
                    ];
                }
            }

            if ($serviceCount >= $limit) {
                $this->diagnostics['capped_types'][] = (int) $typeId;
            }
        }

        return $this->entries = $entries;
    }

    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /** For tests and offline evaluation. */
    public function useEntries(array $entries): void
    {
        $this->entries = $entries;
        $this->diagnostics = ['types' => null, 'unavailable_types' => [], 'capped_types' => []];
    }

    public function byUrl(?string $url): array
    {
        $canonical = WebsiteUrl::canonical($url);

        if ($canonical === null) {
            return [];
        }

        return array_values(array_filter($this->entries(), fn ($entry) => $entry['url'] === $canonical));
    }

    public function bySlug(?string $slug): array
    {
        $slug = strtolower(trim((string) $slug));

        if ($slug === '') {
            return [];
        }

        return array_values(array_filter($this->entries(), fn ($entry) => $entry['level'] === 'product' && $entry['slug'] === $slug));
    }
}
