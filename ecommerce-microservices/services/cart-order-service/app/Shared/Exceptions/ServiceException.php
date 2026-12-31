<?php

namespace App\Shared\Exceptions;

use RuntimeException;

/**
 * An expected error with its HTTP status and CONTRACTS §2.2 code, rendered as
 * {"message", "code", "errors"?, "details"?, "correlation_id"}. Messages are written for customers.
 */
class ServiceException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  field => messages (validation-style)
     * @param  array<string, mixed>  $details  machine-readable context
     * @param  array<string, string>  $headers  extra response headers (Retry-After, ...)
     */
    public function __construct(
        string $message,
        public readonly int $status = 422,
        public readonly string $errorCode = 'VALIDATION_FAILED',
        public readonly array $errors = [],
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    /** @param array<string, mixed> $details */
    public static function unavailable(string $message = 'This service is temporarily unavailable. Please try again shortly.', array $details = [], int $retryAfter = 5): self
    {
        return new self($message, 503, 'SERVICE_UNAVAILABLE', [], $details, ['Retry-After' => (string) $retryAfter]);
    }

    /** @param array<string, mixed> $details */
    public static function conflict(string $message, string $code = 'CONFLICT', array $details = [], array $headers = []): self
    {
        return new self($message, 409, $code, [], $details, $headers);
    }

    public static function notFound(string $message = 'We could not find what you were looking for.'): self
    {
        return new self($message, 404, 'NOT_FOUND');
    }

    public static function forbidden(string $message = 'You do not have permission to do this.'): self
    {
        return new self($message, 403, 'FORBIDDEN');
    }

    public static function unauthenticated(string $message = 'Please sign in to continue.'): self
    {
        return new self($message, 401, 'UNAUTHENTICATED');
    }

    /**
     * A validation failure on one field.
     *
     * @param  array<string, mixed>  $details
     */
    public static function invalid(string $field, string $message, array $details = []): self
    {
        return new self($message, 422, 'VALIDATION_FAILED', [$field => [$message]], $details);
    }
}
