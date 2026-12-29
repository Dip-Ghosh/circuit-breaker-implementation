<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Ecommerce\EcommerceTestCase;

class ProductionHardeningTest extends EcommerceTestCase
{
    public function test_login_is_rate_limited_with_the_specific_bucket_headers(): void
    {
        $capacity = (int) config('rate_limiter.buckets.auth_login.capacity');
        $credentials = ['email' => 'nobody@example.com', 'password' => 'wrong-password'];

        for ($i = $capacity - 1; $i >= 0; $i--) {
            $this->postJson('/api/v1/auth/login', $credentials)
                ->assertStatus(401)
                ->assertHeader('X-RateLimit-Limit', (string) $capacity)
                ->assertHeader('X-RateLimit-Remaining', (string) $i);
        }

        $this->postJson('/api/v1/auth/login', $credentials)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('bucket', 'auth_login');
    }

    public function test_invalid_login_returns_401_json(): void
    {
        User::factory()->create(['email' => 'shopper@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 'shopper@example.com', 'password' => 'not-it'])
            ->assertStatus(401)
            ->assertExactJson(['message' => 'Invalid email or password.']);
    }

    public function test_database_errors_during_login_are_not_leaked_to_the_client(): void
    {
        Config::set('app.debug', false);
        DB::connection()->getSchemaBuilder()->drop('users');

        $response = $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'whatever'])
            ->assertStatus(500);

        $this->assertStringNotContainsStringIgnoringCase('sql', $response->getContent());
    }

    public function test_responses_carry_security_headers(): void
    {
        $this->getJson('/api/v1/catalog/categories')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('X-Request-ID');
    }

    public function test_readiness_probe_reports_each_dependency(): void
    {
        $this->getJson('/health/ready')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database_core.status', 'ok')
            ->assertJsonPath('checks.database_catalog.status', 'ok')
            ->assertJsonPath('checks.database_analytics.status', 'ok')
            ->assertJsonPath('checks.cache.status', 'ok');
    }

    public function test_readiness_probe_fails_with_503_when_a_database_is_down(): void
    {
        Config::set('database.connections.analytics.database', '/nonexistent/dir/analytics.sqlite');
        DB::purge('analytics');

        $this->getJson('/health/ready')
            ->assertStatus(503)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('checks.database_analytics.status', 'fail');
    }

    public function test_liveness_probe_is_available(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_metrics_require_the_bearer_token_when_configured(): void
    {
        Config::set('ecommerce.observability.metrics_token', 'scrape-secret');

        $this->get('/metrics')->assertStatus(401);
        $this->get('/metrics', ['Authorization' => 'Bearer wrong'])->assertStatus(401);
        $this->get('/metrics', ['Authorization' => 'Bearer scrape-secret'])->assertOk();
    }

    public function test_webhooks_fail_closed_when_the_gateway_secret_is_missing(): void
    {
        Config::set('ecommerce.payments.webhook_secrets.stripe', null);
        $payload = json_encode(['order_number' => 'ORD-1', 'status' => 'captured']);

        $this->call('POST', '/api/v1/payments/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $payload, ''),
        ], $payload)->assertStatus(401);
    }

    public function test_unknown_payment_providers_are_not_routed(): void
    {
        $this->postJson('/api/v1/payments/webhooks/paypal', [])->assertNotFound();
    }

    public function test_storefront_spa_is_served_and_root_redirects(): void
    {
        $this->get('/')->assertRedirect('/store');
    }

    public function test_create_admin_command_creates_a_super_admin_with_a_strong_password(): void
    {
        putenv('ADMIN_PASSWORD=Str0ng-Passw0rd!');

        try {
            $this->artisan('ecommerce:create-admin', ['email' => 'Ops@Example.com'])->assertSuccessful();
        } finally {
            putenv('ADMIN_PASSWORD');
        }

        $user = User::where('email', 'ops@example.com')->firstOrFail();
        $this->assertTrue($user->hasRole('Super Admin'));
    }

    public function test_create_admin_command_rejects_unknown_roles(): void
    {
        $this->artisan('ecommerce:create-admin', ['email' => 'x@example.com', '--role' => 'God'])->assertFailed();
    }

    public function test_production_seed_creates_roles_but_no_demo_accounts(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('db:seed', ['--class' => 'Database\\Seeders\\EcommerceSeeder', '--force' => true])->assertSuccessful();

        $this->assertDatabaseMissing('users', ['email' => 'admin@example.com']);
        $this->assertDatabaseHas('roles', ['name' => 'Super Admin']);
    }
}
