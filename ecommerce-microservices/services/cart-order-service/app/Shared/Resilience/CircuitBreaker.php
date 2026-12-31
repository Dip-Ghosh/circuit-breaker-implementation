<?php

namespace App\Shared\Resilience;

use App\Shared\Observability\Metrics;
use App\Shared\Support\Time;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cache-backed circuit breaker. The cache store is Redis in containers, so every PHP-FPM child, the
 * worker and the scheduler share one state per breaker name.
 *
 *   closed     calls go through; it trips when `failureThreshold` failures fall inside the last
 *              `windowSeconds` (a true sliding window: each failure ages out on its own)
 *   open       calls fail fast (or take the fallback) for openSeconds · 2^(trips-1), capped at
 *              maxOpenSeconds, where `trips` counts consecutive trips without a successful probe
 *   half-open  after the cool-down exactly ONE caller probes; success closes the circuit and resets
 *              `trips`, failure opens it again for twice as long
 */
class CircuitBreaker
{
    public const CLOSED = 'closed';

    public const OPEN = 'open';

    public const HALF_OPEN = 'half_open';

    public function __construct(
        public readonly string $name,
        private readonly int $failureThreshold = 5,
        private readonly int $windowSeconds = 30,
        private readonly int $openSeconds = 20,
        private readonly int $maxOpenSeconds = 300,
        private readonly int $probeTimeoutSeconds = 10,
    ) {}

    /** A breaker configured in config/resilience.php (unknown names get the defaults). */
    public static function named(string $name): self
    {
        $c = array_merge((array) config('resilience.defaults', []), (array) config("resilience.breakers.{$name}", []));

        return new self(
            $name,
            (int) ($c['failure_threshold'] ?? 5),
            (int) ($c['window_seconds'] ?? 30),
            (int) ($c['open_seconds'] ?? 20),
            (int) ($c['max_open_seconds'] ?? 300),
            (int) ($c['probe_timeout_seconds'] ?? 10),
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $action
     * @param  (callable(Throwable): T)|null  $fallback
     * @return T
     *
     * @throws CircuitOpenException when open and there is no fallback
     */
    public function call(callable $action, ?callable $fallback = null): mixed
    {
        if (! $this->allowRequest()) {
            $exception = new CircuitOpenException($this->name, $this->retryAfterSeconds());

            return $fallback ? $fallback($exception) : throw $exception;
        }

        try {
            $result = $action();
        } catch (Throwable $e) {
            $this->recordFailure();

            return $fallback ? $fallback($e) : throw $e;
        }

        $this->recordSuccess();

        return $result;
    }

    public function state(): string
    {
        if (Cache::has($this->key('open'))) {
            return self::OPEN;
        }

        return Cache::has($this->key('tripped')) ? self::HALF_OPEN : self::CLOSED;
    }

    /** @return array{state: string, failures: int, opened_until: ?string, trips: int} */
    public function snapshot(): array
    {
        $until = Cache::get($this->key('open'));

        return [
            'state' => $this->state(),
            'failures' => count($this->recentFailures()),
            'opened_until' => is_numeric($until) ? Time::iso(CarbonImmutable::createFromTimestampMs((int) $until)) : null,
            'trips' => (int) Cache::get($this->key('trips'), 0),
        ];
    }

    public function reset(): void
    {
        foreach (['open', 'tripped', 'probe', 'failures', 'trips'] as $suffix) {
            Cache::forget($this->key($suffix));
        }
        $this->publishState(self::CLOSED);
    }

    public function retryAfterSeconds(): int
    {
        $until = Cache::get($this->key('open'));
        if (! is_numeric($until)) {
            return 1;
        }

        return max(1, (int) ceil(((int) $until - now()->getTimestampMs()) / 1000));
    }

    private function allowRequest(): bool
    {
        if (Cache::has($this->key('open'))) {
            return false;
        }

        if (Cache::has($this->key('tripped'))) {
            // Half-open: one caller wins the probe slot. The slot expires on its own, so a probe whose
            // process died does not keep the circuit half-open for ever.
            return Cache::add($this->key('probe'), 1, $this->probeTimeoutSeconds);
        }

        return true;
    }

    private function recordSuccess(): void
    {
        // Only a successful probe closes the circuit. A success while closed must not clear the window:
        // intermittent successes cannot hide an outage that fails most calls.
        if (Cache::has($this->key('tripped'))) {
            Log::info("Circuit '{$this->name}' closed again");
            $this->reset();
        }
    }

    private function recordFailure(): void
    {
        if (Cache::has($this->key('tripped'))) {
            $this->trip();

            return;
        }

        try {
            $failures = Cache::lock($this->key('lock'), 5)->block(1, fn () => $this->addFailure());
        } catch (LockTimeoutException) {
            // Losing the lock race must not fail the caller: count this failure without it.
            $failures = $this->addFailure();
        }

        if ($failures >= $this->failureThreshold) {
            $this->trip();
        }
    }

    private function addFailure(): int
    {
        $timestamps = $this->recentFailures();
        $timestamps[] = now()->getTimestampMs();
        Cache::put($this->key('failures'), $timestamps, $this->windowSeconds);

        return count($timestamps);
    }

    /** @return list<int> failure times (ms) inside the window */
    private function recentFailures(): array
    {
        $cutoff = now()->getTimestampMs() - $this->windowSeconds * 1000;

        return array_values(array_filter(
            (array) Cache::get($this->key('failures'), []),
            static fn ($t) => is_int($t) && $t > $cutoff,
        ));
    }

    private function trip(): void
    {
        $trips = (int) Cache::get($this->key('trips'), 0) + 1;
        $seconds = (int) min($this->maxOpenSeconds, $this->openSeconds * (2 ** min($trips - 1, 20)));
        $until = now()->getTimestampMs() + $seconds * 1000;

        // Several processes can cross the threshold together; only the one that opens the circuit
        // counts the trip, so the back-off doubles once per outage, not once per failing process.
        if (! Cache::add($this->key('open'), $until, $seconds)) {
            return;
        }

        Cache::forever($this->key('trips'), $trips);
        Cache::forever($this->key('tripped'), 1);
        Cache::forget($this->key('probe'));
        Cache::forget($this->key('failures'));

        Log::warning("Circuit '{$this->name}' opened", ['open_seconds' => $seconds, 'trips' => $trips]);
        app(Metrics::class)->increment('circuit_breaker_trips_total', 'Times a circuit breaker opened.', ['name' => $this->name]);
        $this->publishState(self::OPEN);
    }

    private function publishState(string $state): void
    {
        app(Metrics::class)->gauge('circuit_breaker_state', 'Circuit state: 0 closed, 1 half-open, 2 open.', ['name' => $this->name], self::stateValue($state));
    }

    public static function stateValue(string $state): int
    {
        return match ($state) {
            self::OPEN => 2,
            self::HALF_OPEN => 1,
            default => 0,
        };
    }

    private function key(string $suffix): string
    {
        return "circuit:{$this->name}:{$suffix}";
    }
}
