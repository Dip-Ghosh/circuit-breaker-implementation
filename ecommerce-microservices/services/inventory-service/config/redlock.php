<?php

/*
| Redlock (App\Shared\Locking\Redlock) across N independent Redis nodes.
| Development has one Redis, so one connection; production lists the
| connection names of independent inventory Redis nodes (odd N >= 3).
|
| Redlock coordinates work (one worker commits an order, one scheduler starts
| a sale) but it is NOT what keeps stock correct: there are no fencing tokens,
| so a paused process can outlive its lease. Correctness comes from
| PostgreSQL row locks (SELECT ... FOR UPDATE) and CHECK constraints.
*/

return [
    'connections' => array_values(array_filter(array_map('trim', explode(',', (string) env('REDLOCK_CONNECTIONS', 'inventory'))))),
    'key_prefix' => 'inv:lock:',
    'retry_count' => (int) env('REDLOCK_RETRY_COUNT', 3),
    'retry_delay_ms' => (int) env('REDLOCK_RETRY_DELAY_MS', 200),
    'drift_factor' => 0.01,
];
