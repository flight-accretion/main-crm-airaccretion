<?php

namespace App\Services\Knowledge;

/**
 * Read-only access to the n8n knowledge staging folder.
 */
interface KnowledgeDriveClient
{
    /**
     * Every non-trashed file in the folder, across all pages.
     *
     * @return array<int, array{id: string, name: string, mime_type: string, size: ?int, md5: ?string, modified_at: ?string}>
     *
     * @throws KnowledgeDriveException when listing fails or is incomplete
     */
    public function listFolder(string $folderId): array;

    /**
     * Download one file. Must refuse files above $maxBytes and verify the MD5.
     *
     * @throws KnowledgeDriveException
     */
    public function download(string $fileId, string $expectedMd5, int $maxBytes): string;
}
