<?php

namespace App\Services;

use App\Services\CircuitBreaker\CircuitBreaker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * HTTP client for the Express API, protected by a circuit breaker.
 *
 * Counted as failures: network errors, timeouts and 5xx responses.
 * NOT counted: 4xx responses (the caller's mistake, not an outage).
 */
class ExpressClient
{
    private CircuitBreaker $breaker;

    public function __construct(?CircuitBreaker $breaker = null)
    {
        $this->breaker = $breaker ?? new CircuitBreaker(
            name: 'express-api',
            failureThreshold: (int) config('services.express.failure_threshold', 5),
            windowSeconds: (int) config('services.express.window_seconds', 60),
            openSeconds: (int) config('services.express.open_seconds', 30),
        );
    }

    public function breaker(): CircuitBreaker
    {
        return $this->breaker;
    }

    /**
     * @param  (callable(\Throwable):mixed)|null  $fallback
     * @return Response|mixed  A Response, or whatever the fallback returns
     */
    public function get(string $path, array $query = [], ?callable $fallback = null): mixed
    {
        return $this->send(fn () => $this->http()->get($path, $query), $fallback);
    }

    /**
     * @param  (callable(\Throwable):mixed)|null  $fallback
     */
    public function post(string $path, array $data = [], ?callable $fallback = null): mixed
    {
        return $this->send(fn () => $this->http()->post($path, $data), $fallback);
    }

    private function send(callable $request, ?callable $fallback): mixed
    {
        return $this->breaker->call(function () use ($request) {
            /** @var Response $response */
            $response = $request();

            if ($response->serverError()) {
                throw new ConnectionException("Express returned HTTP {$response->status()}");
            }

            return $response;
        }, $fallback);
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(config('services.express.url'))
            ->timeout((int) config('services.express.timeout', 3))
            ->connectTimeout((int) config('services.express.connect_timeout', 2))
            ->acceptJson();
    }
}
