<?php

namespace App\Shared\Messaging;

use Illuminate\Support\Str;

/** Builds CONTRACTS section 4 envelopes for the events this service publishes. */
final class EnvelopeFactory
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function make(string $type, array $data, ?string $subject = null): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'type' => $type,
            'version' => 1,
            'source' => (string) config('messaging.service'),
            'occurred_at' => now('UTC')->format('Y-m-d\TH:i:s.v\Z'),
            'correlation_id' => CorrelationContext::get(),
            'causation_id' => CausationContext::get(),
            'subject' => $subject,
            'data' => $data,
        ];
    }
}
