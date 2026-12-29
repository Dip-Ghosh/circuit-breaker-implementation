<?php

return [
    'enabled' => (bool) env('RABBITMQ_ENABLED', false),
    'host' => env('RABBITMQ_HOST', '127.0.0.1'),
    'port' => (int) env('RABBITMQ_PORT', 5672),
    'user' => env('RABBITMQ_USER', 'guest'),
    'password' => env('RABBITMQ_PASSWORD', 'guest'),
    'vhost' => env('RABBITMQ_VHOST', '/'),
    'management_port' => (int) env('RABBITMQ_MGMT_PORT', 15672),
    'connection_timeout' => (float) env('RABBITMQ_CONNECTION_TIMEOUT', 3.0),
    'read_write_timeout' => (float) env('RABBITMQ_RW_TIMEOUT', 130.0),
    'heartbeat' => (int) env('RABBITMQ_HEARTBEAT', 60),

    // When an event cannot go to the broker (RabbitMQ disabled or down), hand it
    // to the same handlers in this process after the database commit, so search,
    // analytics and notifications still happen.
    'local_delivery' => (bool) env('RABBITMQ_LOCAL_DELIVERY', true),

    'exchanges' => [
        'events' => 'ecommerce.events',
        'dlx' => 'ecommerce.dlx',
    ],

    'queues' => [
        'catalog-sync' => [
            'name' => 'catalog.sync.elasticsearch',
            'routing_keys' => ['catalog.product.*'],
            'dlq' => 'catalog.sync.elasticsearch.dlq',
        ],
        'analytics-etl' => [
            'name' => 'analytics.etl.dw',
            'routing_keys' => ['order.placed', 'order.status_changed', 'payment.refunded', 'cart.created', 'cart.converted'],
            'dlq' => 'analytics.etl.dw.dlq',
        ],
        'notifications' => [
            'name' => 'notifications.dispatch',
            'routing_keys' => ['order.placed', 'order.status_changed', 'payment.failed'],
            'dlq' => 'notifications.dispatch.dlq',
        ],
    ],
];
