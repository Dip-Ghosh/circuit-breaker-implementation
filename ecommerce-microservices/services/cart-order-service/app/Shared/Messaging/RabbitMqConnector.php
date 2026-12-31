<?php

namespace App\Shared\Messaging;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Connections and topology. Declarations use EXACTLY the arguments of CONTRACTS §6 and
 * infra/rabbitmq/definitions.json; any difference makes RabbitMQ answer PRECONDITION_FAILED.
 *
 *   ecommerce.events (topic) --type--> Q (quorum) --reject--> ecommerce.dlx (direct) --> Q.dlq (quorum)
 *   failed handler: ack + publish to Q.retry (classic, per-message TTL) --expires--> default exchange --> Q
 */
class RabbitMqConnector
{
    public function connect(): AMQPStreamConnection
    {
        $c = (array) config('messaging.connection');

        return new AMQPStreamConnection(
            (string) $c['host'], (int) $c['port'], (string) $c['user'], (string) $c['password'], (string) $c['vhost'],
            false, 'AMQPLAIN', null, 'en_US',
            (float) $c['connection_timeout'], (float) $c['read_write_timeout'], null, true, (int) $c['heartbeat'],
        );
    }

    /** @return array<string, list<string>> queue => routing keys it is bound to */
    public function queues(): array
    {
        return array_filter((array) config('messaging.queues', []), static fn ($keys, $queue) => $queue !== '' && $keys !== [], ARRAY_FILTER_USE_BOTH);
    }

    public function declareExchanges(AMQPChannel $channel): void
    {
        $channel->exchange_declare((string) config('messaging.exchange'), 'topic', false, true, false);
        $channel->exchange_declare((string) config('messaging.dead_letter_exchange'), 'direct', false, true, false);
    }

    /** @param list<string> $bindings */
    public function declareQueue(AMQPChannel $channel, string $queue, array $bindings): void
    {
        $this->declareExchanges($channel);

        $dlx = (string) config('messaging.dead_letter_exchange');
        $dlq = "{$queue}.dlq";
        $retry = "{$queue}.retry";

        $channel->queue_declare($dlq, false, true, false, false, false, new AMQPTable(['x-queue-type' => 'quorum']));
        $channel->queue_bind($dlq, $dlx, $dlq);

        $channel->queue_declare($retry, false, true, false, false, false, new AMQPTable([
            'x-queue-type' => 'classic',
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => $queue,
        ]));

        $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([
            'x-queue-type' => 'quorum',
            'x-dead-letter-exchange' => $dlx,
            'x-dead-letter-routing-key' => $dlq,
        ]));

        foreach (array_unique($bindings) as $key) {
            $channel->queue_bind($queue, (string) config('messaging.exchange'), $key);
        }
    }
}
