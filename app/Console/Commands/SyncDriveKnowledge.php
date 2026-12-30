<?php

namespace App\Console\Commands;

use App\Services\Knowledge\DriveKnowledgeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Imports new/changed n8n website knowledge from the Google Drive staging
 * folder. Background only; never part of a customer conversation.
 */
class SyncDriveKnowledge extends Command
{
    /** PostgreSQL advisory lock key (website sync 728413901, learning 728413902). */
    public const LOCK_KEY = 728413903;

    protected $signature = 'ai:sync-drive-knowledge
        {--file= : Process only this Drive file name}
        {--force : Re-download and re-apply files whose MD5 is unchanged}
        {--remap : Apply current product mappings to already imported items (no Drive request)}
        {--dry-run : Download and validate without writing; with --remap, show the result and roll it back}';

    protected $description = 'Import verified n8n website knowledge from Google Drive (read-only, incremental).';

    public function handle(DriveKnowledgeSyncService $service): int
    {
        foreach (['ai_knowledge_sources', 'ai_knowledge_items', 'ai_knowledge_revisions', 'ai_knowledge_sync_runs'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error('Required table missing: '.$table);

                return self::FAILURE;
            }
        }

        $connection = DB::connection();
        $pgsql = $connection->getDriverName() === 'pgsql';
        $cacheLock = null;

        if ($pgsql) {
            $lock = $connection->selectOne('SELECT CASE WHEN pg_try_advisory_lock(CAST(? AS bigint)) THEN 1 ELSE 0 END AS acquired', [self::LOCK_KEY]);

            if ((int) ($lock->acquired ?? 0) !== 1) {
                $this->info('Drive knowledge synchronization already running.');

                return self::SUCCESS;
            }
        } else {
            $cacheLock = Cache::lock('ai:sync-drive-knowledge', 1800);

            if (!$cacheLock->get()) {
                $this->info('Drive knowledge synchronization already running.');

                return self::SUCCESS;
            }
        }

        try {
            if ($this->option('remap')) {
                $dryRun = (bool) $this->option('dry-run');
                $this->info(json_encode(['status' => $dryRun ? 'dry_run' : 'success'] + $service->remapStored(null, $dryRun), JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            $result = $service->run(
                (bool) $this->option('force'),
                $this->option('file') !== null ? (string) $this->option('file') : null,
                (bool) $this->option('dry-run')
            );
        } finally {
            if ($pgsql) {
                $connection->selectOne('SELECT pg_advisory_unlock(CAST(? AS bigint)) AS released', [self::LOCK_KEY]);
            } else {
                optional($cacheLock)->release();
            }
        }

        $this->info(json_encode(['status' => $result['status']] + $result['counts'], JSON_UNESCAPED_SLASHES));

        return in_array($result['status'], ['success', 'dry_run'], true) ? self::SUCCESS : self::FAILURE;
    }
}
