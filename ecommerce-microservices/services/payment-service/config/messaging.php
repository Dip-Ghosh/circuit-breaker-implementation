<?php

use App\Payments\Handlers\InventoryReservedHandler;
use App\Payments\Handlers\OrderCancelledHandler;
use App\Payments\Handlers\OrderPlacedHandler;
use App\Payments\Handlers\ReservationFailedHandler;

/*
|--------------------------------------------------------------------------
| Messaging (RabbitMQ)
|--------------------------------------------------------------------------
|
| Every service publishes to one durable topic exchange. The routing key is
| the event type ("order.placed"). Each service owns ONE durable queue named
| after itself, bound to the event types it subscribes to, with its own
| dead-letter queue. See docs/EVENTS.md at the repository root.
|
| Events are never published straight from a request: they are written to
| the `outbox_messages` table in the same database transaction as the change
| that caused them, and `php artisan messaging:work` relays them.
|
*/

return [
    'service' => env('SERVICE_NAME', 'payment-service'),

    'connection' => [
        'host' => env('RABBITMQ_HOST', '127.0.0.1'),
        'port' => (int) env('RABBITMQ_PORT', 5672),
        'user' => env('RABBITMQ_USER', 'guest'),
        'password' => env('RABBITMQ_PASSWORD', 'guest'),
        'vhost' => env('RABBITMQ_VHOST', '/'),
        'heartbeat' => (int) env('RABBITMQ_HEARTBEAT', 30),
        'connection_timeout' => (float) env('RABBITMQ_CONNECTION_TIMEOUT', 3.0),
        'read_write_timeout' => (float) env('RABBITMQ_READ_WRITE_TIMEOUT', 65.0),
    ],

    'exchange' => env('RABBITMQ_EXCHANGE', 'ecommerce.events'),
    'dead_letter_exchange' => env('RABBITMQ_DLX', 'ecommerce.dlx'),

    // The queue this service consumes from; defaults to "<service>.events".
    'queue' => env('RABBITMQ_QUEUE'),

    // A failed message is retried this many times (with back-off) before
    // it is dead-lettered to "<queue>.dlq".
    'max_attempts' => (int) env('MESSAGING_MAX_ATTEMPTS', 5),
    'prefetch' => (int) env('MESSAGING_PREFETCH', 10),

    // Outbox relay: rows per batch and how often the worker polls.
    'outbox_batch' => (int) env('OUTBOX_BATCH', 100),
    'outbox_poll_seconds' => (float) env('OUTBOX_POLL_SECONDS', 1.0),

    /*
    | Event type => handler class (implements App\Shared\Messaging\EventHandler).
    | Wildcards follow AMQP topic rules ("order.*").
    */
    'subscriptions' => [
        'order.placed' => [OrderPlacedHandler::class],
        'inventory.reserved' => [InventoryReservedHandler::class],
        'inventory.reservation_failed' => [ReservationFailedHandler::class],
        'order.cancelled' => [OrderCancelledHandler::class],
    ],
];
