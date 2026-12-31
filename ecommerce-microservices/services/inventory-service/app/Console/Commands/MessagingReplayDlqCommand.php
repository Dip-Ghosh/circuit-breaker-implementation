<?php

namespace App\Console\Commands;

use App\Shared\Messaging\RabbitMqConnector;
use Illuminate\Console\Command;
use PhpAmqpLib\Message\AMQPMessage;

/** Moves dead-lettered messages back onto this service's queue after a fix. */
class MessagingReplayDlqCommand extends Command
{
    protected $signature = 'messaging:replay-dlq {--limit=100}';

    protected $description = 'Re-queue dead-lettered messages for this service';

    public function handle(RabbitMqConnector $connector): int
    {
        $connection = $connector->connect();
        $channel = $connection->channel();
        $queue = $connector->queueName();
        $moved = 0;

        while ($moved < (int) $this->option('limit') && ($message = $channel->basic_get($queue.'.dlq'))) {
            $channel->basic_publish(new AMQPMessage($message->getBody(), [
                'content_type' => 'application/json',
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            ]), '', $queue);
            $message->ack();
            $moved++;
        }

        $channel->close();
        $connection->close();
        $this->info("Re-queued {$moved} message(s) from {$queue}.dlq");

        return self::SUCCESS;
    }
}
