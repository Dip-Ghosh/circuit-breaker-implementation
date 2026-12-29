<?php

// Local placeholders are only used outside production. In any other
// environment a missing secret disables that gateway's webhook (fail closed).
$isLocal = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);

return [
    'auth' => [
        'access_ttl_minutes' => (int) env('JWT_TTL', 15),
        'refresh_ttl_days' => (int) env('REFRESH_TOKEN_TTL_DAYS', 14),
        'refresh_cookie_name' => env('REFRESH_COOKIE_NAME', 'ecom_refresh_token'),
        'refresh_cookie_secure' => (bool) env('REFRESH_COOKIE_SECURE', env('APP_ENV', 'local') === 'production'),
        'refresh_cookie_same_site' => env('REFRESH_COOKIE_SAMESITE', 'strict'),
        'refresh_cookie_path' => env('REFRESH_COOKIE_PATH', '/api/v1/auth'),
        'blocklist_prefix' => 'jwt:blocklist:',
        'token_version_prefix' => 'user:token_version:',
    ],

    'cart' => [
        'guest_cookie_name' => env('CART_SESSION_COOKIE', 'ecom_session_token'),
        'guest_cookie_days' => (int) env('CART_COOKIE_DAYS', 30),
        'redis_prefix' => 'cart:guest:',
        'abandoned_hours' => (int) env('CART_ABANDONED_HOURS', 24),
    ],

    'inventory' => [
        'reservation_ttl_seconds' => (int) env('INVENTORY_RESERVATION_TTL', 900), // 15 minutes
        'flash_sale_prefix' => 'flash:stock:',
        'reservation_prefix' => 'stock:hold:',
        'product_cache_ttl_seconds' => (int) env('PRODUCT_CACHE_TTL', 300),
        'product_lock_seconds' => (int) env('PRODUCT_LOCK_SECONDS', 5),
    ],

    'pricing' => [
        'currency' => env('ECOM_CURRENCY', 'BDT'),
        'tax_rate' => (float) env('ECOM_TAX_RATE', 0.05), // 5% VAT
        'flat_shipping_fee' => (float) env('ECOM_SHIPPING_FLAT', 80.00),
        'free_shipping_threshold' => (float) env('ECOM_FREE_SHIPPING_THRESHOLD', 2000.00),
    ],

    'payments' => [
        'reconcile_after_minutes' => (int) env('PAYMENT_RECONCILE_MINUTES', 15),
        // Hosted payment page for online orders. "sandbox" is a built-in test
        // page that takes no money; it is refused in production (fail closed).
        // Leave empty to rely on gateway webhooks alone.
        'gateway' => env('PAYMENT_GATEWAY', $isLocal ? 'sandbox' : null),
        'webhook_secrets' => [
            'stripe' => env('STRIPE_WEBHOOK_SECRET', $isLocal ? 'whsec_local_stripe_secret' : null),
            'bkash' => env('BKASH_WEBHOOK_SECRET', $isLocal ? 'whsec_local_bkash_secret' : null),
            'sslcommerz' => env('SSLCOMMERZ_WEBHOOK_SECRET', $isLocal ? 'whsec_local_ssl_secret' : null),
        ],
        'cod' => [
            'max_order_amount' => (float) env('COD_MAX_AMOUNT', 25000.00),
            'high_risk_score_threshold' => (int) env('COD_RISK_THRESHOLD', 70),
        ],
    ],

    'elasticsearch' => [
        'host' => rtrim((string) env('ELASTICSEARCH_HOST', 'http://elasticsearch:9200'), '/'),
        'index' => env('ELASTICSEARCH_INDEX_PRODUCTS', 'ecommerce_products'),
        'timeout' => (int) env('ELASTICSEARCH_TIMEOUT', 3),
    ],

    'catalog' => [
        // Semantic search without Elasticsearch scores at most this many vectors in PHP.
        'vector_fallback_scan_limit' => (int) env('CATALOG_VECTOR_FALLBACK_SCAN_LIMIT', 5000),
    ],

    'observability' => [
        // When set, /metrics requires "Authorization: Bearer <token>".
        'metrics_token' => env('METRICS_BEARER_TOKEN'),
        'slow_query_ms' => (int) env('SLOW_QUERY_MS', 200),
    ],

    // Lets EcommerceSeeder create demo accounts even when APP_ENV=production.
    'allow_demo_seed' => (bool) env('ALLOW_DEMO_SEED', false),

    'roles' => [
        'super_admin' => 'Super Admin',
        'catalog_manager' => 'Catalog Manager',
        'order_manager' => 'Order/Warehouse Manager',
        'analytics_viewer' => 'Finance/Analytics Viewer',
        'support_agent' => 'Support Agent',
        'customer' => 'Customer',
    ],
];
