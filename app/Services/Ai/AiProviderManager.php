<?php

namespace App\Services\Ai;

use App\Models\AiModelProfile;
use App\Services\Automation\ProviderCircuitBreaker;
use RuntimeException;
use Throwable;

class AiProviderManager
{
    public function generate(
        AiModelProfile $profile,
        string $instructions,
        string $input
    ): string {
        if (!$profile->enabled) {
            throw new RuntimeException(
                'Selected AI Model Profile is inactive.'
            );
        }

        $apiKey =
            $profile->apiKey();

        if (!$apiKey) {
            throw new RuntimeException(
                'Selected AI Model Profile has no API key.'
            );
        }

        return $this->protect(
            $profile,
            $apiKey,
            fn () => $this
                ->client(
                    $profile->provider
                )
                ->generate(
                    $profile->model,
                    $apiKey,
                    $instructions,
                    $input
                )
        );
    }

    public function generateStructured(
        AiModelProfile $profile,
        string $instructions,
        string $input,
        array $responseSchema
    ): array {
        return $this->generateDetailed(
            $profile,
            $instructions,
            $input,
            [
                'response_schema' =>
                    $responseSchema,
            ]
        );
    }

    public function generateDetailed(
        AiModelProfile $profile,
        string $instructions,
        string $input,
        array $options = []
    ): array {
        if (!$profile->enabled) {
            throw new RuntimeException(
                'Selected AI Model Profile is inactive.'
            );
        }

        $apiKey =
            $profile->apiKey();

        if (!$apiKey) {
            throw new RuntimeException(
                'Selected AI Model Profile has no API key.'
            );
        }

        $client =
            $this->client(
                $profile->provider
            );

        if (
            !$client instanceof
                AiProviderDetailedClientInterface
        ) {
            throw new RuntimeException(
                'Selected AI provider does not support structured lead scoring.'
            );
        }

        return $this->protect(
            $profile,
            $apiKey,
            fn () => $client
                ->generateDetailed(
                    $profile->model,
                    $apiKey,
                    $instructions,
                    $input,
                    $options
                )
        );
    }

    /**
     * Opt-in metadata variant (WhatsApp AI only). Providers that implement
     * generateWithMetadata() receive the options (e.g. max_output_tokens) and
     * report usage; every other provider falls back to the unchanged
     * generate() call and usage is returned as unknown (null), never zero.
     */
    public function generateWithMetadata(
        AiModelProfile $profile,
        string $instructions,
        string $input,
        array $options = []
    ): array {
        if (!$profile->enabled) {
            throw new RuntimeException(
                'Selected AI Model Profile is inactive.'
            );
        }

        $apiKey = $profile->apiKey();

        if (!$apiKey) {
            throw new RuntimeException(
                'Selected AI Model Profile has no API key.'
            );
        }

        $client = $this->client($profile->provider);

        if (method_exists($client, 'generateWithMetadata')) {
            return $this->protect(
                $profile,
                $apiKey,
                fn () => $client->generateWithMetadata($profile->model, $apiKey, $instructions, $input, $options)
            );
        }

        $text = $this->protect(
            $profile,
            $apiKey,
            fn () => $client->generate($profile->model, $apiKey, $instructions, $input)
        );

        return [
            'text' => $text,
            'status' => null,
            'incomplete_reason' => null,
            'model' => $profile->model,
            'usage' => ['input_tokens' => null, 'output_tokens' => null, 'total_tokens' => null, 'reported' => false],
        ];
    }

    /**
     * Monitoring around every provider call: provider failures/recoveries
     * are always recorded; circuit ENFORCEMENT applies only when
     * automation_monitoring.circuit_breaker.enabled is true (default false).
     * Persistent circuit breaker around every provider call. Scope is the
     * provider + model profile + model; the fingerprint changes when the
     * provider, model or API key changes (verified configuration change).
     * Breaker storage problems never block a call; an open circuit throws
     * AiProviderCircuitOpenException (an AiProviderException) without
     * sending any request.
     */
    private function protect(
        AiModelProfile $profile,
        string $apiKey,
        callable $call
    ) {
        $breaker = app(ProviderCircuitBreaker::class);
        $provider = strtolower(trim((string) $profile->provider));
        $scope = $breaker->scope(
            'ai:' . $provider,
            'generation',
            $profile->id . '|' . $profile->model,
            ucfirst($provider) . ' / ' . ($profile->name ?: 'profile') . ' / ' . $profile->model,
            hash('sha256', $provider . '|' . $profile->model . '|' . hash('sha256', $apiKey))
        );

        $startedAt = now();
        // Enforcement is off by default: beforeCall() then returns null and
        // never throws, so the provider call is made exactly as before.
        $probe = $breaker->beforeCall($scope);

        try {
            $result = $call();
        } catch (Throwable $exception) {
            // Observation (always) and enforcement (only when enabled) never
            // replace or swallow the original exception.
            $breaker->observeFailure($scope, $exception);
            $breaker->afterFailure($scope, $exception, $probe);

            throw $exception;
        }

        $breaker->observeSuccess($scope, $startedAt);
        $breaker->afterSuccess($scope, $startedAt, $probe);

        return $result;
    }

    public function test(
        string $provider,
        string $model,
        string $apiKey
    ): void {
        if (
            trim($apiKey) === ''
        ) {
            throw new RuntimeException(
                'API key is required.'
            );
        }

        if (
            trim($model) === ''
        ) {
            throw new RuntimeException(
                'Model is required.'
            );
        }

        $this
            ->client($provider)
            ->testConnection(
                $model,
                $apiKey
            );
    }

    public function client(
        string $provider
    ): AiProviderClientInterface {
        switch (
            strtolower(
                trim($provider)
            )
        ) {
            case 'openai':
                return app(
                    OpenAiProviderClient::class
                );

            case 'gemini':
                return app(
                    GeminiProviderClient::class
                );

            default:
                throw new RuntimeException(
                    'Unsupported AI provider.'
                );
        }
    }
}
