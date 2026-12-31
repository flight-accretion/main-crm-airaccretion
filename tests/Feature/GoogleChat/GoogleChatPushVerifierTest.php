<?php

namespace Tests\Feature\GoogleChat;

use App\Models\GoogleChatEvent;
use App\Services\GoogleChat\GoogleChatPushVerifier;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\{Bus, Http};
use Symfony\Component\HttpKernel\Exception\HttpException;

class GoogleChatPushVerifierTest extends GoogleChatTestCase
{
    private const AUDIENCE = 'https://test.test/push';
    private const EMAIL = 'push@test.iam.gserviceaccount.com';

    private function keyAndToken(array $overrides = [], string $kid = 'qa-key'): array
    {
        config(['services.google_chat.pubsub_audience' => self::AUDIENCE,
            'services.google_chat.pubsub_service_account' => self::EMAIL]);

        // Exercise the actual RSA verifier with a locally generated key and a
        // Google-shaped JWKS. Never replace signature verification with mocks.
        // Supply a test-only config explicitly: XAMPP's CLI often has no
        // usable default openssl.cnf. Do not depend on its machine-wide path.
        $options = [
            'config' => __DIR__.'/fixtures/openssl-qa.cnf',
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ];
        $key = openssl_pkey_new($options);
        $this->assertNotFalse($key, 'RSA test key generation failed: '.$this->opensslErrors());
        $exported = openssl_pkey_export($key, $pem, null, $options);
        $this->assertTrue($exported, 'RSA test key export failed: '.$this->opensslErrors());
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        $b64 = static fn ($bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $keys = ['keys' => [[
            'kid' => $kid, 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig',
            'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
        ]]];
        $token = JWT::encode(array_replace([
            'iss' => 'https://accounts.google.com', 'aud' => self::AUDIENCE,
            'email' => self::EMAIL, 'email_verified' => true,
            'iat' => time() - 10, 'exp' => time() + 300,
        ], $overrides), $pem, 'RS256', $kid);
        return [$token, $keys];
    }

    private function opensslErrors(): string
    {
        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }
        return implode('; ', $errors);
    }

    private function signedToken(array $overrides = [], string $kid = 'qa-key'): string
    {
        [$token, $keys] = $this->keyAndToken($overrides, $kid);
        Http::fake(['https://www.googleapis.com/oauth2/v3/certs' => Http::response($keys)]);
        return $token;
    }

    private function assertRejected(string $token, int $status = 403): void
    {
        try {
            app(GoogleChatPushVerifier::class)->verify($token);
            $this->fail('Invalid or unavailable Pub/Sub identity must not be accepted.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function test_missing_verification_configuration_fails_closed(): void
    {
        config(['services.google_chat.pubsub_audience' => '', 'services.google_chat.pubsub_service_account' => '']);
        $this->assertRejected('untrusted');
    }

    public function test_real_signed_valid_google_shaped_token_is_accepted(): void
    {
        $token = $this->signedToken();
        $claims = app(GoogleChatPushVerifier::class)->verify($token);
        $this->assertSame(self::EMAIL, $claims['email']);
        // A second delivery uses the cached Google keys.
        app(GoogleChatPushVerifier::class)->verify($token);
        Http::assertSentCount(1);
    }

    public function test_real_authenticated_webhook_accepts_wrapped_event(): void
    {
        $this->harden();
        config(['services.google_chat.enabled' => true]);
        Bus::fake();
        $token = $this->signedToken();
        $this->postJson('/api/google-chat/pubsub', ['message' => [
            'messageId' => 'qa-signed-delivery',
            'attributes' => ['ce-type' => 'google.workspace.chat.message.v1.created'],
            'data' => base64_encode(json_encode(['message' => ['name' => 'spaces/one/messages/a']])),
        ]], ['Authorization' => 'Bearer '.$token])->assertNoContent();
        $this->assertSame('pending', GoogleChatEvent::sole()->status);
    }

    /** @dataProvider rejectedClaims */
    public function test_signed_token_with_wrong_claims_is_rejected(array $overrides): void
    {
        $token = $this->signedToken($overrides);
        $this->assertRejected($token);
    }

    public static function rejectedClaims(): array
    {
        return [
            'wrong email' => [['email' => 'wrong@example.test']],
            'unverified email' => [['email_verified' => false]],
            'wrong audience' => [['aud' => 'https://other.test/push']],
            'wrong issuer' => [['iss' => 'https://other.test']],
            'expired' => [['exp' => 1]],
            'no expiry' => [['exp' => null]],
            'no issue time' => [['iat' => null]],
        ];
    }

    public function test_tampered_payload_is_rejected(): void
    {
        $token = $this->signedToken();
        $parts = explode('.', $token);
        $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        $claims['extra'] = 'tampered';
        $parts[1] = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
        $this->assertRejected(implode('.', $parts));
    }

    public function test_unknown_key_is_rejected_even_after_refresh(): void
    {
        [$token] = $this->keyAndToken([], 'unknown-key');
        [, $keys] = $this->keyAndToken([], 'qa-key');
        Http::fake(['https://www.googleapis.com/oauth2/v3/certs' => Http::response($keys)]);
        $this->assertRejected($token);
        Http::assertSentCount(2);
    }

    public function test_rotated_google_signing_key_is_accepted_after_refresh(): void
    {
        [$oldToken, $oldKeys] = $this->keyAndToken([], 'old-key');
        [$newToken, $newKeys] = $this->keyAndToken([], 'new-key');
        Http::fake(['https://www.googleapis.com/oauth2/v3/certs' => Http::sequence()
            ->push($oldKeys)->push($newKeys)]);
        $verifier = app(GoogleChatPushVerifier::class);
        $this->assertSame(self::EMAIL, $verifier->verify($oldToken)['email']);
        $this->assertSame(self::EMAIL, $verifier->verify($newToken)['email']);
        $this->assertSame(self::EMAIL, $verifier->verify($newToken)['email']);
        Http::assertSentCount(2);
    }

    public function test_failed_key_refresh_preserves_still_valid_cached_key(): void
    {
        [$oldToken, $oldKeys] = $this->keyAndToken([], 'old-key');
        [$newToken] = $this->keyAndToken([], 'new-key');
        Http::fake(['https://www.googleapis.com/oauth2/v3/certs' => Http::sequence()
            ->push($oldKeys)->push([], 503)]);
        $verifier = app(GoogleChatPushVerifier::class);
        $verifier->verify($oldToken);
        try {
            $verifier->verify($newToken);
            $this->fail('Unavailable signing keys must reject the request.');
        } catch (HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
        $this->assertSame(self::EMAIL, $verifier->verify($oldToken)['email']);
        Http::assertSentCount(2);
    }

    public function test_invalid_key_set_does_not_poison_cache(): void
    {
        [$token, $keys] = $this->keyAndToken();
        Http::fake(['https://www.googleapis.com/oauth2/v3/certs' => Http::sequence()
            ->push(['keys' => [['kid' => 'qa-key', 'kty' => 'RSA', 'alg' => 'RS256']]])
            ->push($keys)]);
        $this->assertRejected($token, 503);
        $this->assertSame(self::EMAIL, app(GoogleChatPushVerifier::class)->verify($token)['email']);
        Http::assertSentCount(2);
    }

    public function test_unsigned_or_wrong_algorithm_never_fetches_keys(): void
    {
        $this->signedToken();
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'none', 'kid' => 'qa-key'])), '+/', '-_'), '=');
        try {
            app(GoogleChatPushVerifier::class)->verify($header.'.e30.');
            $this->fail('Unsigned token must be rejected.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        Http::assertNothingSent();
    }
}
