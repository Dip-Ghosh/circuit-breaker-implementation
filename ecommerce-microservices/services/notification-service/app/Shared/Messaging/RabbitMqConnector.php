<?php

namespace App\Shared\Messaging;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Opens connections and declares the topology this service relies on.
 * Declarations are idempotent, so every service can declare at start-up.
 *
 *   ecommerce.events (topic)  --type-->  <service>.events
 *                                             | reject / max attempts
 *   ecommerce.dlx (direct)    -------->  <service>.events.dlq
 *   <service>.events.retry (TTL per message) --expires--> <service>.events
 */
class RabbitMqConnector
{
    public function connect(): AMQPStreamConnection
    {
        $c = config('messaging.connection');

        return new AMQPStreamConnection(
            $c['host'], $c['port'], $c['user'], $c['password'], $c['vhost'],
            false, 'AMQPLAIN', null, 'en_US',
            $c['connection_timeout'], $c['read_write_timeout'], null, true, $c['heartbeat'],
        );
    }

    public function queueName(): string
    {
        return (string) (config('messaging.queue') ?: config('messaging.service').'.events');
    }

    public function declareExchanges(AMQPChannel $channel): void
    {
        $channel->exchange_declare((string) config('messaging.exchange'), 'topic', false, true, false);
        $channel->exchange_declare((string) config('messaging.dead_letter_exchange'), 'direct', false, true, false);
    }

    /**
     * @param  list<string>  $bindings  routing keys (event types, wildcards allowed)
     */
    public function declareQueue(AMQPChannel $channel, array $bindings): void
    {
        $this->declareExchanges($channel);

        $queue = $this->queueName();
        $dlq = $queue.'.dlq';
        $retry = $queue.'.retry';
        $dlx = (string) config('messaging.dead_letter_exchange');

        $channel->queue_declare($dlq, false, true, false, false);
        $channel->queue_bind($dlq, $dlx, $dlq);

        // Messages wait here for their own TTL, then go back to the main queue
        // through the default exchange: back-off without blocking the worker.
        $channel->queue_declare($retry, false, true, false, false, false, new AMQPTable([
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => $queue,
        ]));

        $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([
            'x-dead-letter-exchange' => $dlx,
            'x-dead-letter-routing-key' => $dlq,
        ]));

        foreach (array_unique($bindings) as $key) {
            $channel->queue_bind($queue, (string) config('messaging.exchange'), $key);
        }
    }
}
