<?php

namespace App\Exceptions;

/**
 * Raised instead of calling an AI provider whose circuit is open. Extends
 * AiProviderException so every existing caller handles it as a provider
 * failure; no request is sent to the provider.
 */
class AiProviderCircuitOpenException extends AiProviderException
{
    public function __construct(
        public string $category,
        bool $retryable,
        public ?string $openUntil = null
    ) {
        parent::__construct(
            'AI provider temporarily blocked after repeated ' . str_replace('_', ' ', $category)
                . ' failures; request not sent.',
            $retryable,
            null
        );
    }
}
