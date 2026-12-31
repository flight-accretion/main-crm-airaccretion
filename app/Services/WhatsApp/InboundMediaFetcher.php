<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Loads one customer attachment from the WhatCRM media folder for a user the
 * inbox has already authorised. Only the configured WhatCRM host is ever
 * contacted, without redirects, within a size and time limit, and only known
 * media types are passed on. The content is never interpreted.
 */
class InboundMediaFetcher
{
    private const MAX_BYTES = 16 * 1024 * 1024;

    private const TYPES = [
        'image' => ['image/jpeg', 'image/png', 'image/webp'],
        'audio' => ['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr'],
        'video' => ['video/mp4', 'video/3gpp'],
        'document' => ['application/pdf'],
    ];

    /** @return array{body: string, mime_type: string}|null */
    public function fetch(?string $url, string $type): ?array
    {
        $url = InboundMessageContent::fetchableUrl($url);
        $allowed = self::TYPES[$type] ?? [];

        if ($url === null || $allowed === []) {
            return null;
        }

        try {
            $response = Http::timeout(10)->withOptions(['allow_redirects' => false, 'stream' => true])->get($url);
            $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));

            if ($response->status() !== 200 || !in_array($mime, $allowed, true) || (int) $response->header('Content-Length') > self::MAX_BYTES) {
                return null;
            }

            $stream = $response->toPsrResponse()->getBody();
            $body = '';

            while (!$stream->eof()) {
                $body .= $stream->read(65536);

                if (strlen($body) > self::MAX_BYTES) {
                    $stream->close();

                    return null;
                }
            }

            return $body === '' ? null : ['body' => $body, 'mime_type' => $mime];
        } catch (\Throwable $exception) {
            Log::warning('crm.whatsapp.inbound_media_unavailable', ['exception' => get_class($exception)]);

            return null;
        }
    }
}
