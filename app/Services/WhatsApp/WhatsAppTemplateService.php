<?php

namespace App\Services\WhatsApp;

use App\Support\WhatsAppPhoneNumber;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class WhatsAppTemplateService
{
    public function sendTemplate(
        string $sendTo,
        string $templateName,
        array $variables,
        ?string $mediaUri = null
    ): array {
        $url = trim((string) config('services.operations_ride_alert.api_url'));
        $apiKey = trim((string) config('services.operations_ride_alert.api_key'));
        $token = trim((string) config('services.operations_ride_alert.token'));

        if ($apiKey === '' || $token === '') {
            throw new RuntimeException('Operations WhatsApp credentials are missing.');
        }

        $sendTo = $this->normalizeNumber($sendTo);

        if ($sendTo === '') {
            throw new RuntimeException('Recipient WhatsApp number is invalid.');
        }

        $response = Http::acceptJson()
            ->asJson()
            ->withToken($apiKey)
            ->withOptions([
                'connect_timeout' => (int) config('services.operations_ride_alert.connect_timeout', 10),
            ])
            ->timeout(30)
            ->retry(2, 500, null, false)
            ->post($url, [
                'sendTo' => $sendTo,
                'templetName' => $templateName,
                'exampleArr' => array_values(array_map(
                    fn ($value) => (string) $value,
                    $variables
                )),
                'token' => $token,
                'mediaUri' => $mediaUri ?: '',
                'enableLog' => true,
            ]);

        if (!$response->successful()) {
            Log::warning('WhatsApp template request failed', [
                'sender' => 'operations',
                'template' => $templateName,
                'recipient' => $sendTo,
                'http_status' => $response->status(),
            ]);

            throw new RuntimeException(
                'WhatsApp template API returned HTTP ' . $response->status()
            );
        }

        
$json = $response->json();

if (!is_array($json)) {
    Log::warning('WhatsApp template API returned invalid JSON', [
        'sender' => 'operations',
        'template' => $templateName,
        'recipient' => $sendTo,
        'http_status' => $response->status(),
    ]);

    throw new RuntimeException(
        'WhatsApp template API returned invalid JSON.'
    );
}

// Preserve existing successful response formats that do not
// explicitly include a "success" field.
if (
    array_key_exists('success', $json)
    && in_array($json['success'], [false, 0, 'false'], true)
) {
    Log::warning('WhatsApp template API rejected request', [
        'sender' => 'operations',
        'template' => $templateName,
        'recipient' => $sendTo,
        'http_status' => $response->status(),
    ]);

    throw new RuntimeException(
        'WhatsApp template API rejected the message.'
    );
}

return [
    'success' => true,
    'provider_message_id' => data_get($json, 'message_id')
        ?? data_get($json, 'data.message_id')
        ?? data_get($json, 'id'),
    'response' => $json,
];
    }

    private function normalizeNumber(string $number): string
    {
        try {
            return WhatsAppPhoneNumber::e164($number);
        } catch (\InvalidArgumentException) {
            return '';
        }
    }
}
