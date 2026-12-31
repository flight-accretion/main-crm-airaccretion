<?php

namespace App\Services\GoogleChat;

use Firebase\JWT\{JWK, JWT};
use Illuminate\Support\Facades\{Cache, Http, Log};

class GoogleChatPushVerifier
{
    private const CERT_URL = 'https://www.googleapis.com/oauth2/v3/certs';
    private const CERT_CACHE_KEY = 'google-chat:pubsub-jwks:v3';

    public function verify(string $jwt): array
    {
        $audience = trim((string) config('services.google_chat.pubsub_audience'));
        $email = trim((string) config('services.google_chat.pubsub_service_account'));
        abort_unless($jwt !== '' && strlen($jwt) <= 16384 && $audience !== '' && $email !== '', 403);

        // The header is untrusted and used only to select a key from Google's
        // fixed JWKS URL. Do not allow the request to supply a URL or algorithm.
        $parts = explode('.', $jwt);
        abort_unless(count($parts) === 3, 403, 'Invalid Pub/Sub identity.');
        $header = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        $kid = is_array($header) ? ($header['kid'] ?? null) : null;
        abort_unless(is_array($header) && ($header['alg'] ?? null) === 'RS256'
            && is_string($kid) && $kid !== '' && strlen($kid) <= 256, 403, 'Invalid Pub/Sub identity.');

        try {
            // Google Auth v1.55 uses phpseclib3 for RS256, but Socialite requires v4.
            // Firebase JWT verifies Google RSA signatures with OpenSSL independently.
            $keys = $this->keys();
            if (!isset($keys[$kid]) && Cache::add(self::CERT_CACHE_KEY.':refresh', true, 30)) {
                // A newly rotated key may not be in the cache. Do not evict
                // still-valid keys when a forced refresh fails or is interrupted.
                $keys = $this->keys(true);
            }
        } catch (\Throwable $e) {
            // A key-fetch/cache/parse failure is a temporary service failure,
            // not proof the sender's identity is invalid. Fail closed and retry.
            Log::warning('google_chat.push.signing_keys_unavailable', ['exception' => get_class($e)]);
            abort(503, 'Google signing keys unavailable.');
        }

        try {
            if (!isset($keys[$kid])) {
                throw new \UnexpectedValueException('Unknown signing key');
            }
            $claims = (array) JWT::decode($jwt, $keys[$kid]);
        } catch (\Throwable $e) {
            // Never log credentials, JWT contents, or remote response bodies.
            Log::notice('google_chat.push.identity_rejected', ['exception' => get_class($e)]);
            abort(403, 'Invalid Pub/Sub identity.');
        }

        // JWT::decode verifies the signature and time claims; require expiry and
        // the exact Google issuer, configured endpoint audience and push identity.
        $valid = in_array($claims['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
            && ($claims['aud'] ?? '') === $audience
            && ($claims['email'] ?? '') === $email
            && ($claims['email_verified'] ?? false) === true
            && is_int($claims['exp'] ?? null) && $claims['exp'] > time()
            && is_int($claims['iat'] ?? null) && $claims['iat'] <= time();
        if (!$valid) {
            Log::notice('google_chat.push.identity_rejected', ['reason' => 'claims_mismatch']);
            abort(403, 'Invalid Pub/Sub identity.');
        }
        return $claims;
    }

    private function keys(bool $refresh = false): array
    {
        if (!$refresh && is_array($jwks = Cache::get(self::CERT_CACHE_KEY))) {
            return JWK::parseKeySet($jwks, 'RS256');
        }

        $response = Http::withOptions(['connect_timeout' => 3])->timeout(8)->acceptJson()->get(self::CERT_URL)->throw();
        $body = $response->json();
        if (!is_array($body) || !is_array($body['keys'] ?? null)) {
            throw new \UnexpectedValueException('Invalid Google signing keys');
        }

        // Only trust RSA signing keys explicitly marked RS256 by Google.
        $jwks = ['keys' => array_values(array_filter($body['keys'], static fn ($key) =>
            is_array($key) && ($key['kty'] ?? null) === 'RSA'
            && ($key['alg'] ?? null) === 'RS256'
            && ($key['use'] ?? 'sig') === 'sig'))];

        // Parse before caching so a malformed response cannot poison the cache.
        $keys = JWK::parseKeySet($jwks, 'RS256');
        $ttl = 600;
        if (preg_match('/(?:^|,)\s*max-age=(\d+)/i', (string) $response->header('Cache-Control'), $match)) {
            $ttl = min($ttl, (int) $match[1]);
        }
        if ($ttl > 0) {
            Cache::put(self::CERT_CACHE_KEY, $jwks, $ttl);
        } else {
            Cache::forget(self::CERT_CACHE_KEY);
        }
        return $keys;
    }
}
