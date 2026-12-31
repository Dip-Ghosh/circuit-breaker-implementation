<?php

namespace App\Console\Commands;

use App\Shared\Messaging\MessageProcessor;
use App\Shared\Messaging\OutboxRelay;
use App\Shared\Messaging\PoisonMessage;
use App\Shared\Messaging\RabbitMqConnector;
use App\Shared\Observability\Metrics;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use JsonException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/**
 * The service's message worker (CONTRACTS §4): one long-running process that relays the outbox and
 * consumes every configured queue (one channel per queue, manual acks).
 *
 * A failed handler's message is acknowledged and re-published to `<queue>.retry` with a TTL of
 * 1 s, 2 s, 4 s ... (capped at 60 s); at MESSAGING_MAX_ATTEMPTS it is rejected without requeue and
 * RabbitMQ dead-letters it to `<queue>.dlq`. Unparseable or malformed messages go there at once.
 * SIGTERM/SIGINT let the current message finish, then the worker exits; a lost broker or database
 * connection is retried with capped exponential back-off.
 */
class MessagingWorkCommand extends Command
{
    protected $signature = 'messaging:work {--no-consume : Only relay the outbox}';

    protected $description = 'Relay the outbox to RabbitMQ and consume this service\'s queues';

    private bool $stop = false;

    private float $lastGaugeAt = 0.0;

    public function handle(RabbitMqConnector $connector, OutboxRelay $relay, MessageProcessor $processor, Metrics $metrics): int
    {
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop = true);
            pcntl_signal(SIGINT, fn () => $this->stop = true);
        }

        $backoff = 1;
        while (! $this->stop) {
            try {
                $this->work($connector, $relay, $processor, $metrics);
                $backoff = 1;
            } catch (Throwable $e) {
                if ($this->stop) {
                    break;
                }
                Log::error('Messaging worker error, reconnecting', ['error' => $e->getMessage(), 'retry_in_seconds' => $backoff]);
                $this->sleepUnlessStopped($backoff);
                $backoff = min($backoff * 2, 30);
            }
        }

        Log::info('Messaging worker stopped');

        return self::SUCCESS;
    }

    private function work(RabbitMqConnector $connector, OutboxRelay $relay, MessageProcessor $processor, Metrics $metrics): void
    {
        $connection = $connector->connect();
        $publish = $connection->channel();
        $publish->confirm_select();
        $connector->declareExchanges($publish);

        /** @var array<string, AMQPChannel> $consumers */
        $consumers = [];
        if (! $this->option('no-consume') && config('messaging.subscriptions', []) !== []) {
            foreach ($connector->queues() as $queue => $bindings) {
                $channel = $connection->channel();
                $connector->declareQueue($channel, $queue, $bindings);
                $channel->basic_qos(0, (int) config('messaging.prefetch', 20), false);
                $channel->basic_consume(
                    $queue, config('messaging.service').'@'.gethostname().'#'.getmypid(), false, false, false, false,
                    fn (AMQPMessage $m) => $this->onMessage($m, $queue, $processor, $publish, $metrics),
                );
                $consumers[$queue] = $channel;
                Log::info('Consuming', ['queue' => $queue, 'bindings' => $bindings]);
            }
        }

        $poll = max(0.05, (float) config('messaging.outbox.poll_seconds', 1.0));

        try {
            while (! $this->stop) {
                $relay->relay($publish);
                $this->sampleOutbox($relay, $metrics);

                if ($consumers === []) {
                    $this->sleepUnlessStopped($poll);

                    continue;
                }

                // One channel per queue on a shared connection: frames for the other channels are
                // buffered by php-amqplib, so a short wait on each keeps every queue moving.
                $slice = $poll / count($consumers);
                foreach ($consumers as $channel) {
                    try {
                        $channel->wait(null, false, $slice);
                    } catch (AMQPTimeoutException) {
                        // nothing arrived within the slice
                    }
                    if ($this->stop) {
                        break;
                    }
                }
            }
        } finally {
            foreach ($consumers as $channel) {
                rescue(static fn () => $channel->close(), report: false);
            }
            rescue(static fn () => $publish->close(), report: false);
            rescue(static fn () => $connection->close(), report: false);
        }
    }

    private function onMessage(AMQPMessage $message, string $queue, MessageProcessor $processor, AMQPChannel $publish, Metrics $metrics): void
    {
        try {
            $envelope = json_decode($message->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $envelope = null;
        }

        $type = is_array($envelope) && is_string($envelope['type'] ?? null) ? $envelope['type'] : 'unknown';

        if (! is_array($envelope)) {
            Log::error('Unparseable message dead-lettered', ['queue' => $queue, 'body' => mb_substr($message->getBody(), 0, 300)]);
            $message->reject(false);
            $this->count($metrics, $queue, $type, 'dead_lettered');

            return;
        }

        try {
            $handled = $processor->process($envelope);
            $message->ack();
            $this->count($metrics, $queue, $type, $handled ? 'handled' : 'duplicate');
        } catch (PoisonMessage $e) {
            Log::error('Poison message dead-lettered', ['queue' => $queue, 'type' => $type, 'event_id' => $envelope['id'] ?? null, 'error' => $e->getMessage()]);
            $message->reject(false);
            $this->count($metrics, $queue, $type, 'dead_lettered');
        } catch (Throwable $e) {
            $this->retryOrDeadLetter($message, $envelope, $queue, $type, $e, $publish, $metrics);
        }
    }

    /** @param array<string, mixed> $envelope */
    private function retryOrDeadLetter(AMQPMessage $message, array $envelope, string $queue, string $type, Throwable $e, AMQPChannel $publish, Metrics $metrics): void
    {
        $headers = $message->has('application_headers') ? $message->get('application_headers')->getNativeData() : [];
        $attempts = (int) ($headers['x-attempts'] ?? 0) + 1;
        $max = max(1, (int) config('messaging.max_attempts', 5));
        $context = ['queue' => $queue, 'type' => $type, 'event_id' => $envelope['id'] ?? null, 'attempt' => $attempts, 'error' => $e->getMessage()];

        if ($attempts >= $max) {
            Log::error('Event dead-lettered after the last attempt', $context);
            $message->reject(false);
            $this->count($metrics, $queue, $type, 'dead_lettered');

            return;
        }

        Log::warning('Event handler failed, will retry', $context);

        $delayMs = min(60_000, 1000 * (2 ** ($attempts - 1)));
        $retry = new AMQPMessage($message->getBody(), array_filter([
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'message_id' => $message->has('message_id') ? $message->get('message_id') : ($envelope['id'] ?? null),
            'type' => $message->has('type') ? $message->get('type') : $type,
            'correlation_id' => $message->has('correlation_id') ? $message->get('correlation_id') : ($envelope['correlation_id'] ?? null),
            'expiration' => (string) $delayMs,
            'application_headers' => new AMQPTable(array_merge($headers, [
                'x-attempts' => $attempts,
                'x-last-error' => mb_substr($e->getMessage(), 0, 500),
                'x-first-failed-at' => (string) ($headers['x-first-failed-at'] ?? now()->toIso8601ZuluString('millisecond')),
            ])),
        ], static fn ($v) => $v !== null));

        // Publish (and wait for the broker's confirm) BEFORE acking: if this fails the original stays
        // unacknowledged and comes back after the reconnect, so nothing is lost.
        $publish->basic_publish($retry, '', "{$queue}.retry");
        $publish->wait_for_pending_acks_returns(5.0);
        $message->ack();
        $this->count($metrics, $queue, $type, 'retried');
    }

    private function count(Metrics $metrics, string $queue, string $type, string $result): void
    {
        $metrics->increment('events_consumed_total', 'Events consumed, by outcome.', ['queue' => $queue, 'type' => $type, 'result' => $result]);
    }

    private function sampleOutbox(OutboxRelay $relay, Metrics $metrics): void
    {
        if (microtime(true) - $this->lastGaugeAt < 15) {
            return;
        }
        $this->lastGaugeAt = microtime(true);
        $metrics->gauge('outbox_pending', 'Outbox rows waiting to be published.', [], $relay->pending());
    }

    private function sleepUnlessStopped(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (! $this->stop && microtime(true) < $until) {
            usleep(100_000);
        }
    }
}
