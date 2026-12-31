<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

/**
 * Handles one integration event. It runs inside the database transaction that also records the
 * event id in processed_messages, so a handler that throws leaves no trace and the message is
 * retried. Throw (never guess) when state that an earlier event creates is missing.
 */
interface EventHandler
{
    /**
     * @param  array<string, mixed>  $data  the envelope's "data" object
     * @param  array<string, mixed>  $envelope  the whole envelope (id, type, source, correlation_id, ...)
     */
    public function handle(array $data, array $envelope): void;
}
