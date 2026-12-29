<?php

namespace App\Application\Messaging;

use App\Application\Analytics\AnalyticsEtlService;
use App\Application\Notification\NotificationDispatcher;
use App\Infrastructure\Search\ElasticsearchSyncService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends an integration event to the handler of each worker that subscribes to
 * it. Used by the RabbitMQ workers and, when RabbitMQ is off, in-process.
 * Subscriptions come from config/rabbitmq.php, so both paths always agree.
 */
class IntegrationEventRouter
{
    public function __construct(
        private readonly ElasticsearchSyncService $esSync,
        private readonly AnalyticsEtlService $etlService,
        private readonly NotificationDispatcher $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function deliver(string $worker, string $routingKey, array $payload): void
    {
        match ($worker) {
            'catalog-sync' => $this->syncCatalog($routingKey, $payload),
            'analytics-etl' => $this->etlService->handleEvent($routingKey, $payload),
            'notifications' => $this->notifier->handleEvent($routingKey, $payload),
            default => Log::warning('Event for an unknown worker', ['worker' => $worker, 'event' => $routingKey]),
        };
    }

    /**
     * Delivers to every subscribed worker. One failing handler does not stop
     * the others, and never fails the request that raised the event.
     *
     * @param  array<string, mixed>  $payload
     */
    public function deliverToSubscribers(string $routingKey, array $payload): void
    {
        foreach ($this->workersFor($routingKey) as $worker) {
            try {
                $this->deliver($worker, $routingKey, $payload);
            } catch (Throwable $e) {
                Log::error('In-process event handler failed', [
                    'worker' => $worker,
                    'event' => $routingKey,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return list<string>
     */
    public function workersFor(string $routingKey): array
    {
        $workers = [];
        foreach ((array) config('rabbitmq.queues', []) as $worker => $queue) {
            foreach ((array) ($queue['routing_keys'] ?? []) as $pattern) {
                if (self::matches((string) $pattern, $routingKey)) {
                    $workers[] = (string) $worker;
                    break;
                }
            }
        }

        return $workers;
    }

    /** AMQP topic matching: "*" is exactly one word, "#" is zero or more words. */
    public static function matches(string $pattern, string $routingKey): bool
    {
        return self::matchWords(explode('.', $pattern), explode('.', $routingKey));
    }

    /**
     * @param  list<string>  $pattern
     * @param  list<string>  $words
     */
    private static function matchWords(array $pattern, array $words): bool
    {
        if ($pattern === []) {
            return $words === [];
        }

        $head = array_shift($pattern);

        if ($head === '#') {
            for ($skip = 0; $skip <= count($words); $skip++) {
                if (self::matchWords($pattern, array_slice($words, $skip))) {
                    return true;
                }
            }

            return false;
        }

        if ($words === [] || ($head !== '*' && $head !== $words[0])) {
            return false;
        }

        return self::matchWords($pattern, array_slice($words, 1));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function syncCatalog(string $routingKey, array $payload): void
    {
        $productId = (int) ($payload['product_id'] ?? 0);
        if ($productId <= 0) {
            return;
        }

        if ($routingKey === 'catalog.product.deleted') {
            $this->esSync->deleteProduct($productId);

            return;
        }

        $this->esSync->indexProduct($productId);
    }
}
