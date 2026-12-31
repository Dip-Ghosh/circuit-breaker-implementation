<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns one envelope into handler calls, exactly once per event id. The processed_messages row and
 * every handler's writes share one transaction: either all of it commits (and the event is never
 * handled again) or none of it does (and the message is retried).
 */
class MessageProcessor
{
    /**
     * @param  array<string, mixed>  $envelope
     * @return bool false when the event had already been processed (a duplicate delivery)
     *
     * @throws PoisonMessageException when the envelope can never be processed
     */
    public function process(array $envelope, string $queue = 'direct'): bool
    {
        $id = $envelope['id'] ?? null;
        $type = $envelope['type'] ?? null;
        if (! is_string($id) || $id === '' || strlen($id) > 100 || ! is_string($type) || $type === ''
            || ! is_array($envelope['data'] ?? null)) {
            throw new PoisonMessageException('Malformed event envelope: id, type and data are required.');
        }

        $handlers = $this->handlersFor($type);
        if ($handlers === []) {
            return true;
        }

        CorrelationContext::set(is_string($envelope['correlation_id'] ?? null) ? $envelope['correlation_id'] : null);
        CausationContext::set($id);

        try {
            return DB::transaction(function () use ($envelope, $id, $type, $queue, $handlers): bool {
                // ON CONFLICT DO NOTHING: a duplicate inserts nothing. Catching a unique violation
                // instead would leave a PostgreSQL transaction aborted.
                $inserted = DB::table('processed_messages')->insertOrIgnore([
                    'message_id' => $id,
                    'type' => $type,
                    'queue' => $queue,
                    'processed_at' => now(),
                ]);
                if ($inserted === 0) {
                    Log::info('Duplicate event skipped', ['event_id' => $id, 'type' => $type]);

                    return false;
                }

                foreach ($handlers as $handler) {
                    /** @var EventHandler $instance */
                    $instance = app($handler);
                    $instance->handle($envelope['data'], $envelope);
                }

                return true;
            }, 3);
        } finally {
            CorrelationContext::clear();
            CausationContext::clear();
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

    /** AMQP topic matching: "*" is exactly one word, "#" is zero or more words. */
    public static function matches(string $pattern, string $type): bool
    {
        $regex = str_replace(['\*', '\#'], ['[^.]+', '.*'], preg_quote($pattern, '/'));
        $regex = str_replace('\..*', '(\..*)?', $regex);

        return preg_match('/^'.$regex.'$/', $type) === 1;
    }
}
