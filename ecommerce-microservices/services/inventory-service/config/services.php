<?php

return [
    // Shared secret for /internal/* (CONTRACTS §2.1). Fails closed when empty.
    'internal_token' => env('INTERNAL_SERVICE_TOKEN', ''),

    // Peer base URLs. Every call goes through App\Shared\Http\ServiceClient.
    'peers' => [
        'auth' => env('AUTH_SERVICE_URL', 'http://auth-service:3001'),
        'catalog' => env('CATALOG_SERVICE_URL', 'http://catalog-service:3002'),
        'cart-order' => env('CART_ORDER_SERVICE_URL', 'http://cart-order-service:8080'),
        'payment' => env('PAYMENT_SERVICE_URL', 'http://payment-service:8080'),
    ],

    'http' => [
        'connect_timeout_seconds' => 1.0,
        'default_timeout_seconds' => 3.0,
        'retries' => 2,
        'retry_jitter_ms' => [50, 150],
    ],
];
