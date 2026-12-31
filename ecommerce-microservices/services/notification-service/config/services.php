<?php

return [
    // Amazon SES, used when MAIL_MAILER=ses (Laravel's ses mail transport).
    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'ap-south-1'),
    ],

    // Shared secret for /internal/* (constant-time compared). Fails closed when empty.
    'internal_token' => env('INTERNAL_SERVICE_TOKEN', ''),

    // Peers reachable through App\Shared\Http\ServiceClient.
    'peers' => [
        'auth' => env('AUTH_SERVICE_URL', 'http://auth-service:3001'),
        'catalog' => env('CATALOG_SERVICE_URL', 'http://catalog-service:3002'),
        'cart-order' => env('CART_ORDER_SERVICE_URL', 'http://cart-order-service:8080'),
        'inventory' => env('INVENTORY_SERVICE_URL', 'http://inventory-service:8080'),
        'payment' => env('PAYMENT_SERVICE_URL', 'http://payment-service:8080'),
    ],
];
