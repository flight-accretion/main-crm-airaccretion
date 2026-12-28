<?php

namespace App\Services\MetaCatalog;

use RuntimeException;

/**
 * Sanitized Meta Graph failure. Never contains the access token, a request
 * URL or a response body.
 */
class MetaCatalogException extends RuntimeException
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
