<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Service-to-service calls. Internal routes (/internal/*) are never
    | exposed by the gateway, and also require this shared token.
    */
    'internal_token' => env('INTERNAL_SERVICE_TOKEN'),

    'peers' => [
        'auth' => env('AUTH_SERVICE_URL', 'http://auth-service:3000'),
        'product' => env('PRODUCT_SERVICE_URL', 'http://product-service:8080'),
        'cart' => env('CART_SERVICE_URL', 'http://cart-service:8080'),
        'order' => env('ORDER_SERVICE_URL', 'http://order-service:8080'),
        'payment' => env('PAYMENT_SERVICE_URL', 'http://payment-service:8080'),
        'notification' => env('NOTIFICATION_SERVICE_URL', 'http://notification-service:8080'),
    ],

    'http' => [
        'timeout' => (float) env('PEER_HTTP_TIMEOUT', 3.0),
        'retries' => (int) env('PEER_HTTP_RETRIES', 2),
    ],

];
