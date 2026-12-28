<?php

namespace App\Services\MetaCatalog;

use App\Models\MetaCatalogProduct;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Read-only synchronization of the Meta Catalog into meta_catalog_products.
 *
 * - Identity: (catalog_id, retailer_id). Idempotent: unchanged items only get
 *   last_seen_at.
 * - An item is marked not present only after a COMPLETE run (all pages fetched
 *   without error and unique count >= product_count). Failed or incomplete
 *   runs never deactivate anything; the last valid snapshot stays.
 * - Mapping is recomputed only when the website index is available.
 * - Never called during customer conversations.
 */
class MetaCatalogSyncService
{
    private MetaGraphCatalogClient $client;

    private CatalogProductMapper $mapper;

    public function __construct(MetaGraphCatalogClient $client, CatalogProductMapper $mapper)
    {
        $this->client = $client;
        $this->mapper = $mapper;
    }

    public function run(): array
    {
        $catalogId = trim((string) config('meta_catalog.catalog_id'));

        if ($catalogId === '') {
            return ['status' => 'not_configured'];
        }

        $runId = (string) Str::uuid();
        $startedAt = now();
        DB::table('meta_catalog_sync_runs')->insert([
            'id' => $runId, 'catalog_id' => $catalogId, 'status' => 'running',
            'started_at' => $startedAt, 'created_at' => $startedAt, 'updated_at' => $startedAt,
        ]);

        $counts = ['expected' => null, 'fetched' => 0, 'unique' => 0, 'pages' => 0, 'created' => 0, 'changed' => 0, 'unchanged' => 0, 'invalid' => 0, 'duplicate_retailer_ids' => 0, 'marked_absent' => 0];
        $error = null;
        $seen = [];

        try {
            $info = $this->client->catalogInfo($catalogId);

            if ((string) ($info['id'] ?? '') !== $catalogId) {
                throw new MetaCatalogException('catalog_mismatch', 'Meta returned a different catalog.');
            }

            $counts['expected'] = isset($info['product_count']) ? (int) $info['product_count'] : null;
            $after = null;
            $maxPages = max(1, (int) config('meta_catalog.max_pages', 100));

            do {
                $page = $this->client->productsPage($catalogId, $after);
                $counts['pages']++;

                foreach ($page['data'] as $raw) {
                    $counts['fetched']++;
                    $retailerId = is_scalar($raw['retailer_id'] ?? null) ? trim((string) $raw['retailer_id']) : '';

                    if ($retailerId === '' || mb_strlen($retailerId) > 191) {
                        $counts['invalid']++;

                        continue;
                    }

                    if (isset($seen[$retailerId])) {
                        $counts['duplicate_retailer_ids']++;

                        continue;
                    }

                    $seen[$retailerId] = true;
                    $counts[$this->upsert($catalogId, $retailerId, $raw, $runId)]++;
                }

                $after = $page['after'];

                if ($after !== null && $counts['pages'] >= $maxPages) {
                    throw new MetaCatalogException('page_limit', 'Catalog pagination exceeded the page limit.');
                }
            } while ($after !== null);
        } catch (MetaCatalogException $exception) {
            $error = $exception->errorCode();
        } catch (Throwable $exception) {
            $error = 'sync_failed';
            Log::warning('crm.meta_catalog.sync_failed', ['exception' => get_class($exception)]);
        }

        $counts['unique'] = count($seen);
        $complete = $error === null
            && $counts['expected'] !== null
            && $counts['unique'] >= $counts['expected']
            && $counts['duplicate_retailer_ids'] === 0;

        if ($complete) {
            $counts['marked_absent'] = MetaCatalogProduct::query()
                ->where('catalog_id', $catalogId)
                ->where('is_present', true)
                ->where(fn ($query) => $query->whereNull('last_seen_run_id')->orWhere('last_seen_run_id', '!=', $runId))
                ->update(['is_present' => false, 'updated_at' => now()]);
        }

        $mapping = $this->remap($catalogId);
        $status = $error !== null ? 'failed' : ($complete ? 'complete' : 'incomplete');

        DB::table('meta_catalog_sync_runs')->where('id', $runId)->update([
            'status' => $status,
            'expected_count' => $counts['expected'],
            'fetched_count' => $counts['fetched'],
            'unique_count' => $counts['unique'],
            'pages' => $counts['pages'],
            'error_code' => $error,
            'diagnostics' => json_encode(['counts' => $counts, 'mapping' => $mapping]),
            'finished_at' => now(),
            'updated_at' => now(),
        ]);

        return ['status' => $status, 'error' => $error, 'counts' => $counts, 'mapping' => $mapping];
    }

    private function upsert(string $catalogId, string $retailerId, array $raw, string $runId): string
    {
        $price = CatalogPrice::parse(is_scalar($raw['price'] ?? null) ? (string) $raw['price'] : null, $raw['currency'] ?? null);
        $salePrice = CatalogPrice::parse(is_scalar($raw['sale_price'] ?? null) ? (string) $raw['sale_price'] : null, $raw['currency'] ?? null);
        $text = fn ($key, $limit = 255) => is_scalar($raw[$key] ?? null) && trim((string) $raw[$key]) !== '' ? mb_substr(trim((string) $raw[$key]), 0, $limit) : null;
        $labels = [];

        foreach (range(0, 4) as $index) {
            $value = $text('custom_label_'.$index);
            $value !== null && $labels['custom_label_'.$index] = $value;
        }

        $attributes = [
            'meta_product_id' => $text('id', 64),
            'name' => $text('name'),
            'description' => $text('description', 5000),
            'price_minor' => $price['minor'] ?? null,
            'sale_price_minor' => $salePrice['minor'] ?? null,
            'currency' => $price['currency'] ?? ($salePrice['currency'] ?? null),
            'price_raw' => $text('price', 64),
            'sale_price_raw' => $text('sale_price', 64),
            'availability' => $text('availability', 40),
            'visibility' => $text('visibility', 40),
            'review_status' => $text('review_status', 40),
            'url' => $text('url', 2000),
            'image_url' => $text('image_url', 2000),
            'brand' => $text('brand'),
            'category' => $text('category'),
            'product_type' => $text('product_type'),
            'custom_labels' => $labels ?: null,
        ];
        $hash = hash('sha256', json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return DB::transaction(function () use ($catalogId, $retailerId, $attributes, $hash, $runId) {
            $existing = MetaCatalogProduct::query()
                ->where('catalog_id', $catalogId)
                ->where('retailer_id', $retailerId)
                ->lockForUpdate()
                ->first();
            $seen = ['last_seen_at' => now(), 'last_seen_run_id' => $runId, 'is_present' => true];

            if (!$existing) {
                MetaCatalogProduct::query()->create(array_merge($attributes, $seen, [
                    'catalog_id' => $catalogId,
                    'retailer_id' => $retailerId,
                    'content_hash' => $hash,
                    'first_seen_at' => now(),
                ]));

                return 'created';
            }

            if ($existing->content_hash === $hash) {
                $existing->forceFill($seen)->save();

                return 'unchanged';
            }

            $existing->forceFill(array_merge($attributes, $seen, ['content_hash' => $hash]))->save();

            return 'changed';
        }, 3);
    }

    private function remap(string $catalogId): array
    {
        // The mapper's own index instance: one website API round per run.
        $index = $this->mapper->index();

        try {
            $entries = $index->entries();
        } catch (Throwable $exception) {
            $entries = [];
        }

        $diagnostics = $index->diagnostics();

        // Without a usable website index every website-derived mapping is kept
        // as is. Only items that are unmapped, or were mapped by the URL folder
        // rule itself, are (re)mapped by that owner-confirmed rule.
        if ($entries === [] || !empty($diagnostics['unavailable_types'])) {
            $folderCounts = [];

            MetaCatalogProduct::query()->where('catalog_id', $catalogId)->where('is_present', true)->orderBy('retailer_id')
                ->get()
                ->each(function (MetaCatalogProduct $product) use (&$folderCounts) {
                    $notes = (array) $product->mapping_notes;
                    $folderMapped = $notes !== [] && preg_grep('/^url_folder_map/', $notes) !== [];

                    if (!in_array($product->mapping_status, [null, '', MetaCatalogProduct::MAPPING_UNMAPPED], true) && !$folderMapped) {
                        return;
                    }

                    $mapping = $this->mapper->mapByUrlFolder($product);

                    if ($mapping === null) {
                        return;
                    }

                    $product->forceFill($mapping + ['mapped_at' => now()])->save();
                    $folderCounts[$mapping['mapping_status']] = ($folderCounts[$mapping['mapping_status']] ?? 0) + 1;
                });

            return ['status' => 'index_unavailable', 'diagnostics' => $diagnostics, 'url_folder_counts' => $folderCounts];
        }

        $counts = [];

        MetaCatalogProduct::query()->where('catalog_id', $catalogId)->where('is_present', true)->orderBy('retailer_id')
            ->get()
            ->each(function (MetaCatalogProduct $product) use (&$counts) {
                $mapping = $this->mapper->map($product);
                $product->forceFill($mapping + ['mapped_at' => now()])->save();
                $counts[$mapping['mapping_status']] = ($counts[$mapping['mapping_status']] ?? 0) + 1;
            });

        return ['status' => 'mapped', 'counts' => $counts, 'capped_types' => $diagnostics['capped_types'] ?? []];
    }
}
