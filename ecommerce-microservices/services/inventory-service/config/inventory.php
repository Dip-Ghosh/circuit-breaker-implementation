<?php

return [
    // A checkout or flash-sale hold lives this long unless it is attached to an order (CONTRACTS §7.1).
    'reservation_ttl_seconds' => (int) env('RESERVATION_TTL_SECONDS', 600),
    // Bounds for the ttl_seconds a caller may ask for on POST /internal/reservations.
    'min_reservation_ttl_seconds' => 60,
    'max_reservation_ttl_seconds' => 3600,

    // order.created (RESERVED) extends the hold to cover the online payment window.
    'order_payment_window_seconds' => (int) env('ORDER_PAYMENT_WINDOW_SECONDS', 900),

    // inventory.low_stock / low_stock flags fire at or below this many units.
    'low_stock_threshold' => (int) env('LOW_STOCK_THRESHOLD', 10),

    // Redis-down flash path: how long a reservation may queue for the sale's row lock before 503.
    'flash_sale_pg_lock_timeout_ms' => (int) env('FLASH_SALE_PG_LOCK_TIMEOUT_MS', 2000),

    // Read caches (CONTRACTS §8.4 and §9).
    'stock_cache_seconds' => 1,
    'flash_sales_cache_seconds' => 2,

    // Expiry sweep: reservations per transaction, and expired Redis holds reclaimed per script call.
    'expiry_batch_size' => 50,
    'reclaim_limit' => 100,

    // Redlock leases for commit, sale start/end and reconcile.
    'lock_ttl_ms' => [
        'commit' => 10_000,
        'sale' => 15_000,
        'reconcile' => 30_000,
    ],

    // Delivery cities are matched case-insensitively against warehouses.city.
    'city_aliases' => [
        'chittagong' => 'chattogram',
        'ctg' => 'chattogram',
        'dacca' => 'dhaka',
        'dhaka city' => 'dhaka',
    ],

    'flash' => [
        'max_per_user_limit' => 10,
        'currency' => 'BDT',
    ],

    'seed' => [
        // How long inventory:seed waits for catalog-service to answer while it seeds itself.
        'catalog_wait_seconds' => (int) env('SEED_CATALOG_WAIT_SECONDS', 180),
        'per_page' => 500,
    ],
];
