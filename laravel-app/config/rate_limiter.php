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
        'url_create' => [
            'capacity' => 30,
            'refill_per_second' => 0.5, // 30 requests/min sustained
            'cost' => 1,
        ],
        'url_analytics' => [
            'capacity' => 60,
            'refill_per_second' => 1.0, // 60 requests/min sustained
            'cost' => 1,
        ],
        'url_delete' => [
            'capacity' => 30,
            'refill_per_second' => 0.5, // 30 requests/min sustained
            'cost' => 1,
        ],
        'url_redirect' => [
            'capacity' => 300,
            'refill_per_second' => 5.0, // 300 requests/min sustained
            'cost' => 1,
        ],
        'demo' => [
            'capacity' => 5,
            'refill_per_second' => 0.5, // Refills 1 token every 2 seconds
            'cost' => 1,
        ],
    ],

];
