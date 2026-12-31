<?php

namespace App\Shared\Messaging;

use App\Shared\Support\Time;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Records an integration event in the transactional outbox (CONTRACTS §4). Call it INSIDE the
 * transaction that makes the change the event describes: the event is then published if, and only
 * if, the change commits. The relay in `messaging:work` publishes it later, at least once.
 */
class Outbox
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> the envelope that will be published
     */
    public function record(string $type, array $data, ?string $subject = null): array
    {
        if (DB::transactionLevel() === 0) {
            // A write outside the business transaction is a dual write: the event could be published
            // for a change that rolled back, or lost for one that committed.
            throw new LogicException("Outbox::record('{$type}') must run inside a database transaction.");
        }

        $now = now();
        $envelope = [
            'id' => (string) Str::uuid7(),
            'type' => $type,
            'version' => 1,
            'source' => (string) config('messaging.service'),
            'occurred_at' => Time::iso($now),
            'correlation_id' => CorrelationContext::get(),
            'causation_id' => CausationContext::get(),
            'subject' => $subject,
            'data' => $data,
        ];

        DB::table('outbox_messages')->insert([
            'message_id' => $envelope['id'],
            'type' => $type,
            'subject' => $subject,
            'envelope' => json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'attempts' => 0,
            'created_at' => $now,
        ]);

        return $envelope;
    }
}
