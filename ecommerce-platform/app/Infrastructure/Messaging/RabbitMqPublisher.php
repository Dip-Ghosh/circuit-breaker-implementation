<?php

namespace App\Infrastructure\Messaging;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/**
 * Publishes domain events to RabbitMQ topic exchange (`ecommerce.events`) with durable
 * queues, dead-letter exchange (`ecommerce.dlx`), and persistent JSON messages.
 * When RABBITMQ_ENABLED=false or the broker is unreachable, the event is logged and,
 * unless RABBITMQ_LOCAL_DELIVERY=false, handed to the same handlers in-process
 * (see IntegrationEventEmitted) once the database transaction commits.
 */
class RabbitMqPublisher
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $routingKey, array $payload): bool
    {
        $requestId = request()?->header('X-Request-ID')
            ?? request()?->attributes?->get('request_id')
            ?? (string) Str::uuid();

        $envelope = [
            'event_id' => (string) Str::uuid(),
            'request_id' => $requestId,
            'event' => $routingKey,
            'timestamp' => now()->toIso8601String(),
            'payload' => $payload,
        ];

        if (! config('rabbitmq.enabled', false)) {
            Log::info('[RabbitMQ disabled] Domain event emitted', $envelope);
            $this->deliverLocally($envelope);

            return false;
        }

        try {
            $connection = new AMQPStreamConnection(
                config('rabbitmq.host', '127.0.0.1'),
                (int) config('rabbitmq.port', 5672),
                config('rabbitmq.user', 'guest'),
                config('rabbitmq.password', 'guest'),
                config('rabbitmq.vhost', '/'),
                false,
                'AMQPLAIN',
                null,
                'en_US',
                (float) config('rabbitmq.connection_timeout', 3.0),
                (float) config('rabbitmq.read_write_timeout', 130.0),
                null,
                false,
                (int) config('rabbitmq.heartbeat', 60),
            );

            $channel = $connection->channel();
            $this->declareTopology($channel);

            $message = new AMQPMessage(
                json_encode($envelope, JSON_THROW_ON_ERROR),
                [
                    'content_type' => 'application/json',
                    'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                    'message_id' => $envelope['event_id'],
                    'timestamp' => time(),
                ]
            );

            $exchange = config('rabbitmq.exchanges.events', 'ecommerce.events');
            $channel->basic_publish($message, $exchange, $routingKey);

            $channel->close();
            $connection->close();

            return true;
        } catch (Throwable $e) {
            Log::error('Failed to publish RabbitMQ event', [
                'routing_key' => $routingKey,
                'error' => $e->getMessage(),
            ]);
            $this->deliverLocally($envelope);

            return false;
        }
    }

    /**
     * @param  array{event_id: string, event: string, payload: array<string, mixed>}  $envelope
     */
    private function deliverLocally(array $envelope): void
    {
        if (! config('rabbitmq.local_delivery', true)) {
            return;
        }

        event(new IntegrationEventEmitted($envelope['event'], $envelope['payload'], $envelope['event_id']));
    }

    public function declareTopology(mixed $channel): void
    {
        $eventsExchange = config('rabbitmq.exchanges.events', 'ecommerce.events');
        $dlxExchange = config('rabbitmq.exchanges.dlx', 'ecommerce.dlx');

        $channel->exchange_declare($eventsExchange, 'topic', false, true, false);
        $channel->exchange_declare($dlxExchange, 'direct', false, true, false);

        foreach (config('rabbitmq.queues', []) as $queueConfig) {
            $queueName = $queueConfig['name'];
            $dlqName = $queueConfig['dlq'];

            $channel->queue_declare($dlqName, false, true, false, false);
            $channel->queue_bind($dlqName, $dlxExchange, $dlqName);

            $args = new AMQPTable([
                'x-dead-letter-exchange' => $dlxExchange,
                'x-dead-letter-routing-key' => $dlqName,
            ]);

            $channel->queue_declare($queueName, false, true, false, false, false, $args);

            foreach ($queueConfig['routing_keys'] as $key) {
                $channel->queue_bind($queueName, $eventsExchange, $key);
            }
        }
    }
}
