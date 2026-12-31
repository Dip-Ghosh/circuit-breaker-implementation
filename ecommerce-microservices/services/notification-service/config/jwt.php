<?php

/*
| Access tokens are issued only by auth-service (RS256). This service verifies
| them locally: keys come from the JWKS endpoint (cached), with the PEM file as
| a fallback when auth-service cannot be reached. It does not consult the Redis
| blocklist: the gateway does that on every request, and access tokens live
| only 15 minutes (CONTRACTS section 3).
*/

return [
    'jwks_url' => env('JWT_JWKS_URL'),
    'jwks_timeout' => (float) env('JWT_JWKS_TIMEOUT', 2.0),
    'jwks_cache_seconds' => 600,
    'jwks_refetch_interval_seconds' => 60,

    'public_key' => env('JWT_PUBLIC_KEY'),
    'public_key_path' => env('JWT_PUBLIC_KEY_PATH'),

    'issuer' => env('JWT_ISSUER', 'auth-service'),
    'audience' => env('JWT_AUDIENCE', 'ecommerce'),
    'leeway' => 5,
];
