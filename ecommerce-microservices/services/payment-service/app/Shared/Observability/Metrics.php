<?php

declare(strict_types=1);

namespace App\Shared\Observability;

use Illuminate\Support\Facades\Log;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\Adapter;
use Throwable;

/**
 * Thin wrapper around promphp. Labels are passed as an associative array; keys are sorted so every
 * call site registers the same label order. A metrics backend failure (Redis down) is logged once
 * per process and never breaks the request or the message being handled.
 */
class Metrics
{
    public const LATENCY_BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];

    private readonly CollectorRegistry $registry;

    private bool $warned = false;

    public function __construct(private readonly Adapter $adapter)
    {
        $this->registry = new CollectorRegistry($adapter, false);
    }

    /** @param array<string, string|int|bool> $labels */
    public function increment(string $name, array $labels = [], int|float $by = 1, string $help = ''): void
    {
        $this->safely(function () use ($name, $labels, $by, $help): void {
            [$names, $values] = self::split($labels);
            $this->registry->getOrRegisterCounter('', $name, $help !== '' ? $help : $name, $names)->incBy($by, $values);
        });
    }

    /** @param array<string, string|int|bool> $labels */
    public function set(string $name, float $value, array $labels = [], string $help = ''): void
    {
        $this->safely(function () use ($name, $value, $labels, $help): void {
            [$names, $values] = self::split($labels);
            $this->registry->getOrRegisterGauge('', $name, $help !== '' ? $help : $name, $names)->set($value, $values);
        });
    }

    /**
     * @param  array<string, string|int|bool>  $labels
     * @param  list<float>|null  $buckets
     */
    public function observe(string $name, float $value, array $labels = [], ?array $buckets = null, string $help = ''): void
    {
        $this->safely(function () use ($name, $value, $labels, $buckets, $help): void {
            [$names, $values] = self::split($labels);
            $this->registry
                ->getOrRegisterHistogram('', $name, $help !== '' ? $help : $name, $names, $buckets ?? self::LATENCY_BUCKETS)
                ->observe($value, $values);
        });
    }

    public function render(): string
    {
        try {
            return (new RenderTextFormat)->render($this->registry->getMetricFamilySamples());
        } catch (Throwable $e) {
            $this->warn($e);

            return '';
        }
    }

    public function wipe(): void
    {
        $this->safely(fn () => $this->adapter->wipeStorage());
    }

    /**
     * @param  array<string, string|int|bool>  $labels
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function split(array $labels): array
    {
        ksort($labels);
        $values = array_map(static fn ($v): string => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v, array_values($labels));

        return [array_map('strval', array_keys($labels)), $values];
    }

    private function safely(callable $operation): void
    {
        try {
            $operation();
        } catch (Throwable $e) {
            $this->warn($e);
        }
    }

    private function warn(Throwable $e): void
    {
        if (! $this->warned) {
            $this->warned = true;
            Log::warning('Metrics backend unavailable; metrics are being dropped', ['error' => $e->getMessage()]);
        }
    }
}
