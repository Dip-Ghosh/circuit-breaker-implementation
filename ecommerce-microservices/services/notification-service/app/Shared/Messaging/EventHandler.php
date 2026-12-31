<?php

namespace App\Shared\Messaging;

/**
 * Handles one integration event. There is no surrounding SQL transaction in
 * this service, so handlers must be idempotent on their own: writes are
 * upserts on deterministic keys, and anything that must happen once (a send,
 * a counter increment) is guarded by a Cassandra lightweight transaction.
 * A handler that throws gets the message retried; it must not swallow errors
 * it wants retried.
 */
interface EventHandler
{
    /**
     * @param  array<string, mixed>  $data  the event's "data" object
     * @param  array<string, mixed>  $envelope  the whole envelope (id, type, source, correlation_id ...)
     */
    public function handle(array $data, array $envelope): void;
}
