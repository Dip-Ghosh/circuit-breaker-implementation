<?php

namespace App\Console\Commands;

use App\Shared\Messaging\RabbitMqConnector;
use Illuminate\Console\Command;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

/** Moves dead-lettered messages back to their main queue after a fix, with the attempt counter reset. */
class MessagingReplayDlqCommand extends Command
{
    protected $signature = 'messaging:replay-dlq {--queue= : Main queue name (default: every configured queue)} {--limit=100 : Most messages to move per queue}';

    protected $description = 'Re-queue dead-lettered messages';

    public function handle(RabbitMqConnector $connector): int
    {
        $queues = $this->option('queue') ? [(string) $this->option('queue')] : array_keys($connector->queues());
        $limit = max(1, (int) $this->option('limit'));

        $connection = $connector->connect();
        $channel = $connection->channel();
        $channel->confirm_select();

        try {
            foreach ($queues as $queue) {
                $moved = 0;
                while ($moved < $limit && ($message = $channel->basic_get("{$queue}.dlq"))) {
                    $headers = $message->has('application_headers') ? $message->get('application_headers')->getNativeData() : [];
                    unset($headers['x-attempts'], $headers['x-death'], $headers['x-first-death-exchange'], $headers['x-first-death-queue'], $headers['x-first-death-reason'], $headers['x-last-death-exchange'], $headers['x-last-death-queue'], $headers['x-last-death-reason']);
                    $headers['x-replayed-at'] = now()->toIso8601ZuluString('millisecond');

                    $properties = ['content_type' => 'application/json', 'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT, 'application_headers' => new AMQPTable($headers)];
                    foreach (['message_id', 'type', 'correlation_id', 'app_id', 'timestamp'] as $property) {
                        if ($message->has($property)) {
                            $properties[$property] = $message->get($property);
                        }
                    }

                    $channel->basic_publish(new AMQPMessage($message->getBody(), $properties), '', $queue);
                    $channel->wait_for_pending_acks_returns(5.0);
                    $message->ack();
                    $moved++;
                }
                $this->info("Re-queued {$moved} message(s) from {$queue}.dlq to {$queue}");
            }
        } finally {
            $channel->close();
            $connection->close();
        }

        return self::SUCCESS;
    }
}
