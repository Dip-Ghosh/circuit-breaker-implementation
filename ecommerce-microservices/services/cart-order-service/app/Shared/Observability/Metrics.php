<?php

namespace App\Shared\Observability;

use Illuminate\Support\Facades\Log;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\Adapter;
use Prometheus\Storage\InMemory;
use Prometheus\Storage\Redis;
use Throwable;

/**
 * Prometheus metrics through promphp. In containers the samples live in Redis (prefix
 * `metrics:<service>:`), so every PHP-FPM child, the worker and the scheduler add to the same series;
 * tests use in-memory storage. Recording a metric never fails the request or message that produced it.
 */
class Metrics
{
    private const DEFAULT_BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];

    private ?CollectorRegistry $registry = null;

    /** @param array<string, string|int|bool> $labels */
    public function increment(string $name, string $help, array $labels = [], int|float $by = 1): void
    {
        $this->safely(fn () => $this->registry()
            ->getOrRegisterCounter('', $name, $help, array_keys($labels))
            ->incBy($by, self::values($labels)));
    }

    /**
     * @param  array<string, string|int|bool>  $labels
     * @param  list<float>|null  $buckets
     */
    public function observe(string $name, string $help, array $labels, float $value, ?array $buckets = null): void
    {
        $this->safely(fn () => $this->registry()
            ->getOrRegisterHistogram('', $name, $help, array_keys($labels), $buckets ?? self::DEFAULT_BUCKETS)
            ->observe($value, self::values($labels)));
    }

    /** @param array<string, string|int|bool> $labels */
    public function gauge(string $name, string $help, array $labels, int|float $value): void
    {
        $this->safely(fn () => $this->registry()
            ->getOrRegisterGauge('', $name, $help, array_keys($labels))
            ->set($value, self::values($labels)));
    }

    public function render(): string
    {
        try {
            return (new RenderTextFormat)->render($this->registry()->getMetricFamilySamples());
        } catch (Throwable $e) {
            Log::warning('Metrics storage unavailable', ['error' => $e->getMessage()]);

            return "# metrics storage unavailable\n";
        }
    }

    public function registry(): CollectorRegistry
    {
        return $this->registry ??= new CollectorRegistry($this->adapter(), false);
    }

    private function adapter(): Adapter
    {
        if (config('metrics.storage') === 'redis' && extension_loaded('redis')) {
            Redis::setPrefix((string) config('metrics.prefix'));

            return new Redis([
                'host' => (string) config('database.redis.default.host'),
                'port' => (int) config('database.redis.default.port'),
                'password' => config('database.redis.default.password') ?: null,
                'timeout' => 0.5,
                'read_timeout' => '1',
                'persistent_connections' => true,
            ]);
        }

        return new InMemory;
    }

    private function safely(callable $record): void
    {
        try {
            $record();
        } catch (Throwable $e) {
            Log::debug('Metric not recorded', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, string|int|bool>  $labels
     * @return list<string>
     */
    private static function values(array $labels): array
    {
        return array_values(array_map(static fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v, $labels));
    }
}
