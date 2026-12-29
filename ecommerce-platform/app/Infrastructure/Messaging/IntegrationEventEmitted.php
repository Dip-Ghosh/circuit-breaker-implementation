<?php

namespace App\Infrastructure\Messaging;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * An event that did not reach RabbitMQ (disabled or unreachable). Dispatched
 * only after the surrounding database transaction commits, so listeners never
 * see an order that was rolled back.
 */
final class IntegrationEventEmitted implements ShouldDispatchAfterCommit
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $routingKey,
        public readonly array $payload,
        public readonly string $eventId,
    ) {}
}
