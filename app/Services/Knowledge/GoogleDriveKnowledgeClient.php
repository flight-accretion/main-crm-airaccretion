<?php

namespace App\Services\Knowledge;

use Google\Client;
use Google\Service\Drive;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/**
 * Google Drive reader for the knowledge folder. Uses its own OAuth client
 * (GOOGLE_DRIVE_KNOWLEDGE_*) with only the drive.readonly scope and shares
 * nothing with GoogleDriveBackupUploader. Only list and download (GET) calls
 * exist here. Never called during customer conversations.
 */
class GoogleDriveKnowledgeClient implements KnowledgeDriveClient
{
    private ?Client $client = null;

    public function listFolder(string $folderId): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{10,}$/', $folderId)) {
            throw new KnowledgeDriveException('invalid_folder', 'Knowledge folder ID is invalid.');
        }

        $drive = new Drive($this->client());
        $files = [];
        $pageToken = null;
        $pages = 0;

        do {
            $response = $this->withRetries(fn () => $drive->files->listFiles([
                'q' => sprintf("'%s' in parents and trashed = false", $folderId),
                'pageSize' => 100,
                'pageToken' => $pageToken,
                'orderBy' => 'name',
                'fields' => 'nextPageToken, files(id,name,mimeType,size,md5Checksum,modifiedTime)',
                'supportsAllDrives' => true,
                'includeItemsFromAllDrives' => true,
            ]));

            foreach ($response->getFiles() as $file) {
                $files[] = [
                    'id' => (string) $file->getId(),
                    'name' => (string) $file->getName(),
                    'mime_type' => (string) $file->getMimeType(),
                    'size' => $file->getSize() !== null ? (int) $file->getSize() : null,
                    'md5' => $file->getMd5Checksum() ?: null,
                    'modified_at' => $file->getModifiedTime() ?: null,
                ];
            }

            $pageToken = $response->getNextPageToken();
            $pages++;

            if ($pages > 1000) {
                throw new KnowledgeDriveException('pagination_runaway', 'Drive listing exceeded the page limit.');
            }
        } while ($pageToken);

        return $files;
    }

    public function download(string $fileId, string $expectedMd5, int $maxBytes): string
    {
        $http = $this->client()->authorize();
        $timeout = max(5, (int) config('ai_knowledge.drive.timeout_seconds', 20));

        $response = $this->withRetries(fn () => $http->request(
            'GET',
            'https://www.googleapis.com/drive/v3/files/'.rawurlencode($fileId),
            [
                'query' => ['alt' => 'media', 'supportsAllDrives' => 'true'],
                'timeout' => $timeout,
                'connect_timeout' => min(10, $timeout),
                'stream' => true,
            ]
        ));

        $stream = $response->getBody();
        $body = '';

        while (!$stream->eof()) {
            $body .= $stream->read(65536);

            if (strlen($body) > $maxBytes) {
                throw new KnowledgeDriveException('file_too_large', 'Knowledge document exceeds the size limit.');
            }
        }

        if (!hash_equals(strtolower($expectedMd5), md5($body))) {
            throw new KnowledgeDriveException('checksum_mismatch', 'Knowledge document checksum mismatch.');
        }

        return $body;
    }

    private function client(): Client
    {
        if ($this->client) {
            return $this->client;
        }

        $clientId = trim((string) config('ai_knowledge.drive.client_id'));
        $clientSecret = trim((string) config('ai_knowledge.drive.client_secret'));
        $refreshToken = trim((string) config('ai_knowledge.drive.refresh_token'));

        if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
            throw new KnowledgeDriveException('credentials_missing', 'Google Drive knowledge credentials are not configured.');
        }

        $client = new Client();
        $client->setApplicationName('Accretion CRM Knowledge Sync');
        $client->setClientId($clientId);
        $client->setClientSecret($clientSecret);
        $client->setScopes([Drive::DRIVE_READONLY]);
        $client->setAccessType('offline');

        try {
            $token = $client->fetchAccessTokenWithRefreshToken($refreshToken);
        } catch (Throwable $exception) {
            throw new KnowledgeDriveException('auth_failed', 'Google Drive knowledge authentication failed.');
        }

        if (!is_array($token) || !empty($token['error']) || empty($token['access_token'])) {
            throw new KnowledgeDriveException('auth_failed', 'Google Drive knowledge authentication failed.');
        }

        return $this->client = $client;
    }

    /**
     * Bounded retries with backoff on rate limits and server errors only.
     */
    private function withRetries(callable $call)
    {
        $attempts = max(1, (int) config('ai_knowledge.drive.retries', 3));

        for ($attempt = 1; ; $attempt++) {
            try {
                return $call();
            } catch (KnowledgeDriveException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                $status = $this->statusOf($exception);
                $retryable = $status === 429 || ($status >= 500 && $status < 600) || $status === 0;

                if (!$retryable || $attempt >= $attempts) {
                    throw new KnowledgeDriveException(
                        $status === 404 ? 'not_found' : ($status === 401 || $status === 403 ? 'access_denied' : 'request_failed'),
                        'Google Drive knowledge request failed (HTTP '.$status.').'
                    );
                }

                usleep((int) (250000 * (2 ** ($attempt - 1))));
            }
        }
    }

    private function statusOf(Throwable $exception): int
    {
        if ($exception instanceof \Google\Service\Exception) {
            return (int) $exception->getCode();
        }

        if ($exception instanceof RequestException && $exception->getResponse()) {
            return $exception->getResponse()->getStatusCode();
        }

        return 0;
    }
}
