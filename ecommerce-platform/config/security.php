<?php

return [

    /*
    | HTTP Strict Transport Security. Only sent over HTTPS requests.
    */
    'hsts' => [
        'enabled' => (bool) env('SECURITY_HSTS_ENABLED', env('APP_ENV') === 'production'),
        'max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
    ],

    /*
    | Content-Security-Policy. Empty disables the header (useful with the Vite
    | dev server). The default allows the app's own assets plus Bunny Fonts.
    */
    'content_security_policy' => env(
        'SECURITY_CSP',
        env('APP_ENV') === 'production'
            ? "default-src 'self'; img-src 'self' data: https:; font-src 'self' https://fonts.bunny.net; style-src 'self' 'unsafe-inline' https://fonts.bunny.net; script-src 'self'; connect-src 'self' https://*.sentry.io https://*.ingest.sentry.io; frame-ancestors 'self'; base-uri 'self'; form-action 'self'"
            : null,
    ),

];
