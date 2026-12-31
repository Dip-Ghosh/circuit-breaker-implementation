<?php

/*
| Circuit breakers (App\Shared\Resilience\CircuitBreaker). State lives in the
| cache store (Redis in containers), so every PHP-FPM worker, the message
| worker and the scheduler share it.
|
|   failure_threshold   failures within window_seconds that open the circuit
|   open_seconds        first open period; doubles on each consecutive trip
|   max_open_seconds    cap for the doubling (CONTRACTS section 12: 5 minutes)
|
| Names not listed use "default". Channel breakers are per provider, so one
| SMS gateway failing does not stop the other (CONTRACTS section 12).
*/

$channel = [
    'failure_threshold' => (int) env('CHANNEL_BREAKER_FAILURES', 5),
    'window_seconds' => (int) env('CHANNEL_BREAKER_WINDOW_SECONDS', 30),
    'open_seconds' => (int) env('CHANNEL_BREAKER_OPEN_SECONDS', 20),
    'max_open_seconds' => 300,
];

return [
    'default' => [
        'failure_threshold' => 5,
        'window_seconds' => 30,
        'open_seconds' => 20,
        'max_open_seconds' => 300,
    ],

    'breakers' => [
        'cassandra' => [
            'failure_threshold' => (int) env('CASSANDRA_BREAKER_FAILURES', 10),
            'window_seconds' => 20,
            'open_seconds' => 5,
            'max_open_seconds' => 60,
        ],
        'rabbitmq:publish' => [
            'failure_threshold' => 3,
            'window_seconds' => 30,
            'open_seconds' => 15,
            'max_open_seconds' => 120,
        ],
        'email:smtp' => $channel,
        'email:ses' => $channel,
        'email:log' => $channel,
        'sms:primary' => $channel,
        'sms:secondary' => $channel,
        'push:fcm' => $channel,
        'push:webpush' => $channel,
        'fcm:oauth' => $channel,
    ],
];
