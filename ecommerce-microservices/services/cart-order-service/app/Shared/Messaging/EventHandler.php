<?php

namespace App\Shared\Messaging;

/**
 * Handles one integration event. It runs inside the database transaction that also records the event
 * id in processed_messages, so a handler that throws leaves no trace and the message is retried.
 * Throw PoisonMessage for data that can never be handled (it goes straight to the dead-letter queue);
 * throw anything else when the state it needs is missing, so the retry delivers it later.
 */
interface EventHandler
{
    /**
     * @param  array<string, mixed>  $data  the envelope's "data" object
     * @param  array<string, mixed>  $envelope  the whole envelope (id, type, source, occurred_at, ...)
     */
    public function handle(array $data, array $envelope): void;
}
