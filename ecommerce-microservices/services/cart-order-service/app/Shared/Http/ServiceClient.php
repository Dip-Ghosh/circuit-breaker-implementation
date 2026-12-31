<?php

namespace App\Shared\Http;

use App\Shared\Exceptions\ServiceException;
use App\Shared\Messaging\CorrelationContext;
use App\Shared\Observability\Metrics;
use App\Shared\Resilience\CircuitBreaker;
use App\Shared\Resilience\CircuitOpenException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Calls another service's /internal API (CONTRACTS §9, §12). Every peer sits behind its own circuit
 * breaker. Connection errors, timeouts and 5xx are failures; a 4xx comes back as a PeerClientError
 * without tripping anything. Only GETs and calls the caller marks idempotent are retried (2 more
 * attempts, 50–150 ms jitter): a retried POST must not create something twice.
 *
 * Results: the decoded JSON body (array; [] for 204), a PeerClientError, or the fallback's value.
 * Without a fallback an unavailable peer becomes 503 SERVICE_UNAVAILABLE.
 */
class ServiceClient
{
    public function __construct(private readonly Metrics $metrics) {}

    /**
     * @param  array<string, scalar>  $query
     * @param  (callable(Throwable): mixed)|null  $fallback
     */
    public function get(string $peer, string $path, array $query = [], float $timeout = 2.0, ?int $retries = null, ?callable $fallback = null): mixed
    {
        return $this->send($peer, 'GET', $path, $query === [] ? [] : ['query' => $query], $timeout, true, $retries, $fallback);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  (callable(Throwable): mixed)|null  $fallback
     */
    public function post(string $peer, string $path, array $body, float $timeout = 2.0, bool $idempotent = false, ?int $retries = null, ?callable $fallback = null): mixed
    {
        return $this->send($peer, 'POST', $path, ['json' => $body], $timeout, $idempotent, $retries, $fallback);
    }

    /** @param (callable(Throwable): mixed)|null $fallback */
    public function delete(string $peer, string $path, float $timeout = 2.0, bool $idempotent = true, ?int $retries = null, ?callable $fallback = null): mixed
    {
        return $this->send($peer, 'DELETE', $path, [], $timeout, $idempotent, $retries, $fallback);
    }

    /**
     * @param  array<string, mixed>  $options  Guzzle request options
     * @param  (callable(Throwable): mixed)|null  $fallback
     */
    public function send(string $peer, string $method, string $path, array $options, float $timeout, bool $idempotent, ?int $retries = null, ?callable $fallback = null): mixed
    {
        $attempts = 1 + ($idempotent ? max(0, $retries ?? (int) config('services.http.retries', 2)) : 0);
        $started = microtime(true);
        $outcome = 'error';

        try {
            $result = CircuitBreaker::named($peer)->call(function () use ($peer, $method, $path, $options, $timeout, $attempts) {
                $response = $this->pending($peer, $timeout, $attempts)->send($method, $path, $options);

                if ($response->serverError()) {
                    throw new RequestException($response);
                }

                if ($response->clientError()) {
                    return new PeerClientError($response->status(), (array) ($response->json() ?? []));
                }

                return (array) ($response->json() ?? []);
            });
            $outcome = $result instanceof PeerClientError ? 'client_error' : 'ok';

            return $result;
        } catch (CircuitOpenException|ConnectionException|RequestException $e) {
            $outcome = $e instanceof CircuitOpenException ? 'circuit_open' : 'unavailable';
            Log::warning('Peer call failed', ['peer' => $peer, 'method' => $method, 'path' => $path, 'error' => $e->getMessage()]);

            if ($fallback !== null) {
                return $fallback($e);
            }

            throw ServiceException::unavailable(
                'Part of our service is not responding right now. Please try again in a moment.',
                ['dependency' => $peer],
                $e instanceof CircuitOpenException ? $e->retryAfterSeconds : 5,
            );
        } finally {
            $this->metrics->observe('peer_request_duration_seconds', 'Calls to other services.', [
                'peer' => $peer, 'method' => $method, 'outcome' => $outcome,
            ], microtime(true) - $started);
        }
    }

    private function pending(string $peer, float $timeout, int $attempts): PendingRequest
    {
        return Http::baseUrl((string) config("services.peers.{$peer}"))
            ->acceptJson()
            ->timeout($timeout)
            ->connectTimeout(min((float) config('services.http.connect_timeout', 1.0), $timeout))
            ->retry(
                $attempts,
                static fn () => random_int(50, 150),
                static fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && $e->response->serverError()),
                throw: false,
            )
            ->withHeaders([
                'X-Internal-Token' => (string) config('services.internal_token'),
                'X-Correlation-ID' => CorrelationContext::get(),
                'X-Calling-Service' => (string) config('messaging.service'),
            ]);
    }
}
