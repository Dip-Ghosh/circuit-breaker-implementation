<?php

namespace App\Shared\Messaging;

/**
 * Publishes an envelope to ecommerce.events without an outbox. Used only for
 * best-effort events (activity.tracked): returns false instead of throwing
 * when the broker is unreachable or does not confirm.
 */
interface EventPublisher
{
    /** @param array<string, mixed> $envelope */
    public function publish(array $envelope): bool;
}
