<?php

namespace App\Shared\Http;

use App\Shared\Exceptions\ServiceException;
use App\Shared\Messaging\CorrelationContext;
use App\Shared\Resilience\CircuitBreaker;
use App\Shared\Resilience\CircuitOpenException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Synchronous calls to another service's /internal API, each peer behind its
 * own circuit breaker. Connection errors, timeouts and 5xx count as failures;
 * 4xx are the caller's problem and do not trip the breaker.
 *
 *   $client->get('product', '/internal/variants', ['ids' => '1,2'])
 *   $client->get('product', '/internal/variants', [...], fallback: fn () => $cached)
 */
class ServiceClient
{
    /**
     * @param  array<string, mixed>  $query
     * @param  (callable(Throwable): mixed)|null  $fallback
     */
    public function get(string $peer, string $path, array $query = [], ?callable $fallback = null): mixed
    {
        return $this->send($peer, fn (PendingRequest $http) => $http->get($path, $query), $fallback);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  (callable(Throwable): mixed)|null  $fallback
     */
    public function post(string $peer, string $path, array $body = [], ?callable $fallback = null): mixed
    {
        return $this->send($peer, fn (PendingRequest $http) => $http->post($path, $body), $fallback);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @param  (callable(Throwable): mixed)|null  $fallback
     * @return array<string, mixed>|mixed decoded JSON body, or the fallback's result
     */
    public function send(string $peer, callable $call, ?callable $fallback = null): mixed
    {
        $breaker = new CircuitBreaker("peer:{$peer}", failureThreshold: 5, windowSeconds: 30, openSeconds: 20);

        try {
            return $breaker->call(function () use ($peer, $call) {
                $response = $call($this->request($peer));

                if ($response->serverError()) {
                    $response->throw();
                }

                if ($response->clientError()) {
                    // Not a peer failure: surface it without tripping the breaker.
                    return new PeerClientError($response);
                }

                return $response->json();
            });
        } catch (CircuitOpenException|ConnectionException|RequestException $e) {
            if ($fallback) {
                return $fallback($e);
            }

            throw ServiceException::unavailable(ucfirst($peer).' service is temporarily unavailable. Please try again shortly.');
        }
    }

    public function request(string $peer): PendingRequest
    {
        return Http::baseUrl((string) config("services.peers.{$peer}"))
            ->acceptJson()
            ->timeout((float) config('services.http.timeout', 3.0))
            ->connectTimeout(2)
            ->retry((int) config('services.http.retries', 2), 100, fn (Throwable $e) => $e instanceof ConnectionException, throw: false)
            ->withHeaders([
                'X-Internal-Token' => (string) config('services.internal_token'),
                'X-Request-ID' => CorrelationContext::get(),
                'X-Calling-Service' => (string) config('messaging.service'),
            ]);
    }
}
