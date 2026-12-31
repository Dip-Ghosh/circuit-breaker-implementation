<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Records an integration event in the outbox (CONTRACTS §4). Call it INSIDE the transaction that
 * makes the change the event describes: the event is then published if, and only if, the change
 * commits. The relay in `messaging:work` does the publishing.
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
            // Without a surrounding transaction the event could be published for a change that
            // later fails (or vice versa): exactly the dual write the outbox exists to prevent.
            throw new LogicException("Outbox::record('{$type}') must run inside the business transaction.");
        }

        $envelope = [
            'id' => (string) Str::uuid7(),
            'type' => $type,
            'version' => 1,
            'source' => (string) config('messaging.service'),
            'occurred_at' => now('UTC')->toIso8601ZuluString('millisecond'),
            'correlation_id' => CorrelationContext::get(),
            'causation_id' => CausationContext::get(),
            'subject' => $subject,
            'data' => $data,
        ];

        DB::table('outbox_messages')->insert([
            'id' => $envelope['id'],
            'type' => $type,
            'subject' => $subject,
            'envelope' => json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'attempts' => 0,
            'created_at' => now(),
        ]);

        return $envelope;
    }
}
