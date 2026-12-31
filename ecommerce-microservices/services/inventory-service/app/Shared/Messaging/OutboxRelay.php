<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use App\Shared\Observability\Metrics;
use App\Shared\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/**
 * Publishes pending outbox rows oldest-first with publisher confirms and marks
 * them published. Rows are claimed with FOR UPDATE SKIP LOCKED, so several
 * workers can relay at once without publishing the same row twice in parallel.
 *
 * Delivery is at-least-once: if the process dies after the broker confirmed but
 * before the commit, the batch is sent again and consumers drop the duplicates.
 */
class OutboxRelay
{
    public function __construct(private readonly Metrics $metrics) {}

    /**
     * @return int number of events published
     *
     * @throws OutboxRelayFailed when the broker did not confirm the batch
     */
    public function relay(AMQPChannel $channel): int
    {
        $failure = null;

        $published = DB::transaction(function () use ($channel, &$failure): int {
            $rows = DB::table('outbox_messages')
                ->whereNull('published_at')
                ->orderBy('seq')
                ->limit((int) config('messaging.outbox_batch', 100))
                ->lockForUpdate()
                ->skipLocked()
                ->get(['seq', 'id', 'type', 'envelope']);

            if ($rows->isEmpty()) {
                return 0;
            }

            $exchange = (string) config('messaging.exchange');

            try {
                foreach ($rows as $row) {
                    $channel->basic_publish($this->message($row->id, $row->type, (string) $row->envelope), $exchange, $row->type);
                }
                $channel->wait_for_pending_acks_returns((float) config('messaging.confirm_timeout_seconds', 5.0));
            } catch (Throwable $e) {
                // Keep the rows unpublished but remember why; this update commits with the
                // transaction, and the worker reconnects and tries the batch again.
                DB::table('outbox_messages')->whereIn('seq', $rows->pluck('seq'))->update([
                    'attempts' => DB::raw('attempts + 1'),
                    'last_error' => mb_substr($e->getMessage(), 0, 1000),
                ]);
                $failure = $e;

                return 0;
            }

            DB::table('outbox_messages')->whereIn('seq', $rows->pluck('seq'))->update([
                'published_at' => Clock::db(Clock::now()),
            ]);

            foreach ($rows->countBy('type') as $type => $count) {
                $this->metrics->inc('events_published_total', 'Events published from the outbox', ['type' => (string) $type], (int) $count);
            }

            return $rows->count();
        });

        if ($failure !== null) {
            Log::error('Outbox relay failed', ['error' => $failure->getMessage()]);

            throw new OutboxRelayFailed($failure->getMessage(), previous: $failure);
        }

        return $published;
    }

    public function pending(): int
    {
        return DB::table('outbox_messages')->whereNull('published_at')->count();
    }

    /** Deletes published rows older than the retention window. */
    public function prune(int $days): int
    {
        return DB::table('outbox_messages')
            ->whereNotNull('published_at')
            ->where('published_at', '<', Clock::db(Clock::now()->subDays($days)))
            ->delete();
    }

    private function message(string $id, string $type, string $body): AMQPMessage
    {
        $envelope = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $correlationId = (string) ($envelope['correlation_id'] ?? '');

        return new AMQPMessage($body, [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'message_id' => $id,
            'type' => $type,
            'correlation_id' => $correlationId,
            'timestamp' => time(),
            'app_id' => (string) config('messaging.service'),
            'application_headers' => new AMQPTable([
                'x-correlation-id' => $correlationId,
                'x-event-version' => (int) ($envelope['version'] ?? 1),
            ]),
        ]);
    }
}
