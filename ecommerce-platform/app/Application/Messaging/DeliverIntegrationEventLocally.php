<?php

namespace App\Application\Messaging;

use App\Infrastructure\Messaging\IntegrationEventEmitted;

/** Handles events in-process when they could not go through RabbitMQ. */
class DeliverIntegrationEventLocally
{
    public function __construct(
        private readonly IntegrationEventRouter $router,
    ) {}

    public function handle(IntegrationEventEmitted $event): void
    {
        $this->router->deliverToSubscribers($event->routingKey, $event->payload);
    }
}
