<?php

/*
| Containers use Redis (CACHE_STORE=redis) so every PHP-FPM worker, the
| message worker and the scheduler share circuit-breaker state, scheduler
| mutexes and short-lived read caches. Keys land under REDIS_PREFIX ("inv:").
*/

return [
    'default' => env('CACHE_STORE', 'file'),

    'stores' => [
        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],

        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/locks'),
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
            'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'default'),
        ],
    ],

    'prefix' => env('CACHE_PREFIX', 'cache:'),

    'serializable_classes' => false,
];
