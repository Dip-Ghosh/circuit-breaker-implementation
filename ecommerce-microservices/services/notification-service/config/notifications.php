<?php

return [
    'shop_name' => env('SHOP_NAME', 'haat.'),

    // Links in messages point at the storefront (served through the edge).
    'storefront_url' => rtrim((string) env('STOREFRONT_PUBLIC_URL', 'https://localhost:9443'), '/'),

    // Staff alerts (low stock, IP bans). Comma-separated; empty disables them.
    'staff_alert_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('STAFF_ALERT_EMAIL', ''))))),

    // Dates in messages and the ?date= of the account and admin APIs use this zone.
    'display_timezone' => env('NOTIFICATION_TIMEZONE', 'Asia/Dhaka'),

    /*
    | Retries beyond the message bus. RabbitMQ retries a failed delivery within
    | seconds (MESSAGING_MAX_ATTEMPTS); the scheduler keeps retrying what is
    | still FAILED with a longer back-off until max_attempts in total.
    */
    'retry' => [
        'max_attempts' => (int) env('NOTIFICATION_MAX_ATTEMPTS', 8),
        'base_delay_seconds' => (int) env('NOTIFICATION_RETRY_BASE_SECONDS', 30),
        'max_delay_seconds' => (int) env('NOTIFICATION_RETRY_MAX_SECONDS', 1800),
        // How far back the scheduler looks for retries that became due.
        'scan_window_hours' => 3,
        'batch_size' => 500,
        // A QUEUED (in-flight) delivery older than this was abandoned by a crashed worker.
        'claim_lease_seconds' => 120,
    ],

    'inbox' => [
        'per_page' => 20,
        'max_per_page' => 50,
        // read-all walks at most this many rows (inbox rows expire after 120 days).
        'read_all_limit' => 2000,
    ],

    'cart_reminder_window_seconds' => 86400,
    'low_stock_alert_window_seconds' => 6 * 3600,
    'ip_ban_alert_window_seconds' => 3600,

    // flash_sale.started tells people who recently looked at or carted the SKU.
    'flash_sale_fanout_limit' => (int) env('FLASH_SALE_FANOUT_LIMIT', 2000),

    'activity' => [
        'max_events' => 50,
        // Client clocks drift: event times outside this window are replaced by the server time.
        'max_past_seconds' => 86400,
        'max_future_seconds' => 300,
    ],

    'defaults' => [
        'sms_language' => env('NOTIFICATION_SMS_LANGUAGE', 'en'),
    ],

    'channels' => [
        'email' => [
            // Mailer from config/mail.php: smtp (Mailpit in development) or ses.
            'mailer' => env('MAIL_MAILER', 'smtp'),
        ],

        'sms' => [
            // log: write the SMS to the log only. http: send through the gateways below, in order.
            'driver' => env('SMS_DRIVER', 'log'),
            'gateways' => array_values(array_filter(array_map('trim', explode(',', (string) env('SMS_GATEWAYS', 'primary,secondary'))))),
            // Segments beyond this are cut (with an ellipsis) to bound the cost of one message.
            'max_segments' => 4,
            'providers' => [
                // Bangladeshi bulk-SMS gateways take a form POST with an API key,
                // a sender id, the MSISDN (8801XXXXXXXXX), the text and its type.
                'primary' => [
                    'name' => env('SMS_PRIMARY_NAME', 'ssl-wireless'),
                    'url' => env('SMS_PRIMARY_URL'),
                    'api_key' => env('SMS_PRIMARY_API_KEY'),
                    'sender_id' => env('SMS_PRIMARY_SENDER_ID', 'haat'),
                    'timeout' => (float) env('SMS_PRIMARY_TIMEOUT', 5.0),
                ],
                'secondary' => [
                    'name' => env('SMS_SECONDARY_NAME', 'bulksmsbd'),
                    'url' => env('SMS_SECONDARY_URL'),
                    'api_key' => env('SMS_SECONDARY_API_KEY'),
                    'sender_id' => env('SMS_SECONDARY_SENDER_ID', 'haat'),
                    'timeout' => (float) env('SMS_SECONDARY_TIMEOUT', 5.0),
                ],
            ],
        ],

        'push' => [
            // log, or a comma list of live transports: fcm, webpush.
            'driver' => env('PUSH_DRIVER', 'log'),
            'max_subscriptions_per_user' => 10,
            'ttl_seconds' => 86400,
            'fcm' => [
                'project_id' => env('FCM_PROJECT_ID'),
                // Service-account JSON, as a path or inline (base64 allowed).
                'credentials_path' => env('FCM_CREDENTIALS_PATH'),
                'credentials_json' => env('FCM_CREDENTIALS_JSON'),
                'endpoint' => env('FCM_ENDPOINT', 'https://fcm.googleapis.com'),
                'timeout' => (float) env('FCM_TIMEOUT', 5.0),
            ],
            'webpush' => [
                'vapid_subject' => env('WEBPUSH_VAPID_SUBJECT', 'mailto:support@haat.local'),
                'vapid_public_key' => env('WEBPUSH_VAPID_PUBLIC_KEY'),
                'vapid_private_key' => env('WEBPUSH_VAPID_PRIVATE_KEY'),
                'timeout' => (float) env('WEBPUSH_TIMEOUT', 5.0),
                // The server POSTs to subscription endpoints, so only real push
                // services are accepted (otherwise a subscription is an SSRF vector).
                'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env(
                    'WEBPUSH_ALLOWED_HOSTS',
                    'fcm.googleapis.com,updates.push.services.mozilla.com,push.services.mozilla.com,.notify.windows.com,.push.apple.com,web.push.apple.com',
                ))))),
            ],
        ],
    ],
];
