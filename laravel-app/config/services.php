<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'express' => [
        'url' => env('EXPRESS_API_URL', 'http://localhost:3000'),
        'timeout' => (int) env('EXPRESS_TIMEOUT', 3),
        'connect_timeout' => (int) env('EXPRESS_CONNECT_TIMEOUT', 2),
        'failure_threshold' => (int) env('EXPRESS_CB_FAILURE_THRESHOLD', 5),
        'window_seconds' => (int) env('EXPRESS_CB_WINDOW_SECONDS', 60),
        'open_seconds' => (int) env('EXPRESS_CB_OPEN_SECONDS', 30),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
