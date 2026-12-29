<?php

namespace Tests\Feature;

use App\Services\CircuitBreaker\CircuitBreaker;
use App\Services\ExpressClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DemoRoutesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.express.url' => 'http://express.test',
            'services.express.failure_threshold' => 2,
        ]);
    }

    public function test_products_route_proxies_the_express_response(): void
    {
        Http::fake(['express.test/products' => Http::response(['data' => [['id' => 1]]], 200)]);

        $this->getJson('/demo/products')
            ->assertOk()
            ->assertExactJson(['data' => [['id' => 1]]]);
    }

    public function test_server_error_returns_degraded_503(): void
    {
        Http::fake(['express.test/*' => Http::response('boom', 500)]);

        $this->getJson('/demo/unstable')
            ->assertStatus(503)
            ->assertJson([
                'data' => [],
                'degraded' => true,
                'reason' => 'Express returned HTTP 500',
                'circuit' => CircuitBreaker::CLOSED,
            ]);
    }

    public function test_timeout_on_slow_route_returns_degraded_503(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->getJson('/demo/slow')
            ->assertStatus(503)
            ->assertJsonPath('degraded', true)
            ->assertJsonPath('reason', 'timed out');
    }

    public function test_client_errors_are_passed_through_unchanged(): void
    {
        Http::fake(['express.test/*' => Http::response(['error' => 'nope'], 404)]);

        $this->getJson('/demo/products')
            ->assertNotFound()
            ->assertExactJson(['error' => 'nope']);
    }

    public function test_breaker_opens_after_threshold_and_status_reports_it(): void
    {
        Http::fake(['express.test/*' => Http::response('boom', 500)]);

        $this->getJson('/demo/unstable')->assertStatus(503);
        $this->getJson('/demo/unstable')->assertStatus(503);

        $this->getJson('/demo/unstable')
            ->assertStatus(503)
            ->assertJsonPath('circuit', CircuitBreaker::OPEN)
            ->assertJsonPath('reason', "Circuit 'express-api' is open");

        Http::assertSentCount(2);

        $this->getJson('/demo/circuit/status')
            ->assertOk()
            ->assertExactJson(['state' => CircuitBreaker::OPEN, 'failures_in_window' => 0]);
    }

    public function test_status_counts_failures_in_window_while_closed(): void
    {
        Http::fake(['express.test/*' => Http::response('boom', 500)]);

        $this->getJson('/demo/unstable');

        $this->getJson('/demo/circuit/status')
            ->assertExactJson(['state' => CircuitBreaker::CLOSED, 'failures_in_window' => 1]);
    }

    public function test_reset_route_closes_an_open_circuit(): void
    {
        Http::fake(['express.test/*' => Http::response('boom', 500)]);
        $this->getJson('/demo/unstable');
        $this->getJson('/demo/unstable');

        $this->getJson('/demo/circuit/reset')
            ->assertOk()
            ->assertExactJson(['state' => CircuitBreaker::CLOSED]);
    }

    public function test_client_builds_breaker_from_config(): void
    {
        config(['services.express.failure_threshold' => 1]);
        Http::fake(['express.test/*' => Http::response('boom', 503)]);

        $client = new ExpressClient;
        $client->get('/products', fallback: fn () => null);

        $this->assertSame(CircuitBreaker::OPEN, $client->breaker()->state());
    }
}
