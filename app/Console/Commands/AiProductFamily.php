<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\WhatsApp\ProductServiceFamilyService;
use Illuminate\Console\Command;

/**
 * Reviewed Sales AI service family per CRM product.
 *
 *   ai:product-family list
 *   ai:product-family set --product=<id> --family=pilgrimage --by="Owner name"
 *   ai:product-family set --product=<id> --exclude --by="Owner name"
 *   ai:product-family clear --product=<id> --by="Owner name"
 *
 * `list` is read-only. `set` and `clear` change only the four ai_* columns of
 * one product (never its name, status, prices, vendor or assignments) and
 * log the before/after values with the reviewer. --dry-run shows the change
 * without writing it.
 */
class AiProductFamily extends Command
{
    protected $signature = 'ai:product-family
        {action=list : list | set | clear}
        {--product= : CRM product ID (set, clear)}
        {--family= : One of the known service families (set)}
        {--exclude : Never offer this product in service discovery (set)}
        {--by= : Reviewer recorded with the change (set, clear)}
        {--dry-run : Show the change without writing it}';

    protected $description = 'List or set the reviewed Sales AI service family of CRM products.';

    public function handle(ProductServiceFamilyService $families): int
    {
        $action = (string) $this->argument('action');

        if ($action === 'list') {
            return $this->list($families);
        }

        if (!in_array($action, ['set', 'clear'], true)) {
            $this->error('Unknown action. Use list, set or clear.');

            return self::INVALID;
        }

        if (!$families->columnsAvailable()) {
            $this->error('The ai_service_family migration has not been applied to this database.');

            return self::FAILURE;
        }

        $product = Product::query()->find((string) $this->option('product'));
        $by = trim((string) $this->option('by'));

        if (!$product) {
            $this->error('Product not found.');

            return self::FAILURE;
        }

        if ($by === '') {
            $this->error('--by is required: every family decision records its reviewer.');

            return self::INVALID;
        }

        $family = null;
        $discoverable = null;

        if ($action === 'set') {
            $family = trim((string) $this->option('family')) ?: null;
            $discoverable = $this->option('exclude') ? false : null;

            if ($family === null && $discoverable === null) {
                $this->error('Give --family or --exclude.');

                return self::INVALID;
            }

            if ($family !== null && !ProductServiceFamilyService::isKnown($family)) {
                $this->error('Unknown family. Known: '.implode(', ', ProductServiceFamilyService::knownFamilies()));

                return self::INVALID;
            }

            if ($family !== null && $discoverable === false) {
                $this->error('Give either --family or --exclude, not both.');

                return self::INVALID;
            }
        }

        $before = $families->resolve($product);
        $this->line(sprintf('%s: %s (%s) -> %s', $product->product, $before['family'] ?? '-', $before['source'], $discoverable === false ? 'excluded' : ($family ?? 'from name')));

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing written.');

            return self::SUCCESS;
        }

        $families->set($product, $family, $discoverable, $by);
        $this->info('Saved.');

        if ($family !== null && !ProductServiceFamilyService::isEnabled($family)) {
            $this->warn('Family '.$family.' is registered but not enabled yet: the product keeps its name rule until the owner enables it.');
        }

        return self::SUCCESS;
    }

    private function list(ProductServiceFamilyService $families): int
    {
        $columns = array_merge(['id', 'product', 'status'], $families->selectColumns());
        $rows = Product::query()->orderBy('product')->get($columns)->map(function (Product $product) use ($families) {
            $resolved = $families->resolve($product);

            return [
                (string) $product->id,
                mb_substr((string) $product->product, 0, 45),
                (int) $product->status === 1 ? 'active' : 'inactive',
                $resolved['family'] ?? '-',
                $resolved['source'],
            ];
        })->all();

        $this->table(['CRM product ID', 'Product', 'Status', 'Family', 'Source'], $rows);

        if (!$families->columnsAvailable()) {
            $this->warn('Families come from product names only: the ai_service_family migration is not applied here.');
        }

        return self::SUCCESS;
    }
}
