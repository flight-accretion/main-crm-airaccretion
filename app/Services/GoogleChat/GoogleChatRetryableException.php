<?php

namespace App\Services\GoogleChat;

use RuntimeException;

/**
 * A Google Chat import failed for a reason that is expected to pass
 * (Google 5xx/429/timeout, network error, message lock held by another worker).
 */
class GoogleChatRetryableException extends RuntimeException
{
    public static function wrap(\Throwable $previous, string $reason): self
    {
        return new self($reason, 0, $previous);
    }
}
