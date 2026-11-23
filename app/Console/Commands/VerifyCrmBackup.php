<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupArchiveProtector;
use Illuminate\Console\Command;

/**
 * Read-only integrity check of a downloaded backup archive against its
 * manifest, for isolated restore rehearsals. It never restores anything.
 */
class VerifyCrmBackup extends Command
{
    protected $signature = 'crm:backup-verify {archive : Path to a downloaded backup ZIP} {--manifest= : Path to the matching manifest JSON}';

    protected $description = 'Verify a CRM backup archive (checksum, decryption, per-entry SHA-256) without restoring it';

    public function handle(BackupArchiveProtector $protector): int
    {
        $archive = (string) $this->argument('archive');
        $manifestPath = (string) $this->option('manifest');

        if (!is_file($archive) || !is_file($manifestPath)) {
            $this->error('Archive or manifest file not found.');
            return self::FAILURE;
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $entry = collect($manifest['archives'] ?? [])->first(fn ($a) => ($a['file'] ?? null) === basename($archive));

        if (!$entry) {
            $this->error('The manifest does not describe this archive.');
            return self::FAILURE;
        }

        if (!hash_equals((string) $entry['sha256'], hash_file('sha256', $archive))) {
            $this->error('Archive SHA-256 does not match the manifest (corrupted or altered).');
            return self::FAILURE;
        }

        try {
            $result = $protector->inspect($archive, !empty($manifest['encrypted']) ? $protector->passphrase() : '');
        } catch (\Throwable $e) {
            $this->error('Archive could not be decrypted or read: ' . $e->getMessage());
            return self::FAILURE;
        }

        if ($result['entries'] !== (int) $entry['entries'] || $result['sha256'] !== $entry['entry_sha256']) {
            $this->error('Archive contents do not match the manifest.');
            return self::FAILURE;
        }

        if (!empty($manifest['database_sql_sha256']) && str_contains(basename($archive), '_database_')
            && !in_array($manifest['database_sql_sha256'], $result['sha256'], true)) {
            $this->error('Database dump checksum does not match the manifest.');
            return self::FAILURE;
        }

        $this->info('Backup archive verified: ' . $result['entries'] . ' entries match the manifest.');
        return self::SUCCESS;
    }
}
