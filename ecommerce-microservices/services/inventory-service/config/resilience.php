<?php

/*
| Circuit breakers (CONTRACTS §12). State lives in the cache store (Redis in
| containers) so every PHP-FPM worker, the message worker and the scheduler
| agree. Open duration doubles on consecutive trips: open_seconds * 2^(trips-1),
| capped at max_open_seconds; a successful half-open probe resets it.
*/

return [
    'defaults' => [
        'failure_threshold' => 5,
        'window_seconds' => 30,
        'open_seconds' => 20,
        'max_open_seconds' => 300,
        'probe_timeout_seconds' => 10,
    ],

    'breakers' => [
        // inventory -> catalog /internal/variants (seeder and reconciliation only)
        'peer:catalog' => [
            'failure_threshold' => 5,
            'window_seconds' => 30,
            'open_seconds' => 10,
        ],
    ],
];
