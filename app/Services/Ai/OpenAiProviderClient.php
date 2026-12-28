<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenAiProviderClient
    implements AiProviderClientInterface
{
    public function generate(
        string $model,
        string $apiKey,
        string $instructions,
        string $input
    ): string {
        $response =
            Http::timeout(
                (int) config(
                    'whatcrm.timeout',
                    20
                )
            )
                ->acceptJson()
                ->asJson()
                ->withToken($apiKey)
                ->post(
                    (string) config(
                        'whatcrm.openai_responses_url',
                        'https://api.openai.com/v1/responses'
                    ),
                    [
                        'model' =>
                            $model,

                        'instructions' =>
                            $instructions,

                        'input' =>
                            $input,
                    ]
                );

        if (!$response->successful()) {
            // Same message, RuntimeException parent and retry behaviour as
            // before: every HTTP failure stays retryable, so callers that
            // rethrow retryable errors keep retrying 4xx as they always did.
            // The status code is for OBSERVATIONAL classification only
            // (AutomationFailureClassifier reads statusCode, not retryable).
            throw new \App\Exceptions\AiProviderException(
                'AI provider request failed.',
                true,
                (int) $response->status()
            );
        }

        $payload =
            $response->json() ?: [];

        $outputText =
            data_get(
                $payload,
                'output_text'
            );

        if (
            is_string($outputText)
            &&
            trim($outputText) !== ''
        ) {
            return trim(
                $outputText
            );
        }

        $parts = [];

        foreach (
            (array) data_get(
                $payload,
                'output',
                []
            )
            as $item
        ) {
            foreach (
                (array) data_get(
                    $item,
                    'content',
                    []
                )
                as $content
            ) {
                $text =
                    data_get(
                        $content,
                        'text'
                    );

                if (
                    is_string($text)
                    &&
                    trim($text) !== ''
                ) {
                    $parts[] =
                        trim($text);
                }
            }
        }

        $text =
            trim(
                implode(
                    PHP_EOL,
                    $parts
                )
            );

        if ($text === '') {
            throw new RuntimeException(
                'AI provider returned an empty response.'
            );
        }

        return $text;
    }

    /**
     * Optional, opt-in variant used only by the WhatsApp AI assistant: same
     * endpoint and error behaviour as generate(), plus an optional
     * max_output_tokens cap and the provider-REPORTED usage. generate() is
     * unchanged, so other AI consumers keep their exact request payload.
     *
     * @return array{text:string, status:?string, incomplete_reason:?string, model:?string, usage:array{input_tokens:?int, output_tokens:?int, total_tokens:?int, reported:bool}}
     */
    public function generateWithMetadata(
        string $model,
        string $apiKey,
        string $instructions,
        string $input,
        array $options = []
    ): array {
        $payload = [
            'model' => $model,
            'instructions' => $instructions,
            'input' => $input,
        ];

        $maxOutputTokens = (int) ($options['max_output_tokens'] ?? 0);

        if ($maxOutputTokens > 0) {
            $payload['max_output_tokens'] = $maxOutputTokens;
        }

        // The caller may set its own timeout; otherwise the shared one applies.
        $timeout = (int) ($options['timeout_seconds'] ?? 0);

        $response = Http::timeout($timeout > 0 ? $timeout : (int) config('whatcrm.timeout', 20))
            ->acceptJson()
            ->asJson()
            ->withToken($apiKey)
            ->post(
                (string) config('whatcrm.openai_responses_url', 'https://api.openai.com/v1/responses'),
                $payload
            );

        if (!$response->successful()) {
            throw new \App\Exceptions\AiProviderException(
                'AI provider request failed.',
                true,
                (int) $response->status()
            );
        }

        $body = $response->json() ?: [];
        $text = data_get($body, 'output_text');

        if (!is_string($text) || trim($text) === '') {
            $parts = [];

            foreach ((array) data_get($body, 'output', []) as $item) {
                foreach ((array) data_get($item, 'content', []) as $content) {
                    $part = data_get($content, 'text');

                    if (is_string($part) && trim($part) !== '') {
                        $parts[] = trim($part);
                    }
                }
            }

            $text = implode(PHP_EOL, $parts);
        }

        $usage = (array) data_get($body, 'usage', []);
        $tokens = fn (string $key) => is_numeric($usage[$key] ?? null) ? (int) $usage[$key] : null;

        return [
            'text' => trim((string) $text),
            'status' => is_string(data_get($body, 'status')) ? data_get($body, 'status') : null,
            'incomplete_reason' => is_string(data_get($body, 'incomplete_details.reason'))
                ? data_get($body, 'incomplete_details.reason')
                : null,
            'model' => is_string(data_get($body, 'model')) ? data_get($body, 'model') : $model,
            'usage' => [
                'input_tokens' => $tokens('input_tokens'),
                'output_tokens' => $tokens('output_tokens'),
                'total_tokens' => $tokens('total_tokens'),
                'reported' => $tokens('input_tokens') !== null || $tokens('total_tokens') !== null,
            ],
        ];
    }

    public function testConnection(
        string $model,
        string $apiKey
    ): void {
        $this->generate(
            $model,
            $apiKey,
            'Reply exactly with OK.',
            'Connection test.'
        );
    }
}