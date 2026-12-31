<?php

return [
    // Online payments left PENDING longer than this become FAILED ("Payment window expired").
    'ttl_minutes' => (int) env('PAYMENT_TTL_MINUTES', 30),

    // The sandbox gateway: a test payment page in the storefront (/store/pay/{reference}).
    // Turn it off where real gateways are wired in; "Pay now" then answers 503.
    'sandbox_enabled' => (bool) env('PAYMENT_SANDBOX_ENABLED', true),

    // Shared secret for gateway webhooks (HMAC-SHA256 of the raw body in X-Signature).
    // Empty means every webhook is refused.
    'webhook_secret' => (string) env('PAYMENT_WEBHOOK_SECRET', ''),
];
