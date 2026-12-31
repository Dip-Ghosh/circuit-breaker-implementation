<?php

namespace Tests\Support;

use App\Shared\Messaging\MessageProcessor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Feed events to this service's handlers and inspect what it published, without a broker. */
trait HandlesEvents
{
    /** @param array<string, mixed> $data */
    protected function deliverEvent(string $type, array $data, ?string $id = null): bool
    {
        return app(MessageProcessor::class)->process([
            'id' => $id ?? (string) Str::uuid(),
            'type' => $type,
            'version' => 1,
            'source' => 'test',
            'occurred_at' => now()->toIso8601ZuluString(),
            'correlation_id' => (string) Str::uuid(),
            'data' => $data,
        ]);
    }

    /** @return list<array<string, mixed>> envelopes in the outbox, optionally of one type */
    protected function outboxEvents(?string $type = null): array
    {
        return DB::table('outbox_messages')
            ->when($type, fn ($q) => $q->where('type', $type))
            ->orderBy('created_at')
            ->pluck('envelope')
            ->map(fn ($e) => json_decode($e, true))
            ->all();
    }

    protected function assertEventPublished(string $type, ?callable $matches = null): array
    {
        $events = array_values(array_filter(
            $this->outboxEvents($type),
            fn ($e) => $matches === null || $matches($e['data']),
        ));
        $this->assertNotEmpty($events, "Expected a {$type} event in the outbox.");

        return $events[0]['data'];
    }

    protected function assertEventNotPublished(string $type): void
    {
        $this->assertEmpty($this->outboxEvents($type), "Did not expect a {$type} event in the outbox.");
    }
}
