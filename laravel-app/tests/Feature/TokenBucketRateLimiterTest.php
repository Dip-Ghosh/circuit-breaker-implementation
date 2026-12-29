<?php

namespace Tests\Feature;

use App\Services\RateLimiter\TokenBucketRateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\TestCase;

class TokenBucketRateLimiterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_allows_burst_up_to_capacity_then_rejects_and_refills(): void
    {
        $limiter = new TokenBucketRateLimiter(driver: 'cache');

        // Capacity 3, refills 0.5 tokens/sec (1 token every 2 seconds)
        for ($i = 2; $i >= 0; $i--) {
            $result = $limiter->consume('client-a', capacity: 3, refillPerSecond: 0.5);
            $this->assertTrue($result->allowed);
            $this->assertSame($i, $result->remaining);
        }

        // Bucket exhausted
        $blocked = $limiter->consume('client-a', capacity: 3, refillPerSecond: 0.5);
        $this->assertFalse($blocked->allowed);
        $this->assertSame(0, $blocked->remaining);
        $this->assertGreaterThanOrEqual(1, $blocked->retryAfterSeconds);

        // Travel 2 seconds: 1 token should have refilled
        $this->travel(2)->seconds();
        $refilled = $limiter->consume('client-a', capacity: 3, refillPerSecond: 0.5);
        $this->assertTrue($refilled->allowed);
        $this->assertSame(0, $refilled->remaining);
    }

    public function test_supports_custom_token_cost_and_isolated_keys(): void
    {
        $limiter = new TokenBucketRateLimiter(driver: 'cache');

        $first = $limiter->consume('heavy-user', capacity: 5, refillPerSecond: 1.0, cost: 3);
        $this->assertTrue($first->allowed);
        $this->assertSame(2, $first->remaining);

        // Cost 3 cannot be satisfied with only 2 remaining tokens
        $second = $limiter->consume('heavy-user', capacity: 5, refillPerSecond: 1.0, cost: 3);
        $this->assertFalse($second->allowed);
        $this->assertSame(2, $second->remaining);

        // Different key has its own full bucket
        $other = $limiter->consume('other-user', capacity: 5, refillPerSecond: 1.0, cost: 3);
        $this->assertTrue($other->allowed);
        $this->assertSame(2, $other->remaining);
    }

    public function test_redis_driver_executes_atomic_lua_script(): void
    {
        $connection = Mockery::mock();
        $connection->shouldReceive('eval')
            ->once()
            ->with(
                TokenBucketRateLimiter::LUA_SCRIPT,
                1,
                'rate_limit:tb:api:user-1',
                10,
                2.0,
                1,
            )
            ->andReturn([1, 9, 0, 500]);

        $connection->shouldReceive('eval')
            ->once()
            ->with(
                TokenBucketRateLimiter::LUA_SCRIPT,
                1,
                'rate_limit:tb:api:user-1',
                10,
                2.0,
                1,
            )
            ->andReturn([0, 0, 1200, 5000]);

        Redis::shouldReceive('connection')
            ->twice()
            ->with('default')
            ->andReturn($connection);

        $limiter = new TokenBucketRateLimiter(driver: 'redis');

        $allowed = $limiter->consume('api:user-1', capacity: 10, refillPerSecond: 2.0, cost: 1);
        $this->assertTrue($allowed->allowed);
        $this->assertSame(9, $allowed->remaining);
        $this->assertSame(1, $allowed->resetAfterSeconds);

        $blocked = $limiter->consume('api:user-1', capacity: 10, refillPerSecond: 2.0, cost: 1);
        $this->assertFalse($blocked->allowed);
        $this->assertSame(0, $blocked->remaining);
        $this->assertSame(2, $blocked->retryAfterSeconds);
        $this->assertSame(5, $blocked->resetAfterSeconds);
    }

    public function test_redis_driver_fails_open_when_enabled(): void
    {
        $connection = Mockery::mock();
        $connection->shouldReceive('eval')
            ->once()
            ->andThrow(new \RuntimeException('Redis unreachable'));

        Redis::shouldReceive('connection')
            ->once()
            ->andReturn($connection);

        $limiter = new TokenBucketRateLimiter(driver: 'redis', failOpen: true);

        $result = $limiter->consume('api:user-2', capacity: 5, refillPerSecond: 1.0);
        $this->assertTrue($result->allowed);
        $this->assertSame(4, $result->remaining);
    }

    public function test_demo_rate_limit_endpoint_returns_headers_and_429(): void
    {
        // Read the "demo" preset so the test follows config/rate_limiter.php
        $capacity = (int) config('rate_limiter.buckets.demo.capacity');
        $this->assertGreaterThan(0, $capacity);

        for ($i = $capacity - 1; $i >= 0; $i--) {
            $this->getJson('/demo/rate-limit')
                ->assertStatus(200)
                ->assertHeader('X-RateLimit-Limit', (string) $capacity)
                ->assertHeader('X-RateLimit-Remaining', (string) $i);
        }

        $this->getJson('/demo/rate-limit')
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', (string) $capacity)
            ->assertHeader('X-RateLimit-Remaining', '0')
            ->assertHeader('Retry-After')
            ->assertJsonStructure(['error', 'bucket', 'retry_after']);
    }

    public function test_reset_clears_bucket_state(): void
    {
        $limiter = new TokenBucketRateLimiter(driver: 'cache');
        $limiter->consume('reset-me', capacity: 1, refillPerSecond: 0.1);
        $this->assertFalse($limiter->consume('reset-me', capacity: 1, refillPerSecond: 0.1)->allowed);

        $limiter->reset('reset-me');
        $this->assertTrue($limiter->consume('reset-me', capacity: 1, refillPerSecond: 0.1)->allowed);
    }
}
