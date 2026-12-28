<?php

namespace Tests\Support\Knowledge;

use App\Services\Knowledge\KnowledgeDriveClient;
use App\Services\Knowledge\KnowledgeDriveException;

/**
 * In-memory Drive folder for tests: no network. Files keep a stable Drive ID
 * per name; MD5 changes with content exactly like Drive's md5Checksum.
 */
class FakeKnowledgeDriveClient implements KnowledgeDriveClient
{
    /** @var array<string, array{id: string, name: string, body: string, mime_type: string, modified_at: string}> */
    public array $files = [];

    public int $downloads = 0;

    public ?string $listError = null;

    /** @var array<string, string> file name => error code */
    public array $downloadErrors = [];

    /** @var array<int, string> */
    public array $requestedFolders = [];

    public function put(string $name, string $body, string $mimeType = 'application/json'): void
    {
        $this->files[$name] = [
            'id' => $this->files[$name]['id'] ?? 'drv_'.substr(hash('sha256', $name), 0, 24),
            'name' => $name,
            'body' => $body,
            'mime_type' => $mimeType,
            'modified_at' => now()->toIso8601String(),
        ];
    }

    public function remove(string $name): void
    {
        unset($this->files[$name]);
    }

    public function listFolder(string $folderId): array
    {
        $this->requestedFolders[] = $folderId;

        if ($this->listError !== null) {
            throw new KnowledgeDriveException($this->listError, 'Listing failed.');
        }

        return array_values(array_map(fn ($file) => [
            'id' => $file['id'],
            'name' => $file['name'],
            'mime_type' => $file['mime_type'],
            'size' => strlen($file['body']),
            'md5' => md5($file['body']),
            'modified_at' => $file['modified_at'],
        ], $this->files));
    }

    public function download(string $fileId, string $expectedMd5, int $maxBytes): string
    {
        foreach ($this->files as $file) {
            if ($file['id'] !== $fileId) {
                continue;
            }

            if (isset($this->downloadErrors[$file['name']])) {
                throw new KnowledgeDriveException($this->downloadErrors[$file['name']], 'Download failed.');
            }

            $this->downloads++;

            if (!hash_equals($expectedMd5, md5($file['body']))) {
                throw new KnowledgeDriveException('checksum_mismatch', 'Checksum mismatch.');
            }

            return $file['body'];
        }

        throw new KnowledgeDriveException('not_found', 'File not found.');
    }
}
