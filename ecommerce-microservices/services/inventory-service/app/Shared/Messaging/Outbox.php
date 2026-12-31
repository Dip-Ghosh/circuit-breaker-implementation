<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use App\Shared\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Records an integration event in outbox_messages. It must be called inside the
 * database transaction that makes the change the event describes: the event is
 * published if, and only if, that change commits (CONTRACTS §4, rule 1).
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
            throw new LogicException("Outbox::record('{$type}') must run inside the business transaction.");
        }

        $envelope = [
            'id' => (string) Str::uuid7(),
            'type' => $type,
            'version' => 1,
            'source' => (string) config('messaging.service'),
            'occurred_at' => Clock::iso(Clock::now()),
            'correlation_id' => CorrelationContext::get(),
            'causation_id' => CausationContext::current(),
            'subject' => $subject,
            'data' => $data,
        ];

        DB::table('outbox_messages')->insert([
            'id' => $envelope['id'],
            'type' => $type,
            'subject' => $subject === null ? null : mb_substr($subject, 0, 128),
            'envelope' => json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => Clock::db(Clock::now()),
        ]);

        return $envelope;
    }
}
