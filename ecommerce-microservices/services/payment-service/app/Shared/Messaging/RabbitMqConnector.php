<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Opens connections and declares this service's topology with EXACTLY the arguments of
 * CONTRACTS §6 / infra/rabbitmq/definitions.json (any difference is PRECONDITION_FAILED):
 *
 *   ecommerce.events (topic) --binding--> Q            quorum, DLX ecommerce.dlx, DLK Q.dlq
 *   Q.retry (classic, per-message TTL) --expires--> default exchange --> Q
 *   ecommerce.dlx (direct) --Q.dlq--> Q.dlq            quorum
 */
class RabbitMqConnector
{
    public function connect(): AMQPStreamConnection
    {
        /** @var array<string, mixed> $c */
        $c = config('messaging.connection');

        return new AMQPStreamConnection(
            (string) $c['host'],
            (int) $c['port'],
            (string) $c['user'],
            (string) $c['password'],
            (string) $c['vhost'],
            false,
            'AMQPLAIN',
            null,
            'en_US',
            (float) $c['connection_timeout'],
            (float) $c['read_write_timeout'],
            null,
            true,
            (int) $c['heartbeat'],
        );
    }

    /** @return array<string, list<string>> queue name => binding keys */
    public function queues(): array
    {
        /** @var array<string, list<string>> $queues */
        $queues = (array) config('messaging.queues', []);

        return $queues;
    }

    public function declareExchanges(AMQPChannel $channel): void
    {
        $channel->exchange_declare((string) config('messaging.exchange'), 'topic', false, true, false);
        $channel->exchange_declare((string) config('messaging.dead_letter_exchange'), 'direct', false, true, false);
    }

    /** @param list<string> $bindings */
    public function declareQueue(AMQPChannel $channel, string $queue, array $bindings): void
    {
        $dlx = (string) config('messaging.dead_letter_exchange');

        $channel->queue_declare($queue.'.dlq', false, true, false, false, false, new AMQPTable([
            'x-queue-type' => 'quorum',
        ]));
        $channel->queue_bind($queue.'.dlq', $dlx, $queue.'.dlq');

        $channel->queue_declare($queue.'.retry', false, true, false, false, false, new AMQPTable([
            'x-queue-type' => 'classic',
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => $queue,
        ]));

        $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([
            'x-queue-type' => 'quorum',
            'x-dead-letter-exchange' => $dlx,
            'x-dead-letter-routing-key' => $queue.'.dlq',
        ]));

        foreach (array_unique($bindings) as $key) {
            $channel->queue_bind($queue, (string) config('messaging.exchange'), $key);
        }
    }

    /** Declares the exchanges and every configured queue. */
    public function declareTopology(AMQPChannel $channel): void
    {
        $this->declareExchanges($channel);
        foreach ($this->queues() as $queue => $bindings) {
            $this->declareQueue($channel, $queue, $bindings);
        }
    }
}
