<?php

use App\Inventory\Handlers\OrderCancelledHandler;
use App\Inventory\Handlers\OrderCreatedHandler;
use App\Inventory\Handlers\OrderStatusChangedHandler;
use App\Inventory\Handlers\PaymentFailedHandler;
use App\Inventory\Handlers\PaymentSucceededHandler;
use App\Inventory\Handlers\ProductDeletedHandler;
use App\Inventory\Handlers\ProductUpsertedHandler;

/*
| RabbitMQ (CONTRACTS §4 and §6). Events are never published from a request:
| they are written to outbox_messages in the same transaction as the change,
| and `php artisan messaging:work` relays them and consumes our queue.
*/

return [
    'service' => env('SERVICE_NAME', 'inventory-service'),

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

    'exchange' => 'ecommerce.events',
    'dead_letter_exchange' => 'ecommerce.dlx',

    // Queue name => routing keys bound on ecommerce.events (exactly CONTRACTS §6).
    'queues' => [
        env('MESSAGING_QUEUE', 'inventory.events') => [
            'product.created',
            'product.updated',
            'product.deleted',
            'order.created',
            'order.cancelled',
            'order.status_changed',
            'payment.succeeded',
            'payment.failed',
        ],
    ],

    'max_attempts' => (int) env('MESSAGING_MAX_ATTEMPTS', 5),
    'prefetch' => (int) env('MESSAGING_PREFETCH', 20),
    'confirm_timeout_seconds' => 5.0,

    'outbox_batch' => (int) env('OUTBOX_BATCH', 100),
    'outbox_poll_seconds' => (float) env('OUTBOX_POLL_SECONDS', 0.5),
    'outbox_retention_days' => 7,
    'processed_retention_days' => 14,

    // Event type pattern (AMQP topic syntax) => handlers, run in one transaction per event.
    'subscriptions' => [
        'product.created' => [ProductUpsertedHandler::class],
        'product.updated' => [ProductUpsertedHandler::class],
        'product.deleted' => [ProductDeletedHandler::class],
        'order.created' => [OrderCreatedHandler::class],
        'order.cancelled' => [OrderCancelledHandler::class],
        'order.status_changed' => [OrderStatusChangedHandler::class],
        'payment.succeeded' => [PaymentSucceededHandler::class],
        'payment.failed' => [PaymentFailedHandler::class],
    ],
];
