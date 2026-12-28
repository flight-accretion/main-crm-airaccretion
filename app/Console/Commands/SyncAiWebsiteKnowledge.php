<?php

namespace App\Console\Commands;

use App\Models\AiKnowledgeSource;
use App\Models\Product;
use App\Services\AiWebsiteKnowledgeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyncAiWebsiteKnowledge extends Command
{
    protected $signature = 'ai:sync-website-knowledge
        {--product= : CRM product ID}
        {--limit=25 : Maximum products per execution}
        {--force : Ignore next synchronization time}
        {--dry-run : Preview eligible products without changes}';

    protected $description =
        'Synchronize website knowledge for active mapped CRM products.';

    public function handle(
        AiWebsiteKnowledgeSyncService $service
    ): int {
        foreach ([
            'products',
            'ai_knowledge_sources',
            'ai_knowledge_items',
            'ai_knowledge_revisions',
        ] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error('Required table missing: ' . $table);

                return self::FAILURE;
            }
        }

        if (!Schema::hasColumn(
            'products',
            'website_service_type_id'
        )) {
            $this->error('Website product mapping is missing.');

            return self::FAILURE;
        }

        $limit = min(
            100,
            max(1, (int) $this->option('limit'))
        );

        $productId = trim(
            (string) $this->option('product')
        );

        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        $query = Product::query()
            ->where('status', 1)
            ->whereNotNull('website_service_type_id')
            ->where('website_service_type_id', '>', 0);

        if ($productId !== '') {
            $query->whereKey($productId);
        }

        $products = $query
            ->orderBy('id')
            ->get([
                'id',
                'product',
                'status',
                'website_service_type_id',
            ]);

        $sources = AiKnowledgeSource::query()
            ->whereIn(
                'source_key',
                $products->map(fn ($product) =>
                    'website_notes:'
                    . (int) $product->website_service_type_id
                )->all()
            )
            ->get()
            ->keyBy('source_key');

        $eligible = $products
            ->filter(function ($product) use ($sources, $force) {
                $source = $sources->get(
                    'website_notes:'
                    . (int) $product->website_service_type_id
                );

                if (!$source) {
                    return true;
                }

                if (!$source->is_active) {
                    return false;
                }

                return $force
                    || !$source->next_sync_at
                    || $source->next_sync_at->lte(now());
            })
            ->sortBy(function ($product) use ($sources) {
                $source = $sources->get(
                    'website_notes:'
                    . (int) $product->website_service_type_id
                );

                return $source && $source->next_sync_at
                    ? $source->next_sync_at->timestamp
                    : 0;
            })
            ->take($limit)
            ->values();

        if ($dryRun) {
            $this->table(
                ['Product', 'Website Service Type ID'],
                $eligible->map(fn ($product) => [
                    $product->product,
                    $product->website_service_type_id,
                ])->all()
            );

            $this->info(
                'Eligible products: ' . $eligible->count()
            );

            return self::SUCCESS;
        }

        $totals = [
            'eligible' => $eligible->count(),
           'processed' => 0,
            'partial' => 0,
            'failed' => 0,
            'skipped' => 0,
            'created' => 0,
            'changed' => 0,
            'unchanged' => 0,
            'skipped_locations' => 0,
        ];

        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            $this->error(
                'Knowledge synchronization requires PostgreSQL.'
            );

            return self::FAILURE;
        }

        $lockKey = 728413901;

        $lock = $connection->selectOne(
            'SELECT CASE WHEN pg_try_advisory_lock(
                CAST(? AS bigint)
            ) THEN 1 ELSE 0 END AS acquired',
            [$lockKey],
            false
        );

        if ((int) ($lock->acquired ?? 0) !== 1) {
            $this->info(
                'Knowledge synchronization already running.'
            );

            return self::SUCCESS;
        }

        try {
            foreach ($eligible as $product) {
                try {
                    $product->refresh();

                    $source = AiKnowledgeSource::query()
                        ->where(
                            'source_key',
                            'website_notes:'
                            . (int) $product->website_service_type_id
                        )
                        ->first();

                    if (
                        $source
                        && (
                            !$source->is_active
                            || (
                                !$force
                                && $source->next_sync_at
                                && $source->next_sync_at->isFuture()
                            )
                        )
                    ) {
                        $totals['skipped']++;

                        continue;
                    }

                    $result = $service->syncProduct($product);

                    $status = $result['status'] ?? 'failed';

                 if (in_array($status, ['success', 'partial'], true)) {
                $totals['processed']++;

                if ($status === 'partial') {
                    $totals['partial']++;
                }

                        foreach ([
                            'created',
                            'changed',
                            'unchanged',
                        ] as $key) {
                            $totals[$key] +=
                                (int) ($result[$key] ?? 0);
                        }

                        $totals['skipped_locations'] +=
                            (int) ($result['skipped'] ?? 0);

                    } elseif ($status === 'skipped') {
                        $totals['skipped']++;

                    } else {
                        $totals['failed']++;
                    }

                    $this->line(
                        $product->product . ': ' . $status
                    );

                } catch (Throwable $exception) {
                    $totals['failed']++;

                    Log::warning(
                        'AI knowledge product synchronization failed',
                        [
                            'product_id' => $product->id,
                            'exception' => get_class($exception),
                        ]
                    );

                    $this->warn(
                        $product->product . ': failed'
                    );
                }
            }
        } finally {
            $connection->selectOne(
                'SELECT pg_advisory_unlock(
                    CAST(? AS bigint)
                ) AS released',
                [$lockKey],
                false
            );
        }

        $this->info(json_encode(
            $totals,
            JSON_UNESCAPED_UNICODE
        ));

        return (
            $totals['failed'] > 0
            || $totals['partial'] > 0
        )
            ? self::FAILURE
            : self::SUCCESS;
    }
}