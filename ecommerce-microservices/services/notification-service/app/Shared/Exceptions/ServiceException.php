<?php

namespace App\Shared\Exceptions;

use RuntimeException;

/**
 * An expected business error with an HTTP status, rendered as
 * {"message": "...", "errors": {...}}. Anything else becomes a generic 500.
 */
class ServiceException extends RuntimeException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(string $message, public readonly int $status = 422, public readonly array $errors = [])
    {
        parent::__construct($message);
    }

    public static function notFound(string $message = 'Not found.'): self
    {
        return new self($message, 404);
    }

    public static function conflict(string $message): self
    {
        return new self($message, 409);
    }

    public static function unavailable(string $message): self
    {
        return new self($message, 503);
    }
}
