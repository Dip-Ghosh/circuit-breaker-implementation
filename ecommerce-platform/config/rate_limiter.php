<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Rate Limiter Driver
    |--------------------------------------------------------------------------
    |
    | Supported: "redis" (atomic Lua script, recommended for production),
    |            "cache" (lock-backed fallback for local dev / tests).
    |
    */

    'driver' => env('RATE_LIMITER_DRIVER', 'redis'),

    'redis_connection' => env('RATE_LIMITER_REDIS_CONNECTION', 'default'),

    'key_prefix' => env('RATE_LIMITER_KEY_PREFIX', 'rate_limit:tb:'),

    /*
    |--------------------------------------------------------------------------
    | Fail Open
    |--------------------------------------------------------------------------
    |
    | When true, requests are allowed through if Redis is temporarily
    | unavailable rather than failing with HTTP 500.
    |
    */

    'fail_open' => (bool) env('RATE_LIMITER_FAIL_OPEN', true),

    /*
    |--------------------------------------------------------------------------
    | Named Token Bucket Presets
    |--------------------------------------------------------------------------
    |
    | capacity:          Maximum tokens stored (burst size)
    | refill_per_second: Sustained refill rate in tokens per second
    | cost:              Tokens consumed per request
    |
    */

    'buckets' => [
        // Baseline for every /api/v1 route, per user (or per IP for guests).
        'api' => [
            'capacity' => (int) env('RATE_LIMIT_API_CAPACITY', 120),
            'refill_per_second' => (float) env('RATE_LIMIT_API_REFILL', 2.0), // 120/min
            'cost' => 1,
        ],
        // Brute-force protection for login and registration.
        'auth_login' => [
            'capacity' => 10,
            'refill_per_second' => 10 / 60, // 10/min
            'cost' => 1,
        ],
        'auth_refresh' => [
            'capacity' => 30,
            'refill_per_second' => 0.5, // 30/min
            'cost' => 1,
        ],
        'search' => [
            'capacity' => 30,
            'refill_per_second' => 0.5,
            'cost' => 1,
        ],
        'cart_write' => [
            'capacity' => 60,
            'refill_per_second' => 1.0,
            'cost' => 1,
        ],
        'checkout' => [
            'capacity' => 10,
            'refill_per_second' => 10 / 60,
            'cost' => 1,
        ],
        'flash_sale' => [
            'capacity' => 5,
            'refill_per_second' => 5 / 60,
            'cost' => 1,
        ],
        // Starting and completing online payments, per user.
        'payments' => [
            'capacity' => 20,
            'refill_per_second' => 20 / 60,
            'cost' => 1,
        ],
        // Gateway callbacks are keyed by the gateway's IP.
        'webhooks' => [
            'capacity' => 300,
            'refill_per_second' => 10.0,
            'cost' => 1,
        ],
    ],

];
