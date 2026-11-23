<?php

namespace Tests\Feature;

use App\Console\Commands\BackupCrm;
use App\Services\Backup\GoogleDriveBackupUploader;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * Phase 2B backup protections, with an isolated fake Google Drive and a fake
 * database dump. No real storage, database dump or upload is touched.
 */
class BackupProtectionTest extends TestCase
{
    private const PASSWORD = 'Backup-Test-Passphrase-5vQ8';
    private string $sandbox;
    private string $drive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/crm-backup-test-' . Str::random(8);
        $this->drive = $this->sandbox . '/drive';
        foreach (['code', 'storage/invoice-versions', 'storage/public/receipts', 'storage/private/crm-backups/old', 'tmp', 'drive', 'laravel-storage/framework'] as $dir) {
            mkdir($this->sandbox . '/' . $dir, 0777, true);
        }
        // Isolate the backup lock (storage/framework/crm-backup.lock) from any other run.
        $this->app->useStoragePath($this->sandbox . '/laravel-storage');
        file_put_contents($this->sandbox . '/code/artisan', '<?php // code');
        file_put_contents($this->sandbox . '/code/.env', 'APP_KEY=base64:never-in-plain-archives');
        file_put_contents($this->sandbox . '/storage/invoice-versions/INV-1-v1.pdf', '%PDF-1.4 invoice v1');
        file_put_contents($this->sandbox . '/storage/public/receipts/payment.jpg', 'receipt-bytes');
        file_put_contents($this->sandbox . '/storage/private/crm-backups/old/previous.zip', 'previous backup');

        config([
            'crm_backup.enabled' => true,
            'crm_backup.temp_dir' => $this->sandbox . '/tmp',
            'crm_backup.code_root' => $this->sandbox . '/code',
            'crm_backup.storage_root' => $this->sandbox . '/storage',
            'crm_backup.storage_exclude' => ['private/crm-backups'],
            'crm_backup.include_storage' => true,
            'crm_backup.include_env' => true,
            'crm_backup.encryption_password' => self::PASSWORD,
            'crm_backup.require_encryption' => false,
            'crm_backup.delete_local_after_upload' => true,
            'services.google_drive_backup.db_folder_id' => 'db-folder',
            'services.google_drive_backup.code_folder_id' => 'code-folder',
            'services.google_drive_backup.storage_folder_id' => 'storage-folder',
        ]);

        $drive = $this->drive;
        $this->app->instance(GoogleDriveBackupUploader::class, new class($drive) extends GoogleDriveBackupUploader {
            public function __construct(private string $drive) {}
            public function uploadAndVerify(string $localPath, string $remoteName, string $folderId, string $mimeType): array
            {
                @mkdir($this->drive . '/' . $folderId, 0777, true);
                copy($localPath, $this->drive . '/' . $folderId . '/' . $remoteName);
                return ['id' => 'fake-' . md5($remoteName), 'name' => $remoteName, 'size' => filesize($localPath), 'md5' => md5_file($localPath)];
            }
        });
        $this->app->bind(BackupCrm::class, FakeDumpBackupCrm::class);
    }

    protected function tearDown(): void
    {
        $this->app->make('files')->deleteDirectory($this->sandbox);
        parent::tearDown();
    }

    private function uploaded(string $folder, string $prefix): ?string
    {
        foreach (glob($this->drive . '/' . $folder . '/' . $prefix . '*') ?: [] as $file) return $file;
        return null;
    }

    private function entries(string $zipPath, ?string $password = null): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);
        if ($password !== null) $zip->setPassword($password);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $entries[$name] = $zip->getFromIndex($i);
        }
        $zip->close();
        return $entries;
    }

    public function test_encrypted_backup_includes_business_documents_and_a_verifiable_manifest(): void
    {
        $this->assertSame(0, Artisan::call('crm:backup-daily'), Artisan::output());
        $output = Artisan::output();

        $db = $this->uploaded('db-folder', 'accretion_crm_database_');
        $code = $this->uploaded('code-folder', 'accretion_crm_code_');
        $storage = $this->uploaded('storage-folder', 'accretion_crm_storage_');
        $manifest = $this->uploaded('db-folder', 'accretion_crm_manifest_');
        $this->assertNotNull($db); $this->assertNotNull($code); $this->assertNotNull($storage); $this->assertNotNull($manifest);

        // Encrypted: entries cannot be read without the passphrase, and can with it.
        $this->assertContains(false, $this->entries($db));
        $this->assertStringContainsString('PostgreSQL database dump complete', implode('', $this->entries($db, self::PASSWORD)));

        $docs = $this->entries($storage, self::PASSWORD);
        $this->assertSame('%PDF-1.4 invoice v1', $docs['invoice-versions/INV-1-v1.pdf'] ?? null);
        $this->assertSame('receipt-bytes', $docs['public/receipts/payment.jpg'] ?? null);
        $this->assertArrayNotHasKey('private/crm-backups/old/previous.zip', $docs, 'Earlier backups must not be re-archived.');

        // .env only ever travels inside an encrypted archive.
        $this->assertArrayHasKey('.env', $this->entries($code, self::PASSWORD));

        $data = json_decode(file_get_contents($manifest), true);
        foreach (['database' => $db, 'code' => $code, 'storage' => $storage] as $key => $file) {
            $this->assertSame(hash_file('sha256', $file), $data['archives'][$key]['sha256']);
        }
        $this->assertTrue($data['encrypted']);
        $this->assertStringNotContainsString(self::PASSWORD, file_get_contents($manifest) . $output);

        $this->assertSame(0, Artisan::call('crm:backup-verify', ['archive' => $db, '--manifest' => $manifest]), Artisan::output());
        $this->assertSame(0, Artisan::call('crm:backup-verify', ['archive' => $storage, '--manifest' => $manifest]), Artisan::output());
    }

    public function test_without_a_passphrase_backups_keep_running_but_never_include_env(): void
    {
        config(['crm_backup.encryption_password' => null]);

        $this->assertSame(0, Artisan::call('crm:backup-daily'));
        $this->assertStringContainsString('NOT encrypted', Artisan::output());

        $code = $this->uploaded('code-folder', 'accretion_crm_code_');
        $entries = $this->entries($code);
        $this->assertArrayHasKey('artisan', $entries);
        $this->assertArrayNotHasKey('.env', $entries, '.env must never be placed in an unencrypted archive.');
    }

    public function test_required_encryption_without_a_passphrase_fails_before_any_upload(): void
    {
        config(['crm_backup.encryption_password' => '', 'crm_backup.require_encryption' => true]);

        $this->assertSame(1, Artisan::call('crm:backup-daily'));
        $this->assertSame([], glob($this->drive . '/*/*') ?: []);
    }

    public function test_storage_documents_are_opt_in_to_preserve_existing_behaviour(): void
    {
        config(['crm_backup.include_storage' => false]);

        $this->assertSame(0, Artisan::call('crm:backup-daily'));
        $this->assertStringContainsString('Storage documents are NOT included', Artisan::output());
        $this->assertNull($this->uploaded('storage-folder', 'accretion_crm_storage_'));
    }

    public function test_encryption_failure_prevents_any_upload(): void
    {
        $this->app->instance(\App\Services\Backup\BackupArchiveProtector::class, new class extends \App\Services\Backup\BackupArchiveProtector {
            public function encrypt(string $zipPath, string $passphrase): void
            {
                throw new \RuntimeException('simulated encryption failure');
            }
        });

        $this->assertSame(1, Artisan::call('crm:backup-daily'));
        $this->assertSame([], glob($this->drive . '/*/*') ?: []);
    }

    public function test_manifest_must_belong_to_the_same_backup_run(): void
    {
        \Carbon\Carbon::setTestNow('2026-11-20 02:30:00');
        $this->assertSame(0, Artisan::call('crm:backup-daily'));
        $firstManifest = $this->uploaded('db-folder', 'accretion_crm_manifest_');
        \Carbon\Carbon::setTestNow('2026-11-21 02:30:00');
        $this->assertSame(0, Artisan::call('crm:backup-daily'));
        \Carbon\Carbon::setTestNow();

        $secondDb = glob($this->drive . '/db-folder/accretion_crm_database_2026-11-21*')[0];
        $this->assertSame(1, Artisan::call('crm:backup-verify', ['archive' => $secondDb, '--manifest' => $firstManifest]));
        $this->assertStringContainsString('does not describe this archive', Artisan::output());
    }

    public function test_existing_backups_are_neither_overwritten_nor_deleted(): void
    {
        mkdir($this->drive . '/db-folder', 0777, true);
        file_put_contents($this->drive . '/db-folder/accretion_crm_database_2026-01-01_02-30-00.zip', 'older backup');
        $previousTemp = $this->sandbox . '/tmp/2026-01-01_02-30-00';
        mkdir($previousTemp, 0777, true);
        file_put_contents($previousTemp . '/kept.zip', 'retained after an earlier failure');

        $this->assertSame(0, Artisan::call('crm:backup-daily'));

        $this->assertSame('older backup', file_get_contents($this->drive . '/db-folder/accretion_crm_database_2026-01-01_02-30-00.zip'));
        $this->assertFileExists($previousTemp . '/kept.zip');
        $this->assertCount(2, glob($this->drive . '/db-folder/accretion_crm_database_*'));
    }

    public function test_a_running_backup_lock_prevents_a_second_run(): void
    {
        $handle = fopen(storage_path('framework/crm-backup.lock'), 'c');
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        try {
            $this->assertSame(0, Artisan::call('crm:backup-daily'));
            $this->assertStringContainsString('already running', Artisan::output());
            $this->assertSame([], glob($this->drive . '/*/*') ?: []);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function test_same_second_backup_preserves_business_files_and_previous_artifacts(): void
    {
        \Carbon\Carbon::setTestNow('2026-11-23 02:30:00');
        $stamp = now(config('crm_backup.timezone'))->format('Y-m-d_H-i-s');
        $collision = $this->sandbox.'/tmp/'.$stamp;
        mkdir($collision, 0700, true);
        $document = $collision.'/business-document.pdf';
        file_put_contents($document, 'business document');

        try {
            $this->assertSame(0, Artisan::call('crm:backup-daily'), Artisan::output());
            $this->assertFileExists($document);
            $first = $this->uploaded('db-folder', 'accretion_crm_database_');
            $firstHash = hash_file('sha256', $first);

            $this->assertSame(0, Artisan::call('crm:backup-daily'), Artisan::output());
            $this->assertCount(2, glob($this->drive.'/db-folder/accretion_crm_database_*'));
            $this->assertCount(2, glob($this->drive.'/db-folder/accretion_crm_manifest_*'));
            $this->assertSame($firstHash, hash_file('sha256', $first));
            $this->assertSame('business document', file_get_contents($document));
            $this->assertSame('receipt-bytes', file_get_contents($this->sandbox.'/storage/public/receipts/payment.jpg'));
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_verify_detects_tampering_and_wrong_passphrase(): void
    {
        $this->assertSame(0, Artisan::call('crm:backup-daily'));
        $db = $this->uploaded('db-folder', 'accretion_crm_database_');
        $manifest = $this->uploaded('db-folder', 'accretion_crm_manifest_');

        config(['crm_backup.encryption_password' => 'wrong-passphrase-123']);
        $this->assertSame(1, Artisan::call('crm:backup-verify', ['archive' => $db, '--manifest' => $manifest]));

        config(['crm_backup.encryption_password' => self::PASSWORD]);
        $bytes = file_get_contents($db);
        $bytes[intdiv(strlen($bytes), 2)] = chr(ord($bytes[intdiv(strlen($bytes), 2)]) ^ 0xFF);
        file_put_contents($db, $bytes);
        $this->assertSame(1, Artisan::call('crm:backup-verify', ['archive' => $db, '--manifest' => $manifest]));
    }
}

/** Test double: writes a fake PostgreSQL dump instead of running pg_dump. */
class FakeDumpBackupCrm extends BackupCrm
{
    protected function createDatabaseDump(string $target): void
    {
        file_put_contents($target, "-- PostgreSQL database dump\nSELECT 1;\n-- PostgreSQL database dump complete\n");
    }
}
