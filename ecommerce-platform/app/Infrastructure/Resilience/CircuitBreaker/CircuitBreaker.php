<?php

namespace App\Infrastructure\Resilience\CircuitBreaker;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A small cache-backed circuit breaker.
 *
 *  closed    -> calls go through; the breaker trips when $failureThreshold
 *               failures happened within the last $windowSeconds (a true
 *               sliding window: each failure ages out on its own)
 *  open      -> calls fail fast (or use the fallback) for $openSeconds
 *  half-open -> after the cool-down, ONE probe call is allowed:
 *               success closes the circuit, failure re-opens it
 *
 * Use a shared cache store (Redis) in production so every PHP process
 * and queue worker sees the same state.
 */
class CircuitBreaker
{
    public const CLOSED = 'closed';

    public const OPEN = 'open';

    public const HALF_OPEN = 'half-open';

    public function __construct(
        private readonly string $name,
        private readonly int $failureThreshold = 5,
        private readonly int $windowSeconds = 60,
        private readonly int $openSeconds = 30,
    ) {}

    /**
     * Run $action through the breaker.
     *
     * @param  callable():mixed  $action
     * @param  (callable(Throwable):mixed)|null  $fallback
     *
     * @throws CircuitOpenException when open and no fallback is given
     */
    public function call(callable $action, ?callable $fallback = null): mixed
    {
        if (! $this->allowRequest()) {
            $exception = new CircuitOpenException("Circuit '{$this->name}' is open");

            if ($fallback) {
                return $fallback($exception);
            }

            throw $exception;
        }

        try {
            $result = $action();
        } catch (Throwable $e) {
            $this->recordFailure();

            if ($fallback) {
                return $fallback($e);
            }

            throw $e;
        }

        $this->recordSuccess();

        return $result;
    }

    public function state(): string
    {
        if (Cache::has($this->key('open'))) {
            return self::OPEN;
        }

        if (Cache::has($this->key('tripped'))) {
            return self::HALF_OPEN;
        }

        return self::CLOSED;
    }

    /** Failures recorded in the last $windowSeconds (sliding window). */
    public function failures(): int
    {
        return count($this->recentFailures());
    }

    public function reset(): void
    {
        foreach (['open', 'tripped', 'probe', 'failures'] as $suffix) {
            Cache::forget($this->key($suffix));
        }
    }

    private function allowRequest(): bool
    {
        if (Cache::has($this->key('open'))) {
            return false;
        }

        if (Cache::has($this->key('tripped'))) {
            // Half-open: only one caller wins the probe slot.
            return Cache::add($this->key('probe'), 1, 10);
        }

        return true;
    }

    private function recordSuccess(): void
    {
        // Only a successful half-open probe closes the circuit. While closed,
        // a success must NOT clear the failure count: failures are counted
        // in a time window, so intermittent successes cannot hide an outage.
        if (Cache::has($this->key('tripped'))) {
            Log::info("Circuit '{$this->name}' closed again");
            $this->reset();
        }
    }

    private function recordFailure(): void
    {
        // A failed probe while half-open re-opens the circuit immediately.
        if (Cache::has($this->key('tripped'))) {
            $this->trip();

            return;
        }

        // Read-modify-write of the timestamp list, so serialise it across
        // processes. If the lock can't be had in time, record unlocked:
        // losing one failure is better than failing the caller.
        try {
            $failures = Cache::lock($this->key('lock'), 5)
                ->block(2, fn () => $this->addFailure());
        } catch (LockTimeoutException) {
            $failures = $this->addFailure();
        }

        if ($failures >= $this->failureThreshold) {
            $this->trip();
        }
    }

    /** Stores a timestamp for this failure and returns the count in the window. */
    private function addFailure(): int
    {
        $timestamps = $this->recentFailures();
        $timestamps[] = now()->getTimestampMs();

        // The list only needs to live as long as its newest entry is relevant.
        Cache::put($this->key('failures'), $timestamps, $this->windowSeconds);

        return count($timestamps);
    }

    /**
     * Failure timestamps (ms) newer than the window, oldest first.
     *
     * @return list<int>
     */
    private function recentFailures(): array
    {
        $cutoff = now()->getTimestampMs() - $this->windowSeconds * 1000;
        $timestamps = (array) Cache::get($this->key('failures'), []);

        return array_values(array_filter($timestamps, fn ($t) => $t > $cutoff));
    }

    private function trip(): void
    {
        Log::warning("Circuit '{$this->name}' opened for {$this->openSeconds}s");

        Cache::put($this->key('open'), 1, $this->openSeconds);
        Cache::forever($this->key('tripped'), 1);
        Cache::forget($this->key('probe'));
        Cache::forget($this->key('failures'));
    }

    private function key(string $suffix): string
    {
        return "circuit:{$this->name}:{$suffix}";
    }
}
