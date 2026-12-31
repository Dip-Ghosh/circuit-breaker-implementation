<?php

/*
| Access tokens are issued only by auth-service (RS256). Keys come from its
| JWKS (cached 10 minutes, refetched at most once a minute on an unknown kid),
| with the PEM file as the fallback (CONTRACTS §3).
|
| This service does not consult the Redis blocklist: the gateway does, and
| access tokens live 15 minutes. A revoked token therefore stops at the edge.
*/

return [
    'jwks_url' => env('JWT_JWKS_URL'),
    'jwks_cache_seconds' => 600,
    'jwks_refetch_cooldown_seconds' => 60,
    'jwks_timeout_seconds' => 2.0,

    'public_key' => env('JWT_PUBLIC_KEY'),
    'public_key_path' => env('JWT_PUBLIC_KEY_PATH'),

    'issuer' => env('JWT_ISSUER', 'auth-service'),
    'audience' => env('JWT_AUDIENCE', 'ecommerce'),
    'leeway_seconds' => 5,
];
