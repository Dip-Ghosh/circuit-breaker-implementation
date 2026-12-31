<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

/**
 * Handles one integration event inside the transaction that also records the
 * event id in processed_messages: either both commit or neither does.
 *
 * Throw to have the message retried (out-of-order arrival, a dependency that is
 * down). Never swallow an error you want retried, and never guess missing state.
 */
interface EventHandler
{
    /**
     * @param  array<string, mixed>  $data  the envelope's "data" object
     * @param  array<string, mixed>  $envelope  the whole envelope (id, type, source, correlation_id, ...)
     */
    public function handle(array $data, array $envelope): void;
}
