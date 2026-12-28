<?php

namespace App\Console\Commands;

use App\Modules\Analytics\Services\AnalyticsEtlService;
use App\Modules\Catalog\Services\ElasticsearchSyncService;
use App\Modules\Notification\Services\NotificationDispatcher;
use App\Modules\Notification\Services\RabbitMqPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

class RabbitMqConsumeCommand extends Command
{
    protected $signature = 'rabbitmq:consume {worker : Worker key (catalog-sync|analytics-etl|notifications)}';

    protected $description = 'Run a dedicated RabbitMQ worker container for Elasticsearch sync, Analytics ETL, or Notifications.';

    public function handle(
        RabbitMqPublisher $publisher,
        ElasticsearchSyncService $esSync,
        AnalyticsEtlService $etlService,
        NotificationDispatcher $notifier,
    ): int {
        $workerKey = (string) $this->argument('worker');
        $queueConfig = config("rabbitmq.queues.{$workerKey}");

        if (! is_array($queueConfig)) {
            $this->error("Unknown worker '{$workerKey}'. Valid options: catalog-sync, analytics-etl, notifications.");

            return self::FAILURE;
        }

        $queueName = $queueConfig['name'];
        $this->info("Starting RabbitMQ worker [{$workerKey}] listening on queue [{$queueName}]...");

        while (true) {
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
                $publisher->declareTopology($channel);
                $channel->basic_qos(0, 10, false);

                $callback = function (AMQPMessage $msg) use ($workerKey, $esSync, $etlService, $notifier): void {
                    try {
                        $envelope = json_decode($msg->getBody(), true, 512, JSON_THROW_ON_ERROR);
                        $routingKey = (string) ($envelope['event'] ?? $msg->getRoutingKey());
                        $payload = (array) ($envelope['payload'] ?? []);
                        $requestId = (string) ($envelope['request_id'] ?? '');

                        if ($requestId !== '') {
                            Log::withContext(['request_id' => $requestId, 'worker' => $workerKey]);
                        }

                        match ($workerKey) {
                            'catalog-sync' => $this->handleCatalogSync($routingKey, $payload, $esSync),
                            'analytics-etl' => $etlService->handleEvent($routingKey, $payload),
                            'notifications' => $notifier->handleEvent($routingKey, $payload),
                        };

                        $msg->ack();
                    } catch (Throwable $e) {
                        Log::error("RabbitMQ worker [{$workerKey}] failed to process message", [
                            'error' => $e->getMessage(),
                            'body' => $msg->getBody(),
                        ]);
                        // Reject without requeue -> routed automatically to Dead-Letter Queue (DLQ)
                        $msg->nack(false);
                    }
                };

                $channel->basic_consume($queueName, '', false, false, false, false, $callback);

                while ($channel->is_consuming()) {
                    $channel->wait();
                }

                $channel->close();
                $connection->close();
            } catch (Throwable $e) {
                $this->warn("RabbitMQ connection error ({$e->getMessage()}). Retrying in 5 seconds...");
                sleep(5);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleCatalogSync(string $routingKey, array $payload, ElasticsearchSyncService $esSync): void
    {
        $productId = (int) ($payload['product_id'] ?? 0);
        if ($productId <= 0) {
            return;
        }

        if ($routingKey === 'catalog.product.deleted') {
            $esSync->deleteProduct($productId);

            return;
        }

        $esSync->indexProduct($productId);
    }
}
