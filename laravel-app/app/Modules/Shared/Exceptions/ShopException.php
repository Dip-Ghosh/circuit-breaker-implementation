<?php

namespace App\Modules\Shared\Exceptions;

use RuntimeException;

/**
 * An expected business error with the HTTP status to answer it with, for
 * example "only 3 left in stock" (422) or "item not in your cart" (404).
 *
 * Rendered as JSON `{"message": ...}` by bootstrap/app.php, so controllers
 * do not need try/catch blocks. Extends RuntimeException so existing callers
 * that catch RuntimeException keep working.
 */
class ShopException extends RuntimeException
{
    public function __construct(string $message, private readonly int $status = 422)
    {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->status;
    }

    public static function notFound(string $message): self
    {
        return new self($message, 404);
    }

    public static function unprocessable(string $message): self
    {
        return new self($message, 422);
    }
}
