<?php

/*
| Data-lake export (bronze layer). A no-op, with one log line, when disabled
| or when the object store cannot be reached: the lake is not on any
| customer-facing path, so it must never fail the scheduler.
*/

return [
    'enabled' => (bool) env('LAKE_EXPORT_ENABLED', false),
    'endpoint' => env('LAKE_S3_ENDPOINT'),
    'disk' => 'lake',
    'prefix' => 'bronze/cdc/notification',
    // Rows per part file; parts are named deterministically so a re-run overwrites.
    'rows_per_part' => (int) env('LAKE_ROWS_PER_PART', 100000),
];
