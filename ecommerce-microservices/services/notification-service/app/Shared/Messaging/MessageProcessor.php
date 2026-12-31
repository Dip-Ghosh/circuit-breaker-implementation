<?php

namespace App\Shared\Messaging;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Turns one envelope into handler calls, exactly once per event id.
 *
 * The idempotency record and every handler's writes share one database
 * transaction: either all of it commits (and the event is never handled
 * again) or none of it does (and the message is retried).
 */
class MessageProcessor
{
    /** @return bool false when the event was already processed (duplicate) */
    public function process(array $envelope): bool
    {
        if (! isset($envelope['id'], $envelope['type']) || ! is_array($envelope['data'] ?? null)) {
            throw new InvalidArgumentException('Malformed event envelope');
        }

        $handlers = $this->handlersFor((string) $envelope['type']);
        if ($handlers === []) {
            return true; // bound by a wildcard we no longer care about: just ack
        }

        CorrelationContext::set($envelope['correlation_id'] ?? null);

        try {
            return DB::transaction(function () use ($envelope, $handlers) {
                // ON CONFLICT DO NOTHING: a duplicate inserts no row. Catching a unique
                // violation instead would leave a PostgreSQL transaction aborted.
                $inserted = DB::table('processed_messages')->insertOrIgnore([
                    'message_id' => $envelope['id'],
                    'type' => $envelope['type'],
                    'processed_at' => now(),
                ]);
                if ($inserted === 0) {
                    Log::info('Duplicate event skipped', ['id' => $envelope['id'], 'type' => $envelope['type']]);

                    return false;
                }

                foreach ($handlers as $handler) {
                    app($handler)->handle($envelope['data'], $envelope);
                }

                return true;
            });
        } finally {
            CorrelationContext::clear();
        }
    }

    /** @return list<class-string<EventHandler>> */
    public function handlersFor(string $type): array
    {
        $handlers = [];
        foreach ((array) config('messaging.subscriptions', []) as $pattern => $classes) {
            if (self::matches((string) $pattern, $type)) {
                array_push($handlers, ...(array) $classes);
            }
        }

        return array_values(array_unique($handlers));
    }

    /** AMQP topic matching: "*" is exactly one word, "#" is zero or more. */
    public static function matches(string $pattern, string $type): bool
    {
        $regex = str_replace(['\*', '\#'], ['[^.]+', '.*'], preg_quote($pattern, '/'));
        $regex = str_replace('\..*', '(\..*)?', $regex);

        return (bool) preg_match('/^'.$regex.'$/', $type);
    }
}
