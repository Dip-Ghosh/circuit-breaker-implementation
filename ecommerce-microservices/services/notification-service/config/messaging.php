<?php

use App\Activity\Handlers\RecordAuditTrail;
use App\Activity\Handlers\RecordCartActivity;
use App\Activity\Handlers\TrackSkuInterest;
use App\Notifications\Handlers\SendNotifications;
use App\Profiles\Handlers\ProjectContacts;

/*
|--------------------------------------------------------------------------
| Messaging (RabbitMQ) - see docs/CONTRACTS.md sections 4 to 6
|--------------------------------------------------------------------------
|
| notification-service is a consumer. It owns no SQL database, so it has no
| transactional outbox: consumer idempotency uses Cassandra lightweight
| transactions (processed_messages, deliveries_by_event), and the one event
| it publishes, activity.tracked, is sent directly with publisher confirms
| on a best-effort basis (see App\Shared\Messaging\AmqpEventPublisher).
|
*/

return [
    'service' => env('SERVICE_NAME', 'notification-service'),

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

    // Publishing from an HTTP request must never hold the request up for long.
    'publish' => [
        'connection_timeout' => (float) env('RABBITMQ_PUBLISH_CONNECTION_TIMEOUT', 1.0),
        'read_write_timeout' => (float) env('RABBITMQ_PUBLISH_READ_WRITE_TIMEOUT', 2.0),
        'confirm_timeout' => (float) env('RABBITMQ_PUBLISH_CONFIRM_TIMEOUT', 2.0),
    ],

    'exchange' => env('RABBITMQ_EXCHANGE', 'ecommerce.events'),
    'dead_letter_exchange' => env('RABBITMQ_DLX', 'ecommerce.dlx'),

    /*
    | Queue => routing keys bound on ecommerce.events. Exactly CONTRACTS section 6
    | (and infra/rabbitmq/definitions.json): a different binding set is harmless,
    | but different queue arguments make RabbitMQ refuse the declaration.
    */
    'queues' => [
        env('MESSAGING_QUEUE', 'notification.events') => [
            'user.registered',
            'user.logged_in',
            'user.banned',
            'user.sessions_revoked',
            'security.ip_banned',
            'cart.updated',
            'cart.abandoned',
            'order.created',
            'order.confirmed',
            'order.status_changed',
            'order.cancelled',
            'payment.succeeded',
            'payment.failed',
            'payment.refunded',
            'inventory.low_stock',
            'flash_sale.started',
        ],
    ],

    // A failed message is retried (1 s, 2 s, 4 s, 8 s ... capped at 60 s) and,
    // on this attempt, dead-lettered to "<queue>.dlq".
    'max_attempts' => (int) env('MESSAGING_MAX_ATTEMPTS', 5),
    'max_retry_delay_ms' => 60_000,
    'prefetch' => (int) env('MESSAGING_PREFETCH', 20),

    // How long a "processing" claim in processed_messages protects a message
    // from a concurrent duplicate before another consumer may take it over.
    'claim_lease_seconds' => (int) env('MESSAGING_CLAIM_LEASE_SECONDS', 120),

    /*
    | Event type pattern => handlers, run in this order (projections before
    | the notifications that read them). AMQP topic wildcards are allowed.
    */
    'subscriptions' => [
        'user.registered' => [ProjectContacts::class],
        'order.created' => [ProjectContacts::class, RecordCartActivity::class],
        'cart.updated' => [RecordCartActivity::class, TrackSkuInterest::class],
        'cart.abandoned' => [RecordCartActivity::class],
        'user.*' => [RecordAuditTrail::class],
        'order.*' => [RecordAuditTrail::class],
        'payment.*' => [RecordAuditTrail::class],
        // SendNotifications decides per event type what (if anything) to send.
        '#' => [SendNotifications::class],
    ],
];
