<?php

/*
| Access tokens are minted ONLY by auth-service (RS256). Every other service
| holds just the public key and verifies tokens locally, with no network call.
*/

return [
    'public_key' => env('JWT_PUBLIC_KEY'),            // PEM contents, or...
    'public_key_path' => env('JWT_PUBLIC_KEY_PATH'),  // ...a path to the PEM file
    'issuer' => env('JWT_ISSUER', 'auth-service'),
    'audience' => env('JWT_AUDIENCE', 'ecommerce'),
    'leeway' => (int) env('JWT_LEEWAY', 30),
];
