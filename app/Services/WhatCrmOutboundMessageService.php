<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use App\Support\WhatsAppPhoneNumber;
use App\Support\SecretRedactor;
use App\Models\WhatsAppConversation;
use App\Services\WhatsApp\CustomerServiceWindow;

class WhatCrmOutboundMessageService
{
    /** The provider answered without confirming or refusing the message. */
    public const UNCONFIRMED = 'PROVIDER_ACCEPTANCE_UNCONFIRMED';

    public function __construct(
        private WhatCrmMessageIngestionService $ingestionService
    ) {
    }

    public function sendText(array $data): array
    {
        return $this->sendMessage(
            array_merge(
                $data,
                [
                    'message_type' => 'text',
                ]
            )
        );
    }

    public function sendTemplate(array $data): array
    {
        $templateName = trim(
            (string) (
                $data['template_name']
                ?? $data['templetName']
                ?? ''
            )
        );

        if ($templateName === '') {
            throw new InvalidArgumentException(
                'WhatCRM template name is required.'
            );
        }

        $rawNumber = trim(
            (string) (
                $data['number']
                ?? $data['to']
                ?? $data['sendTo']
                ?? ''
            )
        );

        if ($rawNumber === '') {
            throw new InvalidArgumentException(
                'Customer WhatsApp number is required.'
            );
        }

        $apiUrl = $this->templateMessageUrl($data);
        $apiToken = $this->templateMessageToken($data);

        if ($apiUrl === '') {
            throw new InvalidArgumentException(
                'WhatCRM template API URL is not configured.'
            );
        }

        if ($apiToken === '') {
            throw new InvalidArgumentException(
                'WhatCRM template API token is not configured.'
            );
        }

        $toNumber = $this->formatOutboundPhone(
            $rawNumber,
            $data['country_code']
                ?? $data['whatsapp_country_code']
                ?? $data['contact_country_code']
                ?? null
        );
        $bodyValues = $this->templateBodyValues($data);
        $mediaUri = trim(
            (string) (
                $data['media_uri']
                ?? $data['mediaUri']
                ?? ''
            )
        );

        $payload = [
            'sendTo' => '+' . $toNumber,
            'templetName' => $templateName,
            'exampleArr' => $bodyValues,
            'token' => $apiToken,
            'mediaUri' => $mediaUri,
        ];

        $response = Http::timeout(
            (int) config('whatcrm.timeout', 10)
        )
            ->acceptJson()
            ->asJson()
            ->withToken($apiToken)
            ->post($apiUrl, $payload);

        $result = $response->json();
        $hasJsonResponse = is_array($result);

        if (!$hasJsonResponse) {
            $result = [
                'raw_response' => $response->body(),
            ];
        }

        $providerMessageId = $this->providerMessageId($result);

        $accepted =
            $response->successful()
            && $hasJsonResponse
            && (
                ($result['success'] ?? false) === true
                || $providerMessageId !== null
            );

        $crmResult = null;

        if ($accepted) {
            $crmResult = $this->ingestionService->process([
                'message_id' => $providerMessageId,
                'chat_id' => $data['chat_id'] ?? null,
                'number' => $toNumber,
                'customer_name' =>
                    $data['name']
                    ?? $data['customer_name']
                    ?? null,
                'message' =>
                    trim(
                        (string) (
                            $data['rendered_body']
                            ?? $data['message']
                            ?? $data['body']
                            ?? ''
                        )
                    ),
                'message_type' => 'template',
                'direction' => 'outgoing',
                'message_at' => now()->toIso8601String(),
                'status' =>
                    data_get(
                        $result,
                        'metaResponse.messages.0.message_status'
                    )
                    ?? data_get($result, 'status')
                    ?? 'sent',
                'agent_user_id' =>
                    $data['agent_user_id']
                    ?? $data['crm_user_id']
                    ?? null,
                'lead_id' => $data['lead_id'] ?? null,
                'raw_payload' => [
                    'crm_outbound_template' => true,
                    // Audit copy without credentials; the provider request itself is unchanged.
                    'whatcrm_request' => SecretRedactor::array($payload, [$apiToken]),
                    'whatcrm_response' => SecretRedactor::array($result, [$apiToken]),
                    'template_name' => $templateName,
                    'template_body_values' => $bodyValues,
                ],
            ]);
        }

        return [
            'success' => $accepted,
            'http_status' => $response->status(),
            'provider_message_id' => $providerMessageId,
            'conversation_id' => data_get(
                $crmResult,
                'conversation_id'
            ),
            'contact_id' => data_get($crmResult, 'contact_id'),
            'crm_message_id' => data_get($crmResult, 'message_id'),
            'duplicate' => (bool) data_get(
                $crmResult,
                'duplicate',
                false
            ),
            'whatcrm_response' => SecretRedactor::array($result, [$apiToken]),
        ];
    }

    public function sendMessage(
    array $data,
    string $channel = 'sales'
    ): array
    {

    if (!in_array($channel, ['sales', 'operations'], true)) {
    throw new InvalidArgumentException(
        'Invalid WhatsApp channel.'
    );
}
        $body = trim(
            (string) (
                $data['message']
                ?? $data['body']
                ?? ''
            )
        );

        $messageType = $this->normalizeMessageType(
            $data['message_type'] ?? 'text'
        );

        $rawNumber = trim(
            (string) (
                $data['number']
                ?? $data['to']
                ?? ''
            )
        );

        if ($rawNumber === '') {
            throw new InvalidArgumentException(
                'Customer WhatsApp number is required.'
            );
        }

        if ($messageType === 'text' && $body === '') {
            throw new InvalidArgumentException(
                'Message body is required.'
            );
        }

        $apiUrl = trim((string) (
        $channel === 'operations'
        ? config('operations_whatcrm.send_message_url')
        : config('whatcrm.send_message_url')
        ));

        $apiToken = trim((string) (
            $channel === 'operations'
                ? config('operations_whatcrm.send_message_token')
                : config('whatcrm.send_message_token')
        ));

        if ($apiUrl === '') {
            throw new InvalidArgumentException(
                'WhatCRM send-message API URL is not configured.'
            );
        }

        if ($apiToken === '') {
            throw new InvalidArgumentException(
                'WhatCRM send-message API token is not configured.'
            );
        }

        $countryCode = $data['country_code']
            ?? $data['whatsapp_country_code']
            ?? $data['contact_country_code']
            ?? null;
        $toNumber = $channel === 'operations'
            ? substr(app(\App\Services\WhatsApp\OperationsConversationAddress::class)->number($rawNumber, $countryCode), 1)
            : $this->formatOutboundPhone($rawNumber, $countryCode);

        // Enforce the 24-hour window for every normal outbound send.
        // Approved templates use sendTemplate() and are unaffected.
        $window = $this->outboundCustomerWindow(
            $data,
            $channel,
            $toNumber
        );

        if (!$window['open']) {
            return [
                'success' => false,
                'code' => 'CUSTOMER_WINDOW_CLOSED',
                'http_status' => 422,
                'customer_window' => $window,
            ];
        }

        $payload = $this->messagePayload(
            $toNumber,
            $messageType,
            $body,
            $data
        );

        if ($channel === 'sales' && $messageType === 'audio') {
            // The provider documents a link only, no caption, for audio.
            unset($payload['messageObject']['audio']['caption']);
        }

        $storedBody = $this->storedBody(
            $messageType,
            $body,
            $data
        );

        $response = Http::timeout(
            (int) config('whatcrm.timeout', 10)
        )
            ->acceptJson()
            ->asJson()
            ->post(
                $this->urlWithToken($apiUrl, $apiToken),
                $payload
            );

        $result = $response->json();

        if (!is_array($result)) {
            $result = [
                'raw_response' => $response->body(),
            ];
        }

        $providerMessageId = $this->providerMessageId($result);
        $notRefused = $response->successful() && ($result['success'] ?? true) !== false;

        // WhatCRM documents {"success": true}. A 2xx answer with neither that
        // nor a message ID proves nothing: the message may have been sent. It
        // is recorded as unconfirmed, reported as such and never resent.
        // Operations keeps its own reply-attempt handling.
        $unconfirmed = $channel === 'sales'
            && $notRefused
            && ($result['success'] ?? null) !== true
            && $providerMessageId === null;
        $accepted = $notRefused && !$unconfirmed;
        $crmResult = null;

        if ($notRefused) {
            if ($channel === 'operations') {
                $crmResult = app(
                    \App\Services\WhatsApp\OperationsMessageIngestionService::class
                )->outgoing(
                    [
                        'number' => '+' . $toNumber,
                        'name' => $data['name']
                            ?? $data['customer_name']
                            ?? null,
                        'message' => $storedBody,
                        'message_type' => $messageType,
                        'message_at' => now()->toIso8601String(),
                        'status' => data_get(
                            $result,
                            'metaResponse.messages.0.message_status'
                        ) ?? data_get($result, 'status') ?? 'accepted',
                        'raw_payload' => [
                            'crm_outbound' => true,
                            'channel' => 'operations',
                            'provider_response' => SecretRedactor::array($result, [$apiToken]),
                        ],
                    ],
                    (string) $data['agent_user_id'],
                    $providerMessageId,
                    $data['conversation_id'] ?? null
                );
            } else {
                // Existing Sales flow preserved.
                $crmResult = $this->ingestionService->process([
                    'message_id' => $providerMessageId,
                    'chat_id' => $data['chat_id'] ?? null,
                    'number' => $toNumber,
                    'customer_name' =>
                        $data['name']
                        ?? $data['customer_name']
                        ?? null,
                    'message' => $storedBody,
                    'message_type' => $messageType,
                    'direction' => 'outgoing',
                    'message_at' => now()->toIso8601String(),
                    'status' => data_get(
                        $result,
                        'metaResponse.messages.0.message_status'
                    ) ?? ($unconfirmed ? 'unconfirmed' : (data_get($result, 'status') ?? 'sent')),
                    'agent_user_id' =>
                        $data['agent_user_id']
                        ?? $data['crm_user_id']
                        ?? null,
                    'lead_id' => $data['lead_id'] ?? null,
                    'raw_payload' => [
                        'crm_outbound' => true,
                        // Audit copy without credentials; the provider request itself is unchanged.
                        'whatcrm_request' => SecretRedactor::array($payload, [$apiToken]),
                        'whatcrm_response' => SecretRedactor::array($result, [$apiToken]),
                    ],
                ]);
            }
        }

        return [
            'success' => $accepted,
            'http_status' => $response->status(),
            'provider_message_id' => $providerMessageId,
            'conversation_id' => data_get(
                $crmResult,
                'conversation_id'
            ),
            'contact_id' => data_get($crmResult, 'contact_id'),
            'crm_message_id' => data_get($crmResult, 'message_id'),
            'duplicate' => (bool) data_get(
                $crmResult,
                'duplicate',
                false
            ),
            'whatcrm_response' => SecretRedactor::array($result, [$apiToken]),
        ] + ($unconfirmed ? [
            'code' => self::UNCONFIRMED,
            'message' => 'WhatCRM did not confirm this message. It may have been delivered: check WhatsApp before sending it again.',
        ] : []);
    }


private function outboundCustomerWindow(
    array $data,
    string $channel,
    string $toNumber
): array {
    $conversationId = trim(
        (string) ($data['conversation_id'] ?? '')
    );

    $query = WhatsAppConversation::query()
        ->with('contact')
        ->where('channel', $channel);

    if ($conversationId !== '') {
        // Explicit conversation IDs must match the requested channel.
        $conversation = $query
            ->whereKey($conversationId)
            ->first();
    } else {
        // Never borrow the other channel's window.
        
        $countryCode = \App\Support\WhatsAppPhoneNumber::countryDigits(
            $data['country_code']
                ?? $data['whatsapp_country_code']
                ?? $data['contact_country_code']
                ?? null
        );

        $phoneCandidates = $channel === 'operations' && strlen($toNumber) <= 10
            ? ['+' . $toNumber]
            : [$toNumber];

        // Support legacy contacts stored as 10-digit Indian numbers.
        if (
            $countryCode === '91'
            && str_starts_with($toNumber, '91')
            && strlen($toNumber) === 12
        ) {
            $phoneCandidates[] = substr($toNumber, 2);
        }

        $conversation = $query
            ->whereHas('contact', function ($contactQuery) use (
                $phoneCandidates
            ) {
                $contactQuery->whereIn(
                    'normalized_phone',
                    array_unique($phoneCandidates)
                );
            })
            ->first();
    }

    if (!$conversation || !$conversation->contact) {
        return [
            'open' => false,
            'expires_at' => null,
            'reason' => 'conversation_not_found',
        ];
    }

    // An explicit ID must never authorize a different phone number.
    try {
        $contactNumber = $channel === 'operations'
            ? substr(app(\App\Services\WhatsApp\OperationsConversationAddress::class)->recipient($conversation), 1)
            : $this->formatOutboundPhone(
            (string) (
                $conversation->contact->normalized_phone
                ?: $conversation->contact->raw_phone
            )
        );
    } catch (\InvalidArgumentException $exception) {
        return [
            'open' => false,
            'expires_at' => null,
            'reason' => 'invalid_contact_number',
        ];
    }

    if ($contactNumber !== $toNumber) {
        return [
            'open' => false,
            'expires_at' => null,
            'reason' => 'contact_mismatch',
        ];
    }

    return app(CustomerServiceWindow::class)
        ->status($conversation);
}

    private function storedBody(
        string $messageType,
        string $body,
        array $data
    ): string {
        if ($messageType === 'text') {
            return $body;
        }

        $caption = trim(
            (string) (
                $data['caption']
                ?? $data['message']
                ?? $data['body']
                ?? ''
            )
        );

        if ($caption !== '') {
            return $caption;
        }

        if ($messageType === 'location') {
            return trim(
                (string) (
                    $data['name']
                    ?? data_get($data, 'location.name')
                    ?? 'Shared location'
                )
            );
        }

        if ($messageType === 'contacts') {
            return 'Shared contact';
        }

        return '[' . ucfirst($messageType) . ']';
    }

    private function messagePayload(
        string $toNumber,
        string $messageType,
        string $body,
        array $data
    ): array {
        $payload = [
            'messageObject' => [
                'messaging_product' => 'whatsapp',
                'to' => $toNumber,
                'type' => $messageType,
            ],
        ];

        $contentKey = $this->contentKey($messageType);
        $content = $this->contentForType(
            $messageType,
            $body,
            $data
        );

        $payload['messageObject'][$contentKey] = $content;

        return $payload;
    }

    private function contentForType(
        string $messageType,
        string $body,
        array $data
    ) {
        if ($messageType === 'text') {
            return [
                'body' => $body,
            ];
        }

        if (
            in_array(
                $messageType,
                [
                    'image',
                    'video',
                    'audio',
                ],
                true
            )
        ) {
            $link = trim(
                (string) (
                    $data['media_url']
                    ?? $data['link']
                    ?? $data[$messageType . '_url']
                    ?? ''
                )
            );

            if ($link === '') {
                throw new InvalidArgumentException(
                    ucfirst($messageType) . ' URL is required.'
                );
            }

            $content = [
                'link' => $link,
            ];

            $caption = trim(
                (string) (
                    $data['caption']
                    ?? $body
                    ?? ''
                )
            );

            if ($caption !== '') {
                $content['caption'] = $caption;
            }

            return $content;
        }

        if ($messageType === 'contacts') {
            $contacts =
                $data['contacts']
                ?? $data['contact']
                ?? null;

            if (is_string($contacts)) {
                $decoded = json_decode($contacts, true);
                $contacts = is_array($decoded) ? $decoded : null;
            }

            if (!is_array($contacts) || empty($contacts)) {
                throw new InvalidArgumentException(
                    'Contact payload is required.'
                );
            }

            return array_is_list($contacts)
                ? $contacts
                : [$contacts];
        }

        if ($messageType === 'location') {
            $latitude =
                $data['latitude']
                ?? data_get($data, 'location.latitude');
            $longitude =
                $data['longitude']
                ?? data_get($data, 'location.longitude');

            if (
                !is_numeric($latitude)
                || !is_numeric($longitude)
            ) {
                throw new InvalidArgumentException(
                    'Location latitude and longitude are required.'
                );
            }

            $location = [
                'latitude' => (float) $latitude,
                'longitude' => (float) $longitude,
            ];

            foreach (
                [
                    'name',
                    'address',
                ]
                as $field
            ) {
                $value = trim(
                    (string) (
                        $data[$field]
                        ?? data_get($data, 'location.' . $field)
                        ?? ''
                    )
                );

                if ($value !== '') {
                    $location[$field] = $value;
                }
            }

            return $location;
        }

        throw new InvalidArgumentException(
            'Unsupported WhatsApp message type.'
        );
    }

    private function contentKey(string $messageType): string
    {
        return $messageType === 'contacts'
            ? 'contacts'
            : $messageType;
    }

    private function templateBodyValues(array $data): array
    {
        $bodyValues =
            $data['body_values']
            ?? $data['exampleArr']
            ?? [];

        if (is_string($bodyValues)) {
            $decoded = json_decode($bodyValues, true);
            $bodyValues = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($bodyValues)) {
            throw new InvalidArgumentException(
                'WhatCRM template body values must be an array.'
            );
        }

        return array_map(
            fn ($value) => trim((string) $value),
            array_values($bodyValues)
        );
    }

    private function templateMessageUrl(array $data = []): string
    {
        $apiUrl =
            $data['api_url']
            ?? $data['template_message_url']
            ?? null;

        if (trim((string) $apiUrl) === '') {
            $apiUrl =
                config('whatcrm.template_message_url')
                ?: config('services.whatscrm.api_url')
                ?: config('services.operations_ride_alert.api_url')
                ?: '';
        }

        return trim((string) $apiUrl);
    }

    private function templateMessageToken(array $data = []): string
    {
        $apiToken =
            $data['api_token']
            ?? $data['template_message_token']
            ?? null;

        if (trim((string) $apiToken) === '') {
            $apiToken =
                config('whatcrm.template_message_token')
                ?: config('services.whatscrm.api_token')
                ?: config('services.operations_ride_alert.api_key')
                ?: config('services.operations_ride_alert.token')
                ?: '';
        }

        return trim((string) $apiToken);
    }

    private function normalizeMessageType($messageType): string
    {
        $messageType = strtolower(
            trim((string) $messageType)
        );

        if ($messageType === '') {
            return 'text';
        }

        if ($messageType === 'contact') {
            return 'contacts';
        }

        return $messageType;
    }

    private function formatOutboundPhone(
        string $phone,
        ?string $countryCode = null
    ): string
    {
        return WhatsAppPhoneNumber::e164(
            $phone,
            $countryCode,
            false
        );
    }

    private function urlWithToken(
        string $url,
        string $token
    ): string {
        $separator =
            str_contains($url, '?')
                ? '&'
                : '?';

        return $url . $separator . 'token=' . urlencode($token);
    }

    private function providerMessageId(array $response): ?string
    {
        return data_get($response, 'metaResponse.messages.0.id')
            ?? data_get($response, 'messages.0.id')
            ?? data_get($response, 'message_id')
            ?? data_get($response, 'id');
    }
}
