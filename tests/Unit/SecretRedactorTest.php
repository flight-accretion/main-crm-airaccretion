<?php

namespace Tests\Unit;

use App\Support\SafeLogContext;
use App\Support\SecretRedactor;
use Tests\TestCase;

/** Phase 2B closure: edge cases for credential redaction in stored and logged copies. */
class SecretRedactorTest extends TestCase
{
    private const SALES = 'Sales/Tok+en=7Q9xK2&abc';
    private const OPS = 'OPS-SEND-SECRET-5Z2mR4';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'whatcrm.send_message_token' => self::SALES,
            'whatcrm.template_message_token' => 'SALES-TEMPLATE-SECRET-3K1pW8',
            'whatcrm.token' => 'SALES-INBOUND-SECRET-9T6vB1',
            'operations_whatcrm.send_message_token' => self::OPS,
            'operations_whatcrm.webhook_token' => 'OPS-WEBHOOK-SECRET-1aB2',
        ]);
    }

    private function assertClean(string $text): void
    {
        foreach ([self::SALES, rawurlencode(self::SALES), urlencode(self::SALES), str_replace('/', '\/', self::SALES),
                     self::OPS, 'SALES-TEMPLATE-SECRET-3K1pW8', 'SALES-INBOUND-SECRET-9T6vB1', 'OPS-WEBHOOK-SECRET-1aB2', 'RANDOM-UNCONFIGURED-77'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    public function test_query_string_tokens_plain_and_url_encoded(): void
    {
        $this->assertClean(SecretRedactor::string('cURL error 7 for https://h/api/v1/send-message?token=' . rawurlencode(self::SALES) . '&x=1'));
        $this->assertClean(SecretRedactor::string('for https://h/send?a=1&TOKEN=RANDOM-UNCONFIGURED-77'));
        $this->assertClean(SecretRedactor::string('redirect=https%3A%2F%2Fh%2Fsend-message%3Ftoken%3DRANDOM-UNCONFIGURED-77%26x%3D1'));
        $this->assertStringContainsString('&x=1', SecretRedactor::string('send?token=RANDOM-UNCONFIGURED-77&x=1'));
    }

    public function test_configured_secret_values_in_any_encoding(): void
    {
        $this->assertClean(SecretRedactor::string('raw ' . self::SALES . ' url ' . urlencode(self::SALES) . ' json ' . json_encode(self::SALES)));
        $this->assertClean(SecretRedactor::string('provider said ' . self::OPS . ' is invalid'));
    }

    public function test_bearer_and_authorization_headers(): void
    {
        $this->assertClean(SecretRedactor::string('Authorization: Bearer RANDOM-UNCONFIGURED-77'));
        $this->assertSame('[redacted]', SecretRedactor::array(['headers' => ['Authorization' => 'Bearer x']])['headers']['Authorization']);
    }

    public function test_nested_payloads_and_provider_responses_keep_audit_fields(): void
    {
        $payload = [
            'sendTo' => '+919876543210', 'templetName' => 'booking_confirmation', 'token' => self::SALES,
            'meta' => ['access_token' => 'RANDOM-UNCONFIGURED-77', 'list' => [['api_key' => 'RANDOM-UNCONFIGURED-77', 'id' => 'wamid.1']]],
            'echo' => 'https://h/send-message?token=' . self::OPS,
            'empty_token' => ['token' => ''],
        ];
        $safe = SecretRedactor::array($payload);

        $this->assertClean(json_encode($safe));
        $this->assertSame('+919876543210', $safe['sendTo']);
        $this->assertSame('booking_confirmation', $safe['templetName']);
        $this->assertSame('wamid.1', $safe['meta']['list'][0]['id']);
        $this->assertSame('', $safe['empty_token']['token']);
    }

    public function test_malformed_and_truncated_error_strings(): void
    {
        $this->assertClean(SecretRedactor::string('half url ?token=RANDOM-UNCONFIGURED-77'));       // no host, end of string
        $this->assertClean(SecretRedactor::string("multi\nline token=x ?token=RANDOM-UNCONFIGURED-77\n"));
        $this->assertSame('', SecretRedactor::string(''));
        // SafeLogContext redacts BEFORE truncating, so a cut never exposes a token prefix.
        $long = str_repeat('a', 480) . ' https://h/send-message?token=RANDOM-UNCONFIGURED-77';
        $this->assertClean(json_encode(SafeLogContext::exception(new \RuntimeException($long))));
        $this->assertStringNotContainsString('RANDOM-UNC', json_encode(SafeLogContext::exception(new \RuntimeException($long))));
    }

    public function test_short_values_are_not_treated_as_secrets(): void
    {
        config(['whatcrm.token' => 'abc']);
        $this->assertSame('abc normal text', SecretRedactor::string('abc normal text'));
    }
}
