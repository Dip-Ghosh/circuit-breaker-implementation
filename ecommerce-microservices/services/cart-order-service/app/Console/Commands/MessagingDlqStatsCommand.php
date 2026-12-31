<?php

namespace App\Console\Commands;

use App\Shared\Messaging\RabbitMqConnector;
use Illuminate\Console\Command;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;

/** Prints the depth of each configured queue, its retry queue and its dead-letter queue. */
class MessagingDlqStatsCommand extends Command
{
    protected $signature = 'messaging:dlq-stats';

    protected $description = 'Show queue, retry and dead-letter depths';

    public function handle(RabbitMqConnector $connector): int
    {
        $connection = $connector->connect();
        $rows = [];

        try {
            foreach (array_keys($connector->queues()) as $queue) {
                foreach ([$queue, "{$queue}.retry", "{$queue}.dlq"] as $name) {
                    $channel = $connection->channel();
                    try {
                        [, $messages, $consumers] = $channel->queue_declare($name, true);
                        $rows[] = [$name, $messages, $consumers];
                    } catch (AMQPProtocolChannelException) {
                        $rows[] = [$name, 'missing', '-'];
                    } finally {
                        rescue(static fn () => $channel->close(), report: false);
                    }
                }
            }
        } finally {
            $connection->close();
        }

        $this->table(['queue', 'messages', 'consumers'], $rows);

        return self::SUCCESS;
    }
}
