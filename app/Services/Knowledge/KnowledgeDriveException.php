<?php

namespace App\Services\Knowledge;

use RuntimeException;

/**
 * Sanitized Drive failure: the message is a fixed code-like phrase and never
 * contains tokens, URLs with credentials or document content.
 */
class KnowledgeDriveException extends RuntimeException
{
    private string $errorCode;

    public function __construct(string $errorCode, string $message)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
