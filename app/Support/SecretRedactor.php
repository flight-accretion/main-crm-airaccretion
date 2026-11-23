<?php

namespace App\Support;

use Throwable;

/**
 * Removes provider credentials from data that is persisted, logged or
 * returned. Never used on outgoing provider requests, whose format must
 * stay unchanged.
 */
class SecretRedactor
{
    public const MASK = '[redacted]';

    private const SECRET_KEYS = [
        'token', 'access_token', 'refresh_token', 'api_key', 'apikey', 'api_token',
        'authorization', 'password', 'secret', 'client_secret', 'webhook_token',
    ];

    /** Configuration keys whose values must never appear in stored or logged text. */
    private const CONFIGURED_SECRETS = [
        'whatcrm.token',
        'whatcrm.send_message_token',
        'whatcrm.template_message_token',
        'operations_whatcrm.webhook_token',
        'operations_whatcrm.send_message_token',
    ];

    public static function array(array $data, array $extraSecrets = []): array
    {
        $safe = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true) && $value !== null && $value !== '') {
                $safe[$key] = self::MASK;
            } elseif (is_array($value)) {
                $safe[$key] = self::array($value, $extraSecrets);
            } elseif (is_string($value)) {
                $safe[$key] = self::string($value, $extraSecrets);
            } else {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }

    public static function string(string $value, array $extraSecrets = []): string
    {
        // Credentials in URL query strings, e.g. send-message?token=...
        $value = preg_replace(
            '/([?&](?:token|access_token|api_key|apikey|api_token|key|secret|password)=)[^&\s"\'#<>]+/i',
            '$1' . self::MASK,
            $value
        ) ?? $value;

        // The same, URL-encoded inside another URL, e.g. redirect=...%3Ftoken%3D...
        $value = preg_replace(
            '/((?:%3F|%26)(?:token|access_token|api_key|apikey|api_token|key|secret|password)%3D)(?:(?!%26)[^&\s"\'#<>])+/i',
            '$1' . self::MASK,
            $value
        ) ?? $value;

        $value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer ' . self::MASK, $value) ?? $value;

        foreach (self::secretValues($extraSecrets) as $secret) {
            // Plain, URL-encoded and JSON-escaped forms of the same credential.
            $forms = array_unique([$secret, rawurlencode($secret), urlencode($secret), str_replace('/', '\/', $secret)]);
            $value = str_replace($forms, self::MASK, $value);
        }

        return $value;
    }

    public static function message(Throwable $e): string
    {
        return self::string($e->getMessage());
    }

    private static function secretValues(array $extra): array
    {
        $values = $extra;

        foreach (self::CONFIGURED_SECRETS as $key) {
            $values[] = config($key);
        }

        // Short values could match ordinary text; real tokens are longer.
        return array_values(array_unique(array_filter(
            array_map(fn ($v) => is_string($v) ? trim($v) : '', $values),
            fn ($v) => strlen($v) >= 8
        )));
    }
}
