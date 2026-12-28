<?php

namespace App\Services\WhatsApp\MetaCloud;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Minimal Meta WhatsApp Cloud API client for the Sales channel.
 *
 * send() posts exactly once and never retries: a timeout or a server error may
 * mean Meta already accepted the message, so the caller treats it as
 * "uncertain" and never resends. Only a definite Graph error (HTTP 4xx with an
 * error object) is reported as "rejected", which proves nothing was sent.
 *
 * The verification helpers are GET only. The token is sent in the
 * Authorization header and never appears in results, exceptions or logs.
 */
class MetaWhatsAppCloudClient
{
    public const OUTCOME_ACCEPTED = 'accepted';

    public const OUTCOME_REJECTED = 'rejected';

    public const OUTCOME_UNCERTAIN = 'uncertain';

    /** Graph error codes that mean "not sent, try again later". */
    public const RATE_LIMIT_CODES = [4, 17, 32, 613, 80007, 130429, 131056];

    public function configured(): bool
    {
        return $this->token() !== '' && $this->phoneNumberId() !== null;
    }

    /**
     * @return array{outcome: string, message_id: ?string, http_status: ?int, error_code: ?string, error_category: ?string}
     */
    public function send(array $payload): array
    {
        $phoneNumberId = $this->phoneNumberId();

        if ($this->token() === '' || $phoneNumberId === null) {
            return $this->result(self::OUTCOME_REJECTED, null, null, 'credentials_missing', 'configuration');
        }

        $timeout = max(3, (int) config('meta_whatsapp.timeout_seconds', 10));

        try {
            $response = Http::timeout($timeout)
                ->withOptions(['connect_timeout' => min(5, $timeout)])
                ->acceptJson()
                ->asJson()
                ->withToken($this->token())
                ->post($this->url($phoneNumberId.'/messages'), $payload);
        } catch (ConnectionException $exception) {
            // A connect failure is the only safe "not sent" network error, but
            // Guzzle reports read timeouts the same way: never assume either.
            return $this->result(self::OUTCOME_UNCERTAIN, null, null, 'connection_failed', 'network');
        } catch (Throwable $exception) {
            return $this->result(self::OUTCOME_UNCERTAIN, null, null, 'request_failed', 'network');
        }

        $status = $response->status();
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $messageId = data_get($body, 'messages.0.id');

        if ($response->successful()) {
            return is_string($messageId) && $messageId !== ''
                ? $this->result(self::OUTCOME_ACCEPTED, $messageId, $status, null, null)
                : $this->result(self::OUTCOME_UNCERTAIN, null, $status, 'no_message_id', 'provider');
        }

        $error = $body['error'] ?? null;

        if ($status >= 400 && $status < 500 && is_array($error)) {
            $code = (int) ($error['code'] ?? 0);

            return $this->result(self::OUTCOME_REJECTED, null, $status, (string) $code, $this->category($code, $status));
        }

        // 5xx or an unparseable answer: acceptance cannot be ruled out.
        return $this->result(self::OUTCOME_UNCERTAIN, null, $status, 'http_'.$status, 'provider');
    }

    /** Read-only: sender phone number details. */
    public function phoneNumber(string $phoneNumberId): array
    {
        return $this->get($phoneNumberId, [
            'fields' => 'id,display_phone_number,verified_name,quality_rating,platform_type,status,name_status,throughput',
        ]);
    }

    /** Read-only: phone numbers that belong to the WhatsApp Business Account. */
    public function wabaPhoneNumbers(string $wabaId): array
    {
        return $this->get($wabaId.'/phone_numbers', ['fields' => 'id,display_phone_number,verified_name,platform_type,status']);
    }

    /** Read-only: catalogs connected to the WhatsApp Business Account. */
    public function wabaProductCatalogs(string $wabaId): array
    {
        return $this->get($wabaId.'/product_catalogs', ['fields' => 'id,name']);
    }

    /** Read-only: apps subscribed to the WhatsApp Business Account's webhooks. */
    public function wabaSubscribedApps(string $wabaId): array
    {
        return $this->get($wabaId.'/subscribed_apps', []);
    }

    /** Read-only: commerce settings of the sender number (catalog visibility). */
    public function commerceSettings(string $phoneNumberId): array
    {
        return $this->get($phoneNumberId.'/whatsapp_commerce_settings', []);
    }

    /**
     * @return array{ok: bool, data: array, http_status: ?int, error_code: ?string, error_category: ?string}
     */
    private function get(string $path, array $query): array
    {
        if ($this->token() === '') {
            return ['ok' => false, 'data' => [], 'http_status' => null, 'error_code' => 'credentials_missing', 'error_category' => 'configuration'];
        }

        if (!preg_match('/^[0-9]{5,25}(\/[a-z_]+)?$/', $path)) {
            return ['ok' => false, 'data' => [], 'http_status' => null, 'error_code' => 'invalid_id', 'error_category' => 'configuration'];
        }

        $timeout = max(3, (int) config('meta_whatsapp.timeout_seconds', 10));

        try {
            $response = Http::timeout($timeout)
                ->withOptions(['connect_timeout' => min(5, $timeout)])
                ->acceptJson()
                ->withToken($this->token())
                ->get($this->url($path), $query);
        } catch (Throwable $exception) {
            return ['ok' => false, 'data' => [], 'http_status' => null, 'error_code' => 'connection_failed', 'error_category' => 'network'];
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];

        if ($response->successful() && !isset($body['error'])) {
            // Paging URLs embed the access token: drop them.
            unset($body['paging']);

            return ['ok' => true, 'data' => $body, 'http_status' => $response->status(), 'error_code' => null, 'error_category' => null];
        }

        $code = (int) data_get($body, 'error.code', 0);

        return [
            'ok' => false,
            'data' => [],
            'http_status' => $response->status(),
            'error_code' => (string) $code,
            'error_category' => $this->category($code, $response->status()),
        ];
    }

    public function category(int $code, ?int $status): string
    {
        if ($code === 190 || $status === 401) {
            return 'token_invalid';
        }

        if (in_array($code, self::RATE_LIMIT_CODES, true) || $status === 429) {
            return 'rate_limited';
        }

        if ($code === 131047) {
            return 'customer_window_closed';
        }

        if ($code === 10 || $code === 131005 || ($code >= 200 && $code <= 299) || $status === 403) {
            return 'permission_denied';
        }

        if (in_array($code, [100, 131008, 131009], true)) {
            // Includes retailer IDs that do not match the connected catalog.
            return 'invalid_parameter';
        }

        if (in_array($code, [131026, 131048, 131049, 131051], true)) {
            return 'recipient_or_sender_restricted';
        }

        return 'graph_error';
    }

    private function result(string $outcome, ?string $messageId, ?int $status, ?string $code, ?string $category): array
    {
        return [
            'outcome' => $outcome,
            'message_id' => $messageId,
            'http_status' => $status,
            'error_code' => $code,
            'error_category' => $category,
        ];
    }

    private function url(string $path): string
    {
        return rtrim((string) config('meta_whatsapp.graph_base_url', 'https://graph.facebook.com'), '/')
            .'/'.trim((string) config('meta_whatsapp.graph_api_version', 'v27.0'), '/')
            .'/'.ltrim($path, '/');
    }

    private function token(): string
    {
        return trim((string) config('meta_whatsapp.access_token'));
    }

    private function phoneNumberId(): ?string
    {
        $id = trim((string) config('meta_whatsapp.sales_phone_number_id'));

        return preg_match('/^[0-9]{5,25}$/', $id) ? $id : null;
    }
}
