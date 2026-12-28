<?php

namespace App\Services\Knowledge;

use App\Models\AiKnowledgeItem;

/**
 * Deterministic mapping of an n8n knowledge item to CRM/website identifiers.
 *
 * Order: identifiers supplied by n8n (verified against the website index),
 * then the exact canonical page URL. Service and product names and the city
 * are never used to decide a mapping (they are ambiguous); ambiguous and
 * conflicting candidates are reported, never resolved by guessing.
 *
 * Scope levels: company (global), service (website service type), location
 * (service type in one website location), product (one website service product).
 */
class KnowledgeProductResolver
{
    private WebsiteCatalogIndex $index;

    public function __construct(WebsiteCatalogIndex $index)
    {
        $this->index = $index;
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
