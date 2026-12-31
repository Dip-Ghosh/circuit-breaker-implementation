<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use Throwable;

/**
 * Dispatched (as a Laravel event) after a handler failed and its transaction rolled back, so a
 * service can record the failure somewhere durable, e.g. attempts on the row it was processing.
 */
final class MessageHandlingFailed
{
    /** @param array<string, mixed> $envelope */
    public function __construct(
        public readonly string $queue,
        public readonly array $envelope,
        public readonly Throwable $error,
        public readonly int $attempt,
        public readonly bool $deadLettered,
    ) {}
}
