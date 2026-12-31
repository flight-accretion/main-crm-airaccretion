<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppMessage;

/**
 * What an incoming Sales WhatsApp message really contains.
 *
 * Known provider artefacts, seen in production:
 * - "img:https://web.airaccretion.com/meta-media/x.jpeg|undefined": an image
 *   and its caption ("undefined" = no caption), delivered as text;
 * - "{{{senderMessage}}}": a WhatCRM automation variable that was not filled
 *   in, so the customer's text never reached the CRM.
 *
 * Neither is customer text: it is not shown, not given to the AI and never
 * decides a language. Media is identified by the "img:" marker or by the
 * documented messageObject structure; nothing else is guessed.
 */
class InboundMessageContent
{
    public const UNRESOLVED_LABEL = '[Message text was not received from WhatCRM]';

    private const MEDIA_TYPES = ['image', 'video', 'audio', 'document'];

    /** The provider sent a variable name or an empty JavaScript value instead of text. */
    public static function isUnresolved($value): bool
    {
        return is_string($value)
            && preg_match('/^\s*(?:\{{2,3}[^{}]*\}{2,3}|\$\{[^{}]*\}|undefined|null|\[object Object\])\s*$/u', $value) === 1;
    }

    /** The value, or null when the provider did not fill it in. */
    public static function resolved($value)
    {
        return self::isUnresolved($value) ? null : $value;
    }

    /**
     * @return array{body: ?string, type: string, url: ?string, file_name: ?string, unresolved: bool}
     */
    public static function parse($body, ?string $type = 'text', array $payload = []): array
    {
        $type = strtolower(trim((string) $type)) ?: 'text';
        $object = is_array($payload['messageObject'] ?? null) ? $payload['messageObject'] : [];
        $media = in_array($type, self::MEDIA_TYPES, true) && is_array($object[$type] ?? null) ? $object[$type] : [];
        $url = self::text($media['link'] ?? null);
        $fileName = self::text($media['filename'] ?? null);

        if (is_array($body)) {
            $body = $body['text']['body'] ?? $body['body'] ?? $body['caption'] ?? null;
        }

        $body = is_scalar($body) ? trim((string) $body) : null;
        $unresolved = self::isUnresolved($body);
        $body = $unresolved || $body === '' ? null : $body;

        if ($body !== null && preg_match('~^img:(https?://[^\s|]+)(?:\|(.*))?$~isu', $body, $match) === 1) {
            $type = 'image';
            $url = $match[1];
            $body = self::text($match[2] ?? null);
        }

        return [
            'body' => $body ?? self::text($media['caption'] ?? null),
            'type' => $type,
            'url' => $url,
            'file_name' => $fileName !== null ? mb_substr(basename(str_replace('\\', '/', $fileName)), 0, 150) : null,
            'unresolved' => $unresolved && $type === 'text',
        ];
    }

    /** The same for a stored message, including rows saved before this class existed. */
    public static function of(WhatsAppMessage $message): array
    {
        $raw = (array) $message->raw_payload;
        $raw = is_array($raw['body'] ?? null) ? $raw['body'] + $raw : $raw;
        $content = self::parse($message->body, $message->message_type, $raw);

        if ($content['body'] === null || $content['url'] === null) {
            foreach (['message', 'body', 'text'] as $key) {
                $original = self::parse($raw[$key] ?? null, $content['type'], []);

                $content['url'] = $content['url'] ?? $original['url'];
                $content['unresolved'] = $content['unresolved'] || ($content['body'] === null && $original['unresolved']);
            }
        }

        $content['file_name'] = $message->media_file_name ?: $content['file_name'];

        return $content;
    }

    /** Text for people and for the AI context: the customer's words or a neutral label. */
    public static function display(WhatsAppMessage $message): string
    {
        if ($message->direction === 'outgoing') {
            return (string) $message->body;
        }

        $content = self::of($message);

        if ($content['body'] !== null) {
            return $content['body'];
        }

        return self::label($content);
    }

    public static function label(array $content): string
    {
        if ($content['unresolved']) {
            return self::UNRESOLVED_LABEL;
        }

        return '['.($content['type'] === 'text' ? 'message' : $content['type']).($content['file_name'] ? ': '.$content['file_name'] : '').']';
    }

    /**
     * A media link the CRM may fetch for an authorised user: HTTPS, on the
     * configured WhatCRM host, in its media folder. Anything else is refused.
     */
    public static function fetchableUrl(?string $url): ?string
    {
        $parts = parse_url((string) $url);
        $host = parse_url((string) config('whatcrm.send_message_url'), PHP_URL_HOST);

        return is_array($parts) && $host
            && strtolower($parts['scheme'] ?? '') === 'https'
            && strtolower($parts['host'] ?? '') === strtolower($host)
            && !isset($parts['user'], $parts['pass']) && !isset($parts['user']) && ($parts['port'] ?? 443) === 443
            && preg_match('~^/meta-media/[A-Za-z0-9][A-Za-z0-9._-]*$~', $parts['path'] ?? '') === 1
            ? $url
            : null;
    }

    private static function text($value): ?string
    {
        $value = is_scalar($value) && !self::isUnresolved((string) $value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
