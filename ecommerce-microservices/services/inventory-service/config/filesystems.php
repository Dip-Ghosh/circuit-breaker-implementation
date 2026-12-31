<?php

return [
    'default' => 'local',

    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'throw' => false,
            'report' => false,
        ],

        // Data lake (S3 API: SeaweedFS in development, S3 in production). lake:export writes
        // bronze/cdc/inventory-service/<table>/dt=YYYY-MM-DD/part-<uuid>.jsonl.gz here.
        'lake' => [
            'driver' => 's3',
            'key' => env('LAKE_S3_KEY'),
            'secret' => env('LAKE_S3_SECRET'),
            'region' => env('LAKE_S3_REGION', 'us-east-1'),
            'bucket' => env('LAKE_S3_BUCKET', 'lake'),
            'endpoint' => env('LAKE_S3_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'throw' => true,
            'report' => false,
            'http' => ['connect_timeout' => 2, 'timeout' => 30],
        ],
    ],
];
