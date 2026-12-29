<?php

namespace App\Infrastructure\Resilience\RateLimiter;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Distributed Token Bucket rate limiter.
 *
 * - "redis" driver executes an atomic Lua script using Redis's TIME command
 *   so all servers share one clock with zero race conditions.
 * - "cache" driver uses Laravel's Cache::lock() for local dev / tests without Redis.
 */
class TokenBucketRateLimiter
{
    /**
     * Atomic Redis Token Bucket Lua script.
     *
     * KEYS[1] = bucket key
     * ARGV[1] = capacity (max burst tokens)
     * ARGV[2] = refill rate (tokens per second)
     * ARGV[3] = cost (tokens to consume)
     *
     * Returns: { allowed (0|1), remaining (int), retry_after_ms (int), reset_after_ms (int) }
     */
    public const LUA_SCRIPT = <<<'LUA'
local key = KEYS[1]
local capacity = tonumber(ARGV[1])
local refill_rate = tonumber(ARGV[2])
local cost = tonumber(ARGV[3])

local time = redis.call('TIME')
local now = tonumber(time[1]) + (tonumber(time[2]) / 1000000)

local bucket = redis.call('HMGET', key, 'tokens', 'last_refill')
local tokens = tonumber(bucket[1])
local last_refill = tonumber(bucket[2])

if tokens == nil or last_refill == nil then
    tokens = capacity
    last_refill = now
else
    local elapsed = math.max(0, now - last_refill)
    tokens = math.min(capacity, tokens + (elapsed * refill_rate))
    last_refill = now
end

local allowed = 0
local retry_after_ms = 0

if tokens >= cost then
    allowed = 1
    tokens = tokens - cost
else
    local deficit = cost - tokens
    retry_after_ms = math.ceil((deficit / refill_rate) * 1000)
end

local reset_after_ms = math.ceil(((capacity - tokens) / refill_rate) * 1000)
local ttl = math.max(1, math.ceil((capacity / refill_rate) + 1))

redis.call('HSET', key, 'tokens', tostring(tokens), 'last_refill', tostring(last_refill))
redis.call('EXPIRE', key, ttl)

return { allowed, math.floor(tokens), retry_after_ms, reset_after_ms }
LUA;

    private string $driver;

    private string $redisConnection;

    private string $keyPrefix;

    private bool $failOpen;

    public function __construct(
        ?string $driver = null,
        ?string $redisConnection = null,
        ?string $keyPrefix = null,
        ?bool $failOpen = null,
    ) {
        $this->driver = $driver ?? (string) config('rate_limiter.driver', 'redis');
        $this->redisConnection = $redisConnection ?? (string) config('rate_limiter.redis_connection', 'default');
        $this->keyPrefix = $keyPrefix ?? (string) config('rate_limiter.key_prefix', 'rate_limit:tb:');
        $this->failOpen = $failOpen ?? (bool) config('rate_limiter.fail_open', true);
    }

    public function consume(
        string $key,
        int $capacity,
        float $refillPerSecond,
        int $cost = 1,
    ): TokenBucketResult {
        if ($capacity < 1) {
            throw new \InvalidArgumentException('Bucket capacity must be >= 1.');
        }
        if ($refillPerSecond <= 0) {
            throw new \InvalidArgumentException('Refill rate must be > 0.');
        }
        if ($cost < 1) {
            throw new \InvalidArgumentException('Token cost must be >= 1.');
        }

        $prefixedKey = $this->keyPrefix.$key;

        if ($this->driver === 'cache') {
            return $this->consumeViaCache($prefixedKey, $capacity, $refillPerSecond, $cost);
        }

        try {
            return $this->consumeViaRedis($prefixedKey, $capacity, $refillPerSecond, $cost);
        } catch (Throwable $e) {
            if (! $this->failOpen) {
                throw $e;
            }

            Log::warning('Token bucket Redis error; failing open.', [
                'key' => $prefixedKey,
                'error' => $e->getMessage(),
            ]);

            return new TokenBucketResult(
                allowed: true,
                limit: $capacity,
                remaining: max(0, $capacity - $cost),
                retryAfterSeconds: 0,
                resetAfterSeconds: 0,
            );
        }
    }

    public function reset(string $key): void
    {
        $prefixedKey = $this->keyPrefix.$key;

        if ($this->driver === 'cache') {
            Cache::forget($prefixedKey);

            return;
        }

        Redis::connection($this->redisConnection)->del($prefixedKey);
    }

    public function driver(): string
    {
        return $this->driver;
    }

    private function consumeViaRedis(
        string $key,
        int $capacity,
        float $refillPerSecond,
        int $cost,
    ): TokenBucketResult {
        /** @var array{0:int,1:int,2:int,3:int} $raw */
        $raw = Redis::connection($this->redisConnection)->eval(
            self::LUA_SCRIPT,
            1,
            $key,
            $capacity,
            $refillPerSecond,
            $cost,
        );

        return new TokenBucketResult(
            allowed: (int) $raw[0] === 1,
            limit: $capacity,
            remaining: (int) $raw[1],
            retryAfterSeconds: (int) ceil(((int) $raw[2]) / 1000),
            resetAfterSeconds: (int) ceil(((int) $raw[3]) / 1000),
        );
    }

    private function consumeViaCache(
        string $key,
        int $capacity,
        float $refillPerSecond,
        int $cost,
    ): TokenBucketResult {
        return Cache::lock("lock:{$key}", 5)->block(3, function () use ($key, $capacity, $refillPerSecond, $cost) {
            $now = (float) now()->getPreciseTimestamp(6) / 1_000_000;
            $bucket = Cache::get($key);

            if (! is_array($bucket) || ! isset($bucket['tokens'], $bucket['last_refill'])) {
                $tokens = (float) $capacity;
                $lastRefill = $now;
            } else {
                $elapsed = max(0.0, $now - (float) $bucket['last_refill']);
                $tokens = min((float) $capacity, (float) $bucket['tokens'] + ($elapsed * $refillPerSecond));
                $lastRefill = $now;
            }

            if ($tokens >= $cost) {
                $allowed = true;
                $tokens -= $cost;
                $retryAfterSeconds = 0;
            } else {
                $allowed = false;
                $retryAfterSeconds = (int) ceil(($cost - $tokens) / $refillPerSecond);
            }

            $resetAfterSeconds = (int) ceil(($capacity - $tokens) / $refillPerSecond);
            $ttlSeconds = max(1, (int) ceil(($capacity / $refillPerSecond) + 1));

            Cache::put($key, [
                'tokens' => $tokens,
                'last_refill' => $lastRefill,
            ], now()->addSeconds($ttlSeconds));

            return new TokenBucketResult(
                allowed: $allowed,
                limit: $capacity,
                remaining: (int) floor($tokens),
                retryAfterSeconds: $retryAfterSeconds,
                resetAfterSeconds: $resetAfterSeconds,
            );
        });
    }
}
