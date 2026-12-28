<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WebsiteCatalogDataService
{
    public function forProducts(
        Collection $products,
        array $state = []
    ): array {
        $serviceTypeIds = $this->serviceTypeIds($products, $state);

        if (empty($serviceTypeIds)) {
            return [
                'status' => 'not_mapped',
                'catalog' => [],
                'similar_services' => [],
            ];
        }

        $url = $this->catalogUrl();
        $secret = trim(
            (string) config('services.website_catalog.notes_secret')
        );

        if ($url === '' || $secret === '') {
            return [
                'status' => 'unavailable',
                'catalog' => [],
                'similar_services' => [],
                'message' => 'Website catalog configuration is missing.',
            ];
        }

        $payload = [
            'service_type_ids' => $serviceTypeIds,
            'query' => $this->firstText([
                $state['product_name'] ?? null,
                $state['service'] ?? null,
                $state['service_family'] ?? null,
                $state['current_customer_message'] ?? null,
            ]),
            'city' => $this->firstText([
                $state['city'] ?? null,
                $state['origin'] ?? null,
                $state['destination'] ?? null,
            ]),
            'limit_per_type' => 4,
            'similar_limit' => 4,
        ];

        $body = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR
        );

        $timestamp = (string) time();
        $signature = hash_hmac(
            'sha256',
            $timestamp . '.' . $body,
            $secret
        );

        try {
            $response = Http::timeout(8)
                ->acceptJson()
                ->withHeaders([
                    'X-Accretion-Timestamp' => $timestamp,
                    'X-Accretion-Signature' => $signature,
                ])
                ->withBody($body, 'application/json')
                ->post($url);

            if (!$response->successful()) {
                Log::warning(
                    'Website catalog data API returned an error.',
                    [
                        'service_type_ids' => $serviceTypeIds,
                        'http_status' => $response->status(),
                    ]
                );

                return [
                    'status' => 'unavailable',
                    'catalog' => [],
                    'similar_services' => [],
                ];
            }

            $payload = $response->json();

            if (!is_array($payload) || !($payload['success'] ?? false)) {
                return [
                    'status' => 'unavailable',
                    'catalog' => [],
                    'similar_services' => [],
                ];
            }

            return [
                'status' => 'ok',
                'catalog' => $this->normalizeCatalog(
                    $payload['catalog'] ?? []
                ),
                'similar_services' => $this->normalizeServices(
                    $payload['similar_services'] ?? []
                ),
            ];
        } catch (Throwable $exception) {
            Log::warning(
                'Website catalog data is temporarily unavailable.',
                [
                    'service_type_ids' => $serviceTypeIds,
                    'error' => $exception->getMessage(),
                ]
            );

            return [
                'status' => 'unavailable',
                'catalog' => [],
                'similar_services' => [],
            ];
        }
    }

    /**
     * Background-only catalog listing for deterministic knowledge and Meta
     * Catalog mapping (never called per customer message). Same signed
     * request as forProducts() with no query/city filter and a larger
     * per-type limit. Whether the website honours the larger limit is
     * reported back as `capped` so mapping coverage is never overstated.
     */
    public function catalogIndex(array $serviceTypeIds, int $limitPerType = 50): array
    {
        $serviceTypeIds = array_values(array_unique(array_filter(array_map('intval', $serviceTypeIds), fn ($id) => $id > 0)));
        $url = $this->catalogUrl();
        $secret = trim((string) config('services.website_catalog.notes_secret'));

        if ($serviceTypeIds === [] || $url === '' || $secret === '') {
            return ['status' => $serviceTypeIds === [] ? 'not_mapped' : 'unavailable', 'catalog' => []];
        }

        $body = json_encode([
            'service_type_ids' => $serviceTypeIds,
            'query' => null,
            'city' => null,
            'limit_per_type' => max(1, $limitPerType),
            'similar_limit' => 0,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $timestamp = (string) time();

        try {
            $response = Http::timeout(20)
                ->acceptJson()
                ->withHeaders([
                    'X-Accretion-Timestamp' => $timestamp,
                    'X-Accretion-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, $secret),
                ])
                ->withBody($body, 'application/json')
                ->post($url);

            $payload = $response->successful() ? $response->json() : null;

            if (!is_array($payload) || !($payload['success'] ?? false)) {
                return ['status' => 'unavailable', 'catalog' => [], 'http_status' => $response->status()];
            }

            return ['status' => 'ok', 'catalog' => $this->normalizeCatalog($payload['catalog'] ?? [])];
        } catch (Throwable $exception) {
            Log::warning('crm.website_catalog.index_unavailable', [
                'service_type_ids' => $serviceTypeIds,
                'exception' => get_class($exception),
            ]);

            return ['status' => 'unavailable', 'catalog' => []];
        }
    }

        public function resolveProducts(
            Collection $products,
            array $state
        ): Collection {
            $productId = trim(
                (string) ($state['product_id'] ?? '')
            );

            $productName = $this->normalize(
                $state['product_name'] ?? null
            );

            $messageText = $this->normalize(
                $state['current_customer_message'] ?? null
            );

            $mappedProducts = $products
                ->filter(fn (Product $product) =>
                    (int) ($product->website_service_type_id ?? 0) > 0
                )
                ->values();

            // First consider products explicitly mentioned
            // in the customer's latest message.
            if ($messageText !== '') {
                $messageMatches = $mappedProducts
                    ->filter(fn (Product $product) =>
                        $this->productMatchesMessage(
                            $product->product,
                            $messageText
                        )
                    )
                    ->values();

                if ($messageMatches->isNotEmpty()) {
                    return $messageMatches;
                }
            }

            // Otherwise retain the current conversation product.
            if ($productId !== '') {
                $idMatches = $mappedProducts
                    ->filter(fn (Product $product) =>
                        (string) $product->id === $productId
                    )
                    ->values();

                if ($idMatches->isNotEmpty()) {
                    return $idMatches;
                }
            }

            if ($productName !== '') {
                $nameMatches = $mappedProducts
                    ->filter(fn (Product $product) =>
                        $this->normalize($product->product)
                            === $productName
                    )
                    ->values();

                if ($nameMatches->isNotEmpty()) {
                    return $nameMatches;
                }

                return $mappedProducts
                    ->filter(fn (Product $product) =>
                        $this->productMatchesMessage(
                            $product->product,
                            $productName
                        )
                    )
                    ->values();
            }

            return $mappedProducts->take(0);
        }

        private function serviceTypeIds(
            Collection $products,
            array $state
        ): array {
            return $this->resolveProducts($products, $state)
                ->pluck('website_service_type_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

    private function productMatchesMessage(
        ?string $productName,
        string $messageText
    ): bool {
        $productText = $this->normalize($productName);

        if ($productText === '' || $messageText === '') {
            return false;
        }

        if (
            str_contains($messageText, $productText)
            || str_contains($productText, $messageText)
        ) {
            return true;
        }

        $ignored = [
            'and',
            'for',
            'from',
            'in',
            'of',
            'service',
            'services',
            'the',
            'to',
        ];
        $words = collect(explode(' ', $productText))
            ->filter(fn ($word) =>
                mb_strlen($word) >= 3
                && !in_array($word, $ignored, true)
            )
            ->unique()
            ->values();

        if ($words->isEmpty()) {
            return false;
        }

        $matches = $words
            ->filter(function ($word) use ($messageText) {
                $singular = str_ends_with($word, 's')
                    ? mb_substr($word, 0, -1)
                    : $word;

                return str_contains($messageText, $word)
                    || (
                        mb_strlen($singular) >= 3
                        && str_contains($messageText, $singular)
                    );
            })
            ->count();

        return $matches >= min(2, $words->count());
    }

    private function catalogUrl(): string
    {
        $url = trim(
            (string) config('services.website_catalog.catalog_url')
        );

        if ($url !== '') {
            return $url;
        }

        $notesUrl = trim(
            (string) config('services.website_catalog.notes_url')
        );

        if ($notesUrl === '') {
            return '';
        }

        return preg_replace(
            '/catalog-ai-notes\.php(?:\?.*)?$/',
            'catalog-products.php',
            $notesUrl
        ) ?: '';
    }

    private function normalizeCatalog(array $catalog): array
    {
        return collect($catalog)
            ->filter(fn ($entry) => is_array($entry))
            ->map(function (array $entry) {
                return [
                    'website_service_type_id' =>
                        isset($entry['website_service_type_id'])
                            ? (int) $entry['website_service_type_id']
                            : null,
                    'service_type_name' =>
                        $this->cleanText($entry['service_type_name'] ?? null),
                    'service_type_slug' =>
                        $this->cleanText($entry['service_type_slug'] ?? null),
                    'location' =>
                        is_array($entry['location'] ?? null)
                            ? $this->normalizeLocation($entry['location'])
                            : null,
                    'services' =>
                        $this->normalizeServices($entry['services'] ?? []),
                    'similar_services' =>
                        $this->normalizeServices(
                            $entry['similar_services'] ?? []
                        ),
                ];
            })
            ->values()
            ->all();
    }

    private function normalizeLocation(array $location): array
    {
        return [
            'location_id' => isset($location['location_id'])
                ? (int) $location['location_id']
                : null,
            'name' => $this->cleanText($location['name'] ?? null),
            'slug' => $this->cleanText($location['slug'] ?? null),
            'city' => $this->cleanText($location['city'] ?? null),
            'url' => $this->cleanText($location['url'] ?? null),
            'ai_note' => $this->cleanText($location['ai_note'] ?? null),
        ];
    }

    private function normalizeServices($services): array
    {
        return collect(is_array($services) ? $services : [])
            ->filter(fn ($service) => is_array($service))
            ->map(function (array $service) {
                return [
                    'website_service_product_id' =>
                        isset($service['website_service_product_id'])
                            ? (int) $service['website_service_product_id']
                            : null,
                    'name' => $this->cleanText($service['name'] ?? null),
                    'slug' => $this->cleanText($service['slug'] ?? null),
                    'url' => $this->cleanText($service['url'] ?? null),
                    'filtered_url' =>
                        $this->cleanText($service['filtered_url'] ?? null),
                    'price' => $this->cleanText($service['price'] ?? null),
                    'price_type' =>
                        $this->cleanText($service['price_type'] ?? null),
                    'duration' =>
                        $this->cleanText($service['duration'] ?? null),
                    'capacity' =>
                        $this->cleanText($service['capacity'] ?? null),
                    'city' => $this->cleanText($service['city'] ?? null),
                    'meeting_point' =>
                        $this->cleanText($service['meeting_point'] ?? null),
                    'highlights' =>
                        $this->cleanList($service['highlights'] ?? []),
                    'add_ons' =>
                        $this->normalizeAddOns($service['add_ons'] ?? []),
                    'ai_note' =>
                        $this->cleanText($service['ai_note'] ?? null),
                ];
            })
            ->values()
            ->all();
    }

    private function normalizeAddOns($addOns): array
    {
        return collect(is_array($addOns) ? $addOns : [])
            ->filter(fn ($addOn) => is_array($addOn))
            ->map(fn (array $addOn) => [
                'name' => $this->cleanText($addOn['name'] ?? null),
                'price' => $this->cleanText($addOn['price'] ?? null),
            ])
            ->filter(fn ($addOn) => $addOn['name'] !== null)
            ->values()
            ->all();
    }

    private function cleanList($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/\r\n|\r|\n|,/', $value) ?: [];
        }

        return collect(is_array($value) ? $value : [])
            ->map(fn ($item) => $this->cleanText($item))
            ->filter()
            ->values()
            ->all();
    }

    private function firstText(array $values): ?string
    {
        foreach ($values as $value) {
            $clean = $this->cleanText($value);

            if ($clean !== null) {
                return $clean;
            }
        }

        return null;
    }

    private function cleanText($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return preg_replace('/\s+/', ' ', $value) ?: null;
    }

    private function normalize($value): string
    {
        $value = strtolower(trim((string) $value));

        if ($value === '') {
            return '';
        }

        return trim(
            preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/', ' ', $value) ?: '') ?: ''
        );
    }
}
