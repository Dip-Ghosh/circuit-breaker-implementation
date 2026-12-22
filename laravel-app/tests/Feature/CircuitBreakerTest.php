<?php

namespace Tests\Feature;

use App\Services\CircuitBreaker\CircuitBreaker;
use App\Services\CircuitBreaker\CircuitOpenException;
use App\Services\ExpressClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CircuitBreakerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['services.express.url' => 'http://express.test']);
    }

    private function client(): ExpressClient
    {
        return new ExpressClient(new CircuitBreaker('test', failureThreshold: 3, windowSeconds: 60, openSeconds: 30));
    }

    public function test_closed_circuit_passes_successful_responses_through(): void
    {
        Http::fake(['express.test/*' => Http::response(['ok' => true], 200)]);

        $response = $this->client()->get('/products');

        $this->assertSame(200, $response->status());
        $this->assertSame(['ok' => true], $response->json());
    }

    public function test_circuit_opens_after_threshold_and_stops_calling_express(): void
    {
        Http::fake(['express.test/*' => Http::response('boom', 500)]);
        $client = $this->client();
        $fallback = fn ($e) => 'fallback';

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('fallback', $client->get('/products', fallback: $fallback));
        }

        $this->assertSame(CircuitBreaker::OPEN, $client->breaker()->state());

        // Further calls must be short-circuited without any HTTP request.
        $this->assertSame('fallback', $client->get('/products', fallback: $fallback));
        Http::assertSentCount(3);
    }

    public function test_open_circuit_throws_when_no_fallback(): void
    {
        Http::fake(['express.test/*' => Http::response('boom', 500)]);
        $client = $this->client();

        for ($i = 0; $i < 3; $i++) {
            try {
                $client->get('/products');
            } catch (\Throwable) {
            }
        }

        $this->expectException(CircuitOpenException::class);
        $client->get('/products');
    }

    public function test_client_errors_do_not_count_as_failures(): void
    {
        Http::fake(['express.test/*' => Http::response(['error' => 'not found'], 404)]);
        $client = $this->client();

        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(404, $client->get('/missing')->status());
        }

        $this->assertSame(CircuitBreaker::CLOSED, $client->breaker()->state());
    }

    public function test_successes_do_not_reset_failures_in_the_window(): void
    {
        $breaker = new CircuitBreaker('window-test', failureThreshold: 3, windowSeconds: 60, openSeconds: 30);
        $fail = fn () => throw new \RuntimeException('down');
        $fallback = fn () => null;

        // fail, ok, fail, ok, fail: 3 failures inside the window, never 3 in a row.
        $breaker->call($fail, $fallback);
        $breaker->call(fn () => 'ok');
        $breaker->call($fail, $fallback);
        $breaker->call(fn () => 'ok');
        $this->assertSame(2, $breaker->failures());
        $this->assertSame(CircuitBreaker::CLOSED, $breaker->state());

        $breaker->call($fail, $fallback);
        $this->assertSame(CircuitBreaker::OPEN, $breaker->state());
    }

    public function test_window_slides_instead_of_resetting_in_blocks(): void
    {
        $breaker = new CircuitBreaker('sliding', failureThreshold: 3, windowSeconds: 60, openSeconds: 30);
        $fail = fn () => $breaker->call(fn () => throw new \RuntimeException('down'), fn () => null);

        $fail();                       // t=0
        $this->travel(55)->seconds();
        $fail();                       // t=55
        $this->travel(10)->seconds();
        $fail();                       // t=65: t=0 has aged out -> 2 in window
        $this->assertSame(2, $breaker->failures());
        $this->assertSame(CircuitBreaker::CLOSED, $breaker->state());

        // A fixed window restarting at t=60 would only count 2 here (65, 70).
        $this->travel(5)->seconds();
        $fail();                       // t=70: 55, 65, 70 are all within 60s
        $this->assertSame(CircuitBreaker::OPEN, $breaker->state());
    }

    public function test_old_failures_age_out_one_by_one(): void
    {
        $breaker = new CircuitBreaker('ageing', failureThreshold: 5, windowSeconds: 60, openSeconds: 30);
        $fail = fn () => $breaker->call(fn () => throw new \RuntimeException('down'), fn () => null);

        $fail();                       // t=0
        $this->travel(20)->seconds();
        $fail();                       // t=20
        $this->travel(20)->seconds();
        $fail();                       // t=40
        $this->assertSame(3, $breaker->failures());

        $this->travel(25)->seconds();  // t=65: only t=0 expired
        $this->assertSame(2, $breaker->failures());

        $this->travel(20)->seconds();  // t=85: t=20 expired too
        $this->assertSame(1, $breaker->failures());
    }

    public function test_circuit_closes_again_after_successful_probe(): void
    {
        $breaker = new CircuitBreaker('probe-test', failureThreshold: 1, windowSeconds: 60, openSeconds: 30);

        try {
            $breaker->call(fn () => throw new \RuntimeException('down'));
        } catch (\RuntimeException) {
        }
        $this->assertSame(CircuitBreaker::OPEN, $breaker->state());

        // Simulate the cool-down elapsing: the "open" key expires, "tripped" remains.
        Cache::forget('circuit:probe-test:open');
        $this->assertSame(CircuitBreaker::HALF_OPEN, $breaker->state());

        $this->assertSame('recovered', $breaker->call(fn () => 'recovered'));
        $this->assertSame(CircuitBreaker::CLOSED, $breaker->state());
    }

    public function test_failed_probe_reopens_the_circuit(): void
    {
        $breaker = new CircuitBreaker('probe-fail', failureThreshold: 1, windowSeconds: 60, openSeconds: 30);

        try {
            $breaker->call(fn () => throw new \RuntimeException('down'));
        } catch (\RuntimeException) {
        }

        Cache::forget('circuit:probe-fail:open'); // cool-down over -> half-open

        try {
            $breaker->call(fn () => throw new \RuntimeException('still down'));
        } catch (\RuntimeException) {
        }

        $this->assertSame(CircuitBreaker::OPEN, $breaker->state());
    }
}
