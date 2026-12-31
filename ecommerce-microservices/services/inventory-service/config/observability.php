<?php

return [
    'metrics' => [
        // redis: shared by every PHP-FPM worker and process (containers); memory: tests.
        'storage' => env('METRICS_STORAGE', 'redis'),
        'prefix' => 'metrics:'.env('SERVICE_NAME', 'inventory-service').':',
        'redis' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),
            'password' => env('REDIS_PASSWORD') ?: null,
            'timeout' => 0.3,
            'read_timeout' => '1',
            'persistent_connections' => false,
        ],
    ],

    'lake' => [
        'enabled' => (bool) env('LAKE_EXPORT_ENABLED', false),
        'disk' => 'lake',
        'chunk' => 2000,
        // Rows younger than this are left for the next run, so a transaction that
        // commits late with an older timestamp is not skipped by the watermark.
        'safety_lag_seconds' => 60,
    ],
];
