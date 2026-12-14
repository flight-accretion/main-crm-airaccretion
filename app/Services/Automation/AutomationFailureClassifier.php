<?php

namespace App\Services\Automation;

use App\Exceptions\AiProviderCircuitOpenException;
use App\Exceptions\AiProviderException;
use App\Support\SecretRedactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Classifies failures into stable categories with a sanitized description.
 *
 * HTTP status is taken only from structured sources (an explicit argument,
 * AiProviderException::$statusCode or an HTTP client response). Exception
 * codes are never treated as HTTP status codes.
 */
class AutomationFailureClassifier
{
    public const INVALID_INPUT = 'invalid_input';
    public const INVALID_RESPONSE = 'invalid_response';
    public const AUTHENTICATION = 'authentication_failed';
    public const BILLING = 'billing_required';
    public const PERMISSION = 'permission_denied';
    public const RESOURCE_NOT_FOUND = 'resource_not_found';
    public const RATE_LIMIT = 'rate_limit';
    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';
    public const CONNECTION = 'connection_failure';
    public const TIMEOUT = 'execution_timeout';
    public const MAX_ATTEMPTS = 'maximum_attempts_exceeded';
    public const CIRCUIT_OPEN = 'circuit_open';
    public const CONFIGURATION = 'configuration_error';
    public const UNKNOWN = 'unclassified_exception';

    /** Categories that will not succeed by simply repeating the same call. */
    public const PERMANENT = [
        self::INVALID_INPUT,
        self::AUTHENTICATION,
        self::BILLING,
        self::PERMISSION,
        self::RESOURCE_NOT_FOUND,
        self::CONFIGURATION,
    ];

    /** Categories that describe the provider (not the individual record). */
    public const PROVIDER_SCOPED = [
        self::AUTHENTICATION,
        self::BILLING,
        self::PERMISSION,
        self::RESOURCE_NOT_FOUND,
        self::RATE_LIMIT,
        self::PROVIDER_UNAVAILABLE,
        self::CONNECTION,
        self::TIMEOUT,
        self::CIRCUIT_OPEN,
    ];

    public function classify(Throwable $exception, ?int $httpStatus = null): array
    {
        if ($exception instanceof AiProviderCircuitOpenException) {
            return $this->result(self::CIRCUIT_OPEN, $exception->retryable, 'warning',
                'Provider call not sent: circuit open (' . $exception->category . ').');
        }

        $httpStatus = $httpStatus ?? $this->statusFrom($exception);
        $message = strtolower($exception->getMessage());
        $type = strtolower(get_class($exception));

        if ($exception instanceof MaxAttemptsExceededException || str_contains($type, 'maxattempts')) {
            return $this->result(self::MAX_ATTEMPTS, false, 'critical', 'Maximum execution attempts exhausted.');
        }

        if (
            $exception instanceof \JsonException
            || str_contains($message, 'unable to encode')
            || str_contains($message, 'malformed utf-8')
        ) {
            return $this->result(self::INVALID_INPUT, false, 'warning', 'Input encoding or validation failed.');
        }

        // Gemini reports an invalid API key as HTTP 400 INVALID_ARGUMENT.
        if ($httpStatus === 400 && (str_contains($message, 'api key not valid') || str_contains($message, 'api_key_invalid'))) {
            return $this->result(self::AUTHENTICATION, false, 'critical', 'Provider authentication failed.');
        }

        switch ($httpStatus) {
            case 400:
            case 422:
                return $this->result(self::INVALID_INPUT, false, 'warning', 'Provider rejected the request as invalid.');
            case 401:
                return $this->result(self::AUTHENTICATION, false, 'critical', 'Provider authentication failed.');
            case 402:
                return $this->result(self::BILLING, false, 'critical', 'Provider billing or credit issue.');
            case 403:
                return $this->result(self::PERMISSION, false, 'critical', 'Provider access denied.');
            case 404:
                return $this->result(self::RESOURCE_NOT_FOUND, false, 'critical', 'Provider resource or model not found.');
            case 408:
                return $this->result(self::TIMEOUT, true, 'warning', 'Provider request timed out.');
            case 429:
                return $this->result(self::RATE_LIMIT, true, 'warning', 'Provider rate limit reached.');
        }

        if ($httpStatus !== null && $httpStatus >= 500 && $httpStatus <= 599) {
            return $this->result(self::PROVIDER_UNAVAILABLE, true, 'warning', 'Provider service unavailable.');
        }

        if (
            $exception instanceof ConnectionException
            || str_contains($type, 'connectexception')
            || str_contains($message, 'could not connect')
            || str_contains($message, 'connection refused')
            || str_contains($message, 'could not resolve host')
        ) {
            if (str_contains($message, 'timed out') || str_contains($message, 'timeout')) {
                return $this->result(self::TIMEOUT, true, 'warning', 'External request timed out.');
            }

            return $this->result(self::CONNECTION, true, 'warning', 'External connection failed.');
        }

        if (str_contains($type, 'timeout') || str_contains($message, 'timed out')) {
            return $this->result(self::TIMEOUT, true, 'warning', 'Execution timed out.');
        }

        if (
            str_contains($message, 'not configured')
            || str_contains($message, 'is inactive')
            || str_contains($message, 'has no api key')
            || str_contains($message, 'unsupported ai provider')
            || str_contains($message, 'agent is unavailable')
        ) {
            return $this->result(self::CONFIGURATION, false, 'critical', 'Automation configuration is incomplete or disabled.');
        }

        if ($exception instanceof AiProviderException && !$exception->retryable) {
            return $this->result(self::INVALID_RESPONSE, false, 'warning', 'Provider response could not be used.');
        }

        return $this->result(self::UNKNOWN, null, 'warning', 'Execution raised ' . class_basename($exception) . '.');
    }

    public function statusFrom(Throwable $exception): ?int
    {
        for ($e = $exception; $e; $e = $e->getPrevious()) {
            if ($e instanceof AiProviderException && $e->statusCode) {
                return (int) $e->statusCode;
            }

            if ($e instanceof RequestException && $e->response) {
                return (int) $e->response->status();
            }
        }

        return null;
    }

    /**
     * Sanitized excerpt for operators. Only messages produced by CRM-owned
     * provider exceptions are kept (credentials, e-mail addresses and long
     * digit runs masked); arbitrary exception text is never stored.
     */
    public function safeDetail(Throwable $exception): ?string
    {
        if (!$exception instanceof AiProviderException) {
            return null;
        }

        return self::sanitize($exception->getMessage(), 300);
    }

    public static function sanitize(?string $text, int $limit = 500): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $text = SecretRedactor::string($text);
        // Secrets first: the number mask would otherwise split a key and leave fragments.
        $text = preg_replace('/\b(AIza[0-9A-Za-z_-]{10,}|sk-[A-Za-z0-9_-]{10,})\b/', '[secret]', $text) ?? $text;
        // Any other long mixed letter/digit token (unknown key or token formats).
        $text = preg_replace('/\b(?=[A-Za-z0-9_-]*\d)(?=[A-Za-z0-9_-]*[A-Za-z])[A-Za-z0-9_-]{32,}\b/', '[secret]', $text) ?? $text;
        $text = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $text) ?? $text;
        $text = preg_replace('/\+?\d[\d\s-]{6,}\d/', '[number]', $text) ?? $text;

        return Str::limit(trim($text), $limit, '');
    }

    private function result(string $type, ?bool $retryable, string $severity, string $message): array
    {
        return [
            'error_type' => $type,
            'retryable' => $retryable,
            'severity' => $severity,
            'safe_message' => $message,
        ];
    }
}
