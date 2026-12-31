<?php

/*
| Apache Cassandra: the only database of this service (keyspace `notifications`).
|
| Development runs one node with SimpleStrategy RF 1. Production uses
| NetworkTopologyStrategy with three replicas per data centre, for example
|   CASSANDRA_REPLICATION="{'class': 'NetworkTopologyStrategy', 'dc1': 3}"
| and LOCAL_QUORUM reads and writes, so one replica can be down (or being
| repaired) without failing a request, and reads always see the latest write.
*/

return [
    'hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('CASSANDRA_HOSTS', '127.0.0.1'))))),
    'port' => (int) env('CASSANDRA_PORT', 9042),
    'keyspace' => (string) env('CASSANDRA_KEYSPACE', 'notifications'),
    'replication' => (string) env('CASSANDRA_REPLICATION', "{'class': 'SimpleStrategy', 'replication_factor': 1}"),
    'username' => (string) env('CASSANDRA_USERNAME', ''),
    'password' => (string) env('CASSANDRA_PASSWORD', ''),

    // Seconds. A request that takes longer is abandoned (and, if idempotent, retried).
    'connect_timeout' => (float) env('CASSANDRA_CONNECT_TIMEOUT', 2.0),
    'request_timeout' => (float) env('CASSANDRA_REQUEST_TIMEOUT', 5.0),
    // Schema changes wait for agreement across nodes, so they get longer.
    'schema_timeout' => (float) env('CASSANDRA_SCHEMA_TIMEOUT', 30.0),

    // LOCAL_QUORUM for reads and writes; LOCAL_SERIAL for the Paxos phase of
    // lightweight transactions (INSERT ... IF NOT EXISTS, UPDATE ... IF).
    'consistency' => (string) env('CASSANDRA_CONSISTENCY', 'LOCAL_QUORUM'),
    'serial_consistency' => (string) env('CASSANDRA_SERIAL_CONSISTENCY', 'LOCAL_SERIAL'),

    // Transient errors (unavailable, overloaded, timeouts on idempotent
    // statements, dropped connections) are retried this many times.
    'retries' => (int) env('CASSANDRA_RETRIES', 2),
    'retry_base_delay_ms' => (int) env('CASSANDRA_RETRY_BASE_DELAY_MS', 50),

    'prepared_cache_size' => (int) env('CASSANDRA_PREPARED_CACHE_SIZE', 200),
    'compression' => (bool) env('CASSANDRA_COMPRESSION', false),

    /*
    | Retention. Rows expire through TTLs, never through DELETE, so tables do
    | not build up tombstones that slow every read of a partition.
    */
    'ttl' => [
        'processed_messages' => 7 * 86400,
        'deliveries_by_event' => 30 * 86400,
        'delivery_log' => 180 * 86400,
        'failed_deliveries' => 3 * 86400,
        'notifications' => 120 * 86400,
        'audit_trail' => 400 * 86400,
        'cart_activity' => 90 * 86400,
        'clickstream' => 90 * 86400,
        'push_subscriptions' => 400 * 86400,
        'order_contacts' => 90 * 86400,
        'sku_watchers' => 30 * 86400,
    ],

    // delivery_partitions_by_day spreads one day's partition index over this
    // many shards (user_id % shards) so no index partition grows hot.
    'partition_index_shards' => 16,
];
