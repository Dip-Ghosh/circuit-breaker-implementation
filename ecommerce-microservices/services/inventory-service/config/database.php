<?php

return [
    'default' => env('DB_CONNECTION', 'pgsql'),

    'connections' => [
        // Unit and feature tests only (phpunit.xml). PostgreSQL-only guarantees
        // (CHECK constraints, triggers, row locks) are covered by tests/Integration.
        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'inventory_db'),
            'username' => env('DB_USERNAME', 'inventory'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            // Naive timestamps written by the application are UTC.
            'timezone' => 'UTC',
            'options' => extension_loaded('pdo_pgsql') ? [
                PDO::ATTR_TIMEOUT => (int) env('DB_CONNECT_TIMEOUT', 5),
            ] : [],
        ],
    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    'redis' => [
        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', 'inv:'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 1.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 2.0),
            'max_retries' => 1,
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '0'),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 1.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 2.0),
            'max_retries' => 1,
        ],

        /*
        | Flash-sale counters, holds and Redlock keys. No client-side prefix: the
        | code writes the exact keys of CONTRACTS §11 (inv:fs:{saleId}:*, inv:lock:*,
        | inv:idem:*), so Lua KEYS and Redis Cluster hash tags are unambiguous.
        | Short timeouts: when Redis is unreachable the flash-sale path must fall
        | back to PostgreSQL quickly instead of hanging the request.
        */
        'inventory' => [
            'url' => env('INVENTORY_REDIS_URL'),
            'host' => env('INVENTORY_REDIS_HOST', env('REDIS_HOST', '127.0.0.1')),
            'username' => env('REDIS_USERNAME'),
            'password' => env('INVENTORY_REDIS_PASSWORD', env('REDIS_PASSWORD')),
            'port' => env('INVENTORY_REDIS_PORT', env('REDIS_PORT', '6379')),
            'database' => env('REDIS_DB', '0'),
            'timeout' => (float) env('INVENTORY_REDIS_CONNECT_TIMEOUT', 0.5),
            'read_timeout' => (float) env('INVENTORY_REDIS_READ_TIMEOUT', 2.0),
            'read_write_timeout' => (float) env('INVENTORY_REDIS_READ_TIMEOUT', 2.0),
            'max_retries' => 0,
            'options' => ['prefix' => ''],
        ],
    ],
];
