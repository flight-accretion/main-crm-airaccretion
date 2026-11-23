<?php

namespace App\Services\Backup;

use RuntimeException;
use ZipArchive;

/**
 * Encryption, integrity verification and business-document archiving for
 * crm:backup-daily. The passphrase comes from configuration only and is never
 * written into an archive, manifest or log.
 */
class BackupArchiveProtector
{
    public function passphrase(): string
    {
        return trim((string) config('crm_backup.encryption_password', ''));
    }

    public function isEncryptionAvailable(): bool
    {
        return defined('ZipArchive::EM_AES_256')
            && (!method_exists(ZipArchive::class, 'isEncryptionMethodSupported')
                || ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true));
    }

    /** Re-write every entry of an existing ZIP with AES-256 encryption. */
    public function encrypt(string $zipPath, string $passphrase): void
    {
        if ($passphrase === '' || !$this->isEncryptionAvailable()) {
            throw new RuntimeException('AES-256 ZIP encryption is not available.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Unable to open backup archive for encryption.');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (!$zip->setEncryptionIndex($i, ZipArchive::EM_AES_256, $passphrase)) {
                $zip->close();
                throw new RuntimeException('Unable to encrypt backup archive entry.');
            }
        }

        if (!$zip->close()) {
            throw new RuntimeException('Unable to finalize encrypted backup archive.');
        }
    }

    /**
     * Archive persistent business documents (receipts, invoice PDFs and
     * versions, uploads). Excluded prefixes are relative to $root.
     */
    public function createDirectoryZip(string $root, string $target, array $excludedPrefixes): int
    {
        $root = realpath($root);
        if (!$root || !is_dir($root)) {
            throw new RuntimeException('Storage directory for backup does not exist.');
        }

        $excluded = array_map(fn ($p) => trim(str_replace('\\', '/', $p), '/') . '/', array_filter($excludedPrefixes));

        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create storage ZIP.');
        }

        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            function (\SplFileInfo $file) use ($root, $excluded): bool {
                if ($file->isLink()) {
                    return false;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                foreach ($excluded as $prefix) {
                    if ($relative . '/' === $prefix || str_starts_with($relative . '/', $prefix)) {
                        return false;
                    }
                }
                return true;
            }
        );

        $count = 0;
        foreach (new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::LEAVES_ONLY) as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (!$zip->addFile($file->getPathname(), $relative)) {
                $zip->close();
                throw new RuntimeException('Unable to add document to storage ZIP.');
            }
            $count++;
        }

        if (!$zip->close() && $count > 0) {
            throw new RuntimeException('Unable to finalize storage ZIP.');
        }

        return $count;
    }

    /**
     * Open the archive (decrypting when a passphrase is given), check its
     * structure and read every entry. Returns entry count and per-entry SHA-256.
     */
    public function inspect(string $zipPath, string $passphrase = ''): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Backup archive failed the ZIP consistency check.');
        }
        if ($passphrase !== '') {
            $zip->setPassword($passphrase);
        }

        $hashes = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $expectedSize = (int) ($zip->statIndex($i)['size'] ?? -1);
            $stream = $zip->getStream($name);
            if ($stream === false) {
                $zip->close();
                throw new RuntimeException('Backup archive entry cannot be read (wrong passphrase or damage).');
            }
            // Streamed, so large dumps and document archives are not loaded into memory.
            $context = hash_init('sha256');
            $read = 0;
            while (!feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $read += strlen($chunk);
                hash_update($context, $chunk);
            }
            fclose($stream);
            if ($read !== $expectedSize) {
                $zip->close();
                throw new RuntimeException('Backup archive entry failed decryption or integrity check.');
            }
            $hashes[$name] = hash_final($context);
        }
        $zip->close();

        return ['entries' => count($hashes), 'sha256' => $hashes];
    }
}
