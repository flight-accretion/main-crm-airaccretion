<?php

namespace App\Console\Commands;

use App\Services\MetaCatalog\MetaCatalogSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only Meta Catalog synchronization (Graph API GET only).
 */
class SyncMetaCatalog extends Command
{
    /** PostgreSQL advisory lock key (Drive knowledge sync uses 728413903). */
    public const LOCK_KEY = 728413904;

    protected $signature = 'meta:sync-catalog';

    protected $description = 'Synchronize the Meta Catalog into the read-only CRM reference index (GET only).';

    public function handle(MetaCatalogSyncService $service): int
    {
        foreach (['meta_catalog_products', 'meta_catalog_sync_runs'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error('Required table missing: '.$table);

                return self::FAILURE;
            }
        }

        $connection = DB::connection();
        $pgsql = $connection->getDriverName() === 'pgsql';
        $cacheLock = $pgsql ? null : Cache::lock('meta:sync-catalog', 1800);

        if ($pgsql) {
            $lock = $connection->selectOne('SELECT CASE WHEN pg_try_advisory_lock(CAST(? AS bigint)) THEN 1 ELSE 0 END AS acquired', [self::LOCK_KEY]);

            if ((int) ($lock->acquired ?? 0) !== 1) {
                $this->info('Meta Catalog synchronization already running.');

                return self::SUCCESS;
            }
        } elseif (!$cacheLock->get()) {
            $this->info('Meta Catalog synchronization already running.');

            return self::SUCCESS;
        }

        try {
            $result = $service->run();
        } finally {
            $pgsql
                ? $connection->selectOne('SELECT pg_advisory_unlock(CAST(? AS bigint)) AS released', [self::LOCK_KEY])
                : $cacheLock->release();
        }

        $this->info(json_encode($result, JSON_UNESCAPED_SLASHES));

        return ($result['status'] ?? '') === 'complete' ? self::SUCCESS : self::FAILURE;
    }
}
