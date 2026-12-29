<?php

namespace Tests\Unit;

use App\Infrastructure\Resilience\CircuitBreaker\CircuitBreaker;
use App\Infrastructure\Resilience\CircuitBreaker\CircuitOpenException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

class CircuitBreakerUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    private function openBreaker(string $name = 'unit'): CircuitBreaker
    {
        $breaker = new CircuitBreaker($name, failureThreshold: 1, windowSeconds: 60, openSeconds: 30);
        $breaker->call(fn () => throw new RuntimeException('down'), fn () => null);

        return $breaker;
    }

    public function test_new_breaker_starts_closed_with_no_failures(): void
    {
        $breaker = new CircuitBreaker('fresh');

        $this->assertSame(CircuitBreaker::CLOSED, $breaker->state());
        $this->assertSame(0, $breaker->failures());
    }

    public function test_successful_call_returns_the_action_result(): void
    {
        $this->assertSame(42, (new CircuitBreaker('ok'))->call(fn () => 42));
    }

    public function test_failure_without_fallback_rethrows_the_original_exception(): void
    {
        $breaker = new CircuitBreaker('rethrow', failureThreshold: 5);

        try {
            $breaker->call(fn () => throw new RuntimeException('original'));
            $this->fail('Expected exception');
        } catch (RuntimeException $e) {
            $this->assertSame('original', $e->getMessage());
        }

        $this->assertSame(1, $breaker->failures());
    }

    public function test_fallback_receives_the_thrown_exception(): void
    {
        $breaker = new CircuitBreaker('fallback-arg', failureThreshold: 5);

        $message = $breaker->call(
            fn () => throw new RuntimeException('why'),
            fn (\Throwable $e) => $e->getMessage(),
        );

        $this->assertSame('why', $message);
    }

    public function test_open_circuit_does_not_run_the_action(): void
    {
        $breaker = $this->openBreaker();
        $ran = false;

        $result = $breaker->call(function () use (&$ran) {
            $ran = true;
        }, fn ($e) => $e);

        $this->assertFalse($ran);
        $this->assertInstanceOf(CircuitOpenException::class, $result);
    }

    public function test_circuit_reopens_on_its_own_after_cool_down_into_half_open(): void
    {
        $breaker = $this->openBreaker('cooldown');

        $this->travel(31)->seconds();

        $this->assertSame(CircuitBreaker::HALF_OPEN, $breaker->state());
    }

    public function test_half_open_allows_only_one_probe_at_a_time(): void
    {
        $breaker = $this->openBreaker('single-probe');
        Cache::forget('circuit:single-probe:open');

        // Hold the probe slot from "another process".
        Cache::add('circuit:single-probe:probe', 1, 10);

        $this->expectException(CircuitOpenException::class);
        $breaker->call(fn () => 'should not run');
    }

    public function test_reset_clears_state_and_failures(): void
    {
        $breaker = new CircuitBreaker('resettable', failureThreshold: 5);
        $breaker->call(fn () => throw new RuntimeException('x'), fn () => null);
        $this->assertSame(1, $breaker->failures());

        $breaker->reset();

        $this->assertSame(0, $breaker->failures());
        $this->assertSame(CircuitBreaker::CLOSED, $breaker->state());
    }

    public function test_breakers_with_different_names_are_independent(): void
    {
        $this->openBreaker('a');

        $this->assertSame(CircuitBreaker::OPEN, (new CircuitBreaker('a'))->state());
        $this->assertSame(CircuitBreaker::CLOSED, (new CircuitBreaker('b'))->state());
    }
}
