<?php

namespace App\Shared\Messaging;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Runs the subscribed handlers for one envelope, exactly once per event id. The processed_messages
 * row and every handler's writes share one transaction: either all of it commits (and the event is
 * never handled again) or none of it does (and the message is retried).
 */
class MessageProcessor
{
    /**
     * @param  array<string, mixed>  $envelope
     * @return bool false when the event was a duplicate (already processed)
     *
     * @throws PoisonMessage for an envelope no retry can fix
     */
    public function process(array $envelope): bool
    {
        $id = $envelope['id'] ?? null;
        $type = $envelope['type'] ?? null;
        if (! is_string($id) || $id === '' || strlen($id) > 64 || ! is_string($type) || $type === '' || ! is_array($envelope['data'] ?? null)) {
            throw new PoisonMessage('Malformed event envelope');
        }

        $handlers = $this->handlersFor($type);
        if ($handlers === []) {
            return true;
        }

        $previousCorrelation = CorrelationContext::current();
        CorrelationContext::set(is_string($envelope['correlation_id'] ?? null) ? $envelope['correlation_id'] : null);
        CausationContext::set($id);
        Log::withContext(['correlation_id' => CorrelationContext::get(), 'causation_id' => $id]);

        try {
            return DB::transaction(function () use ($envelope, $id, $type, $handlers): bool {
                // INSERT IGNORE / ON CONFLICT DO NOTHING: a duplicate inserts nothing. Catching a unique
                // violation instead would abort the transaction on PostgreSQL.
                $inserted = DB::table('processed_messages')->insertOrIgnore([
                    'message_id' => $id,
                    'type' => $type,
                    'processed_at' => now(),
                ]);

                if ($inserted === 0) {
                    Log::info('Duplicate event skipped', ['event_id' => $id, 'type' => $type]);

                    return false;
                }

                foreach ($handlers as $handler) {
                    app($handler)->handle($envelope['data'], $envelope);
                }

                return true;
            });
        } finally {
            CausationContext::clear();
            CorrelationContext::set($previousCorrelation);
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

    /** AMQP topic matching: "*" is exactly one word, "#" zero or more. */
    public static function matches(string $pattern, string $type): bool
    {
        $regex = str_replace(['\*', '\#'], ['[^.]+', '.*'], preg_quote($pattern, '/'));
        $regex = str_replace('\..*', '(\..*)?', $regex);

        return preg_match('/^'.$regex.'$/', $type) === 1;
    }

    /** Ids older than the retention window are no longer needed to catch redeliveries. */
    public function prune(int $olderThanDays = 30): int
    {
        return DB::table('processed_messages')->where('processed_at', '<', now()->subDays($olderThanDays))->limit(50000)->delete();
    }
}
