<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use App\Shared\Observability\Metrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/**
 * Publishes pending outbox rows, oldest first, with publisher confirms. Rows are claimed with
 * SELECT … FOR UPDATE SKIP LOCKED so several workers can relay without publishing a row twice
 * at the same time. Delivery stays at-least-once: a crash between the broker's confirm and the
 * UPDATE re-sends the event, and consumers drop the duplicate by its id.
 */
class OutboxRelay
{
    /** @var array<string, bool> message id => confirmed (true) or nacked (false) */
    private array $confirmations = [];

    private ?int $boundChannel = null;

    public function __construct(private readonly Metrics $metrics) {}

    /** @return int number of events the broker confirmed */
    public function relay(AMQPChannel $channel): int
    {
        $this->bindConfirmHandlers($channel);

        $claimed = [];

        try {
            return DB::transaction(function () use ($channel, &$claimed): int {
                $rows = DB::table('outbox_messages')
                    ->whereNull('published_at')
                    ->orderBy('seq')
                    ->limit(max(1, (int) config('messaging.outbox_batch', 100)))
                    ->lockForUpdate()
                    ->skipLocked()
                    ->get(['seq', 'id', 'type', 'envelope']);

                if ($rows->isEmpty()) {
                    return 0;
                }

                $claimed = $rows->pluck('id')->all();
                $this->confirmations = [];
                $exchange = (string) config('messaging.exchange');

                foreach ($rows as $row) {
                    $channel->basic_publish(self::message((string) $row->envelope), $exchange, (string) $row->type);
                }
                $channel->wait_for_pending_acks_returns((float) config('messaging.confirm_timeout_seconds', 5.0));

                $confirmed = [];
                $refused = [];
                foreach ($rows as $row) {
                    if (($this->confirmations[$row->id] ?? false) === true) {
                        $confirmed[] = $row->id;
                        $this->metrics->increment('events_published_total', ['type' => (string) $row->type]);
                    } else {
                        $refused[] = $row->id;
                    }
                }

                if ($confirmed !== []) {
                    DB::table('outbox_messages')->whereIn('id', $confirmed)->update(['published_at' => now()]);
                }
                if ($refused !== []) {
                    self::recordFailure($refused, 'The broker did not confirm the message (nack or timeout).');
                }

                return count($confirmed);
            });
        } catch (Throwable $e) {
            // The claim transaction rolled back; record the attempt on its own so a poison row is visible.
            if ($claimed !== []) {
                rescue(fn () => self::recordFailure($claimed, $e->getMessage()), report: false);
            }
            Log::error('Outbox relay failed', ['error' => $e->getMessage(), 'rows' => count($claimed)]);

            throw $e;
        }
    }

    public function pending(): int
    {
        return DB::table('outbox_messages')->whereNull('published_at')->count();
    }

    /** Builds the AMQP message for a stored envelope (CONTRACTS §4 properties and headers). */
    public static function message(string $body): AMQPMessage
    {
        /** @var array<string, mixed> $envelope */
        $envelope = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $occurredAt = strtotime((string) ($envelope['occurred_at'] ?? '')) ?: time();

        return new AMQPMessage($body, [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'message_id' => (string) $envelope['id'],
            'type' => (string) $envelope['type'],
            'correlation_id' => (string) ($envelope['correlation_id'] ?? ''),
            'timestamp' => $occurredAt,
            'app_id' => (string) ($envelope['source'] ?? config('messaging.service')),
            'application_headers' => new AMQPTable([
                'x-correlation-id' => (string) ($envelope['correlation_id'] ?? ''),
                'x-event-version' => (int) ($envelope['version'] ?? 1),
            ]),
        ]);
    }

    /** @param list<string> $ids */
    private static function recordFailure(array $ids, string $error): void
    {
        DB::table('outbox_messages')->whereIn('id', $ids)->update([
            'attempts' => DB::raw('attempts + 1'),
            'last_error' => mb_substr($error, 0, 1000),
        ]);
    }

    private function bindConfirmHandlers(AMQPChannel $channel): void
    {
        if ($this->boundChannel === spl_object_id($channel)) {
            return;
        }

        $channel->set_ack_handler(function (AMQPMessage $message): void {
            $this->confirmations[(string) $message->get('message_id')] = true;
        });
        $channel->set_nack_handler(function (AMQPMessage $message): void {
            $this->confirmations[(string) $message->get('message_id')] = false;
        });
        $this->boundChannel = spl_object_id($channel);
    }
}
