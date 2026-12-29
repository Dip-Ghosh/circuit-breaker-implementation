<?php

namespace App\Http\Middleware;

use App\Infrastructure\Resilience\RateLimiter\TokenBucketRateLimiter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TokenBucketMiddleware
{
    public function __construct(
        private readonly TokenBucketRateLimiter $limiter,
    ) {}

    /**
     * Usage:
     *   ->middleware('token_bucket:url_create')        // uses config/rate_limiter.php preset
     *   ->middleware('token_bucket:custom,10,1.0,1')   // bucket, capacity, refillPerSecond, cost
     */
    public function handle(
        Request $request,
        Closure $next,
        string $bucket = 'demo',
        ?int $capacity = null,
        ?float $refillPerSecond = null,
        ?int $cost = null,
    ): Response {
        $preset = config("rate_limiter.buckets.{$bucket}", []);

        $resolvedCapacity = $capacity ?? (int) ($preset['capacity'] ?? 60);
        $resolvedRefill = $refillPerSecond ?? (float) ($preset['refill_per_second'] ?? 1.0);
        $resolvedCost = $cost ?? (int) ($preset['cost'] ?? 1);

        $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown';
        $key = "{$bucket}:{$identifier}";

        $result = $this->limiter->consume(
            key: $key,
            capacity: $resolvedCapacity,
            refillPerSecond: $resolvedRefill,
            cost: $resolvedCost,
        );

        if (! $result->allowed) {
            return response()->json([
                'error' => 'Too many requests. Rate limit exceeded.',
                'bucket' => $bucket,
                'retry_after' => max(1, $result->retryAfterSeconds),
            ], 429)->withHeaders($result->toHeaders());
        }

        $response = $next($request);

        // Buckets nest (a route-specific bucket inside the global "api" one).
        // The innermost, most specific bucket sets the headers first; outer
        // buckets do not overwrite them.
        foreach ($result->toHeaders() as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, (string) $value);
            }
        }

        return $response;
    }
}
