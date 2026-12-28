<?php

namespace App\Console\Commands;

use App\Models\MetaCatalogProduct;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only report of Meta Catalog mapping coverage: totals, matched,
 * unmatched, ambiguous, conflicting, duplicate, unavailable and
 * price-conflict items, with the last verified sync. No customer data.
 */
class MetaCatalogMappingReport extends Command
{
    protected $signature = 'meta:catalog-mapping-report
        {--status= : Only this mapping status (mapped, unmapped, ambiguous, conflict)}
        {--csv= : Write the full list to this CSV path}';

    protected $description = 'Report Meta Catalog to website/CRM mapping coverage (read-only).';

    public function handle(): int
    {
        if (!Schema::hasTable('meta_catalog_products')) {
            $this->error('meta_catalog_products is not migrated.');

            return self::FAILURE;
        }

        $query = MetaCatalogProduct::query()->orderBy('mapping_status')->orderBy('retailer_id');

        if ($this->option('status')) {
            $query->where('mapping_status', (string) $this->option('status'));
        }

        $items = $query->get();
        $summary = ['total_catalog_products' => $items->count()];
        $summary += $items->groupBy('mapping_status')->map->count()->all();
        $summary['price_conflict'] = $items->where('price_conflict', true)->count();
        $summary['not_present'] = $items->where('is_present', false)->count();
        $summary['disabled_or_unavailable'] = $items->filter(fn (MetaCatalogProduct $item) => $this->unavailable($item))->count();
        $duplicates = $this->duplicateMappings($items);
        $summary['duplicate_mappings'] = $duplicates->count();
        $summary['last_item_seen_at'] = optional($items->max('last_seen_at'))->toDateTimeString() ?? '-';
        $summary['last_complete_sync_at'] = Schema::hasTable('meta_catalog_sync_runs')
            ? (string) (DB::table('meta_catalog_sync_runs')->where('status', 'complete')->max('finished_at') ?? '-')
            : '-';

        $this->table(['Measure', 'Items'], collect($summary)->map(fn ($count, $key) => [$key, $count])->values()->all());

        $rows = $items->map(fn (MetaCatalogProduct $item) => [
            $item->retailer_id,
            mb_substr((string) $item->name, 0, 50),
            $item->mapping_status,
            $item->price_conflict ? 'yes' : '',
            $item->is_present ? 'yes' : 'no',
            $item->website_service_type_id,
            $item->website_service_product_id,
            $item->product_id,
            implode(';', (array) $item->mapping_notes),
            $duplicates->contains($item->id) ? 'yes' : '',
            $this->unavailable($item) ? 'yes' : '',
            (string) $item->meta_product_id,
            optional($item->last_seen_at)->toDateTimeString(),
        ]);

        $headers = ['retailer_id', 'name', 'mapping', 'price_conflict', 'present', 'website_service_type_id', 'website_service_product_id', 'crm_product_id', 'notes', 'duplicate', 'unavailable', 'meta_product_id', 'last_seen_at'];

        if ($this->option('csv')) {
            $handle = fopen((string) $this->option('csv'), 'w');
            fputcsv($handle, $headers);
            $rows->each(fn ($row) => fputcsv($handle, $row));
            fclose($handle);
            $this->info('Written: '.$this->option('csv'));
        } else {
            $this->table($headers, $rows->reject(fn ($row) => $row[2] === MetaCatalogProduct::MAPPING_MAPPED && $row[3] === '' && $row[9] === '' && $row[10] === '')->values()->all());
        }

        return self::SUCCESS;
    }
    private function unavailable(MetaCatalogProduct $item): bool
    {
        return !$item->is_present
            || mb_strtolower(trim((string) $item->availability)) !== 'in stock'
            || !in_array(mb_strtolower(trim((string) ($item->visibility ?? 'published'))), ['published', ''], true)
            || mb_strtolower(trim((string) $item->review_status)) === 'rejected';
    }

    /**
     * Mapped items that share one website product and location: more than
     * one card for the same product, so a person decides which to keep.
     */
    private function duplicateMappings($items)
    {
        return $items
            ->filter(fn (MetaCatalogProduct $item) => $item->mapping_status === MetaCatalogProduct::MAPPING_MAPPED && $item->website_service_product_id)
            ->groupBy(fn (MetaCatalogProduct $item) => $item->website_service_product_id.'|'.$item->website_location_id)
            ->filter(fn ($group) => $group->count() > 1)
            ->flatten()
            ->pluck('id');
    }
}
