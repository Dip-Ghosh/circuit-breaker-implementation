<?php

namespace App\Shared\Messaging;

use App\Shared\Observability\Metrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use RuntimeException;
use Throwable;

/**
 * Publishes pending outbox rows, oldest first, with publisher confirms. Rows are claimed with
 * `FOR UPDATE SKIP LOCKED` inside a transaction, so several workers can relay side by side without
 * sending the same row twice at the same time (SQLite ignores the clause; tests run one relay).
 * Delivery is at least once: if the process dies after the broker confirmed but before the row is
 * marked, the event goes out again and consumers drop it by its id.
 */
class OutboxRelay
{
    public function __construct(private readonly Metrics $metrics) {}

    /** @return int events published (confirmed by the broker) */
    public function relay(AMQPChannel $channel): int
    {
        $failure = null;

        $published = DB::transaction(function () use ($channel, &$failure): int {
            $rows = DB::table('outbox_messages')
                ->whereNull('published_at')
                ->orderBy('id')
                ->limit((int) config('messaging.outbox.batch', 100))
                ->lock('for update skip locked')
                ->get(['id', 'message_id', 'type', 'envelope']);

            if ($rows->isEmpty()) {
                return 0;
            }

            $nacked = [];
            $channel->set_nack_handler(static function (AMQPMessage $message) use (&$nacked): void {
                $nacked[] = (string) $message->get('message_id');
            });

            try {
                foreach ($rows as $row) {
                    $channel->basic_publish($this->message($row), (string) config('messaging.exchange'), (string) $row->type);
                }
                $channel->wait_for_pending_acks_returns((float) config('messaging.outbox.confirm_timeout', 5.0));
            } catch (Throwable $e) {
                // Without confirms we cannot tell which rows arrived: all of them go out again.
                $failure = $e;
                $nacked = $rows->pluck('message_id')->all();
            }

            $failed = $rows->whereIn('message_id', $nacked);
            $sent = $rows->whereNotIn('message_id', $nacked);

            if ($failed->isNotEmpty()) {
                DB::table('outbox_messages')->whereIn('id', $failed->pluck('id'))->update([
                    'attempts' => DB::raw('attempts + 1'),
                    'last_error' => mb_substr($failure?->getMessage() ?? 'Broker refused the message (nack)', 0, 1000),
                ]);
            }

            if ($sent->isNotEmpty()) {
                DB::table('outbox_messages')->whereIn('id', $sent->pluck('id'))->update(['published_at' => now()]);
                foreach ($sent as $row) {
                    $this->metrics->increment('events_published_total', 'Events published to RabbitMQ.', ['type' => $row->type]);
                }
            }

            return $sent->count();
        });

        if ($failure !== null) {
            Log::error('Outbox relay failed', ['error' => $failure->getMessage()]);

            throw new RuntimeException('Outbox relay failed: '.$failure->getMessage(), 0, $failure);
        }

        return $published;
    }

    public function pending(): int
    {
        return DB::table('outbox_messages')->whereNull('published_at')->count();
    }

    /** Published rows are only kept for inspection; the broker and consumers have them now. */
    public function prune(int $olderThanDays = 7): int
    {
        $deleted = 0;
        do {
            $batch = DB::table('outbox_messages')
                ->whereNotNull('published_at')
                ->where('published_at', '<', now()->subDays($olderThanDays))
                ->orderBy('id')
                ->limit(5000)
                ->pluck('id');
            $deleted += $batch->isEmpty() ? 0 : DB::table('outbox_messages')->whereIn('id', $batch)->delete();
        } while ($batch->count() === 5000);

        return $deleted;
    }

    private function message(object $row): AMQPMessage
    {
        $envelope = json_decode((string) $row->envelope, true, 512, JSON_THROW_ON_ERROR);
        $correlationId = (string) ($envelope['correlation_id'] ?? '');
        $occurredAt = strtotime((string) ($envelope['occurred_at'] ?? '')) ?: time();

        return new AMQPMessage((string) $row->envelope, [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'message_id' => (string) $row->message_id,
            'type' => (string) $row->type,
            'correlation_id' => $correlationId,
            'timestamp' => $occurredAt,
            'app_id' => (string) config('messaging.service'),
            'application_headers' => new AMQPTable([
                'x-correlation-id' => $correlationId,
                'x-event-version' => (int) ($envelope['version'] ?? 1),
            ]),
        ]);
    }
}
