<?php

namespace App\Console\Commands;

use App\Shared\Messaging\MessageProcessor;
use App\Shared\Messaging\OutboxRelay;
use App\Shared\Messaging\RabbitMqConnector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use JsonException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/**
 * The service's message worker. One long-running process that:
 *   1. relays the transactional outbox to RabbitMQ, and
 *   2. consumes this service's queue and runs the subscribed handlers.
 *
 * Failed messages are retried with exponential back-off through the
 * "<queue>.retry" queue, then dead-lettered to "<queue>.dlq".
 * Stops cleanly on SIGTERM/SIGINT; reconnects if the broker goes away.
 */
class MessagingWorkCommand extends Command
{
    protected $signature = 'messaging:work {--no-consume : Only relay the outbox}';

    protected $description = 'Relay the outbox to RabbitMQ and consume this service\'s events';

    private bool $stop = false;

    public function handle(RabbitMqConnector $connector, OutboxRelay $relay, MessageProcessor $processor): int
    {
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop = true);
            pcntl_signal(SIGINT, fn () => $this->stop = true);
        }

        $backoff = 1;
        while (! $this->stop) {
            try {
                $this->work($connector, $relay, $processor);
                $backoff = 1;
            } catch (Throwable $e) {
                Log::error('Messaging worker error, reconnecting', ['error' => $e->getMessage()]);
                $this->error("Broker error: {$e->getMessage()}. Reconnecting in {$backoff}s");
                sleep($backoff);
                $backoff = min($backoff * 2, 30);
            }
        }

        $this->info('Messaging worker stopped.');

        return self::SUCCESS;
    }

    private function work(RabbitMqConnector $connector, OutboxRelay $relay, MessageProcessor $processor): void
    {
        $connection = $connector->connect();
        $publishChannel = $connection->channel();
        $publishChannel->confirm_select();
        $connector->declareExchanges($publishChannel);

        $consume = ! $this->option('no-consume') && config('messaging.subscriptions', []) !== [];
        $consumeChannel = null;

        if ($consume) {
            $consumeChannel = $connection->channel();
            $connector->declareQueue($consumeChannel, array_keys(config('messaging.subscriptions')));
            $consumeChannel->basic_qos(0, (int) config('messaging.prefetch', 10), false);
            $consumeChannel->basic_consume(
                $connector->queueName(), config('messaging.service').'-'.gethostname(), false, false, false, false,
                fn (AMQPMessage $m) => $this->onMessage($m, $processor, $connector, $publishChannel),
            );
            $this->info("Consuming {$connector->queueName()}");
        }

        $poll = (float) config('messaging.outbox_poll_seconds', 1.0);

        try {
            while (! $this->stop) {
                $sent = $relay->relay($publishChannel);
                if ($sent > 0) {
                    $this->line("Relayed {$sent} event(s)");
                }

                if ($consumeChannel) {
                    try {
                        $consumeChannel->wait(null, false, $poll);
                    } catch (AMQPTimeoutException) {
                        // no message within the poll interval: loop to relay again
                    }
                } else {
                    usleep((int) ($poll * 1_000_000));
                }
            }
        } finally {
            rescue(fn () => $consumeChannel?->close(), report: false);
            rescue(fn () => $publishChannel->close(), report: false);
            rescue(fn () => $connection->close(), report: false);
        }
    }

    private function onMessage(AMQPMessage $message, MessageProcessor $processor, RabbitMqConnector $connector, $publishChannel): void
    {
        try {
            $envelope = json_decode($message->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Log::error('Unparseable message dead-lettered', ['body' => mb_substr($message->getBody(), 0, 500)]);
            $message->reject(false);

            return;
        }

        $type = $envelope['type'] ?? '?';

        try {
            $handled = $processor->process($envelope);
            $message->ack();
            $this->line(($handled ? 'Handled ' : 'Skipped duplicate ')."{$type} {$envelope['id']}");
        } catch (Throwable $e) {
            $attempts = $this->attempts($message) + 1;
            $max = (int) config('messaging.max_attempts', 5);

            Log::warning('Event handler failed', [
                'type' => $type, 'id' => $envelope['id'] ?? null,
                'attempt' => $attempts, 'error' => $e->getMessage(),
            ]);

            if ($attempts >= $max) {
                $this->error("Dead-lettering {$type} after {$attempts} attempts: {$e->getMessage()}");
                $message->reject(false);

                return;
            }

            // Re-publish to the retry queue with a growing TTL, then ack the original.
            $delayMs = min(60_000, 1000 * (2 ** ($attempts - 1)));
            $headers = new AMQPTable(['x-attempts' => $attempts, 'x-last-error' => mb_substr($e->getMessage(), 0, 500)]);
            $publishChannel->basic_publish(new AMQPMessage($message->getBody(), [
                'content_type' => 'application/json',
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'message_id' => $envelope['id'] ?? null,
                'type' => $type,
                'expiration' => (string) $delayMs,
                'application_headers' => $headers,
            ]), '', $connector->queueName().'.retry');
            $publishChannel->wait_for_pending_acks_returns(5.0);
            $message->ack();
        }
    }

    private function attempts(AMQPMessage $message): int
    {
        $headers = $message->has('application_headers') ? $message->get('application_headers')->getNativeData() : [];

        return (int) ($headers['x-attempts'] ?? 0);
    }
}
