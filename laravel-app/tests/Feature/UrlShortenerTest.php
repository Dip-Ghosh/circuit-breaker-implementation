<?php

namespace Tests\Feature;

use App\Models\ShortUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class UrlShortenerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_creates_short_url_with_custom_alias_and_redirects_with_analytics(): void
    {
        $create = $this->postJson('/api/v1/urls', [
            'long_url' => 'https://example.com/articles/system-design',
            'custom_alias' => 'sd-guide',
        ]);

        $create->assertStatus(201)
            ->assertJson([
                'short_code' => 'sd-guide',
                'long_url' => 'https://example.com/articles/system-design',
            ]);

        $this->withHeader('Referer', 'https://news.example.com')
            ->get('/sd-guide')
            ->assertStatus(302)
            ->assertRedirect('https://example.com/articles/system-design');

        $this->getJson('/api/v1/urls/sd-guide/analytics')
            ->assertStatus(200)
            ->assertJson([
                'short_code' => 'sd-guide',
                'total_clicks' => 1,
                'referrers' => ['https://news.example.com' => 1],
            ]);
    }

    public function test_creates_short_url_with_generated_base62_code(): void
    {
        Redis::shouldReceive('incrby')
            ->once()
            ->with('url_shortener:id_block_cursor', 100000)
            ->andReturn(100000);

        $response = $this->postJson('/api/v1/urls', [
            'long_url' => 'https://example.com/generated',
        ]);

        $response->assertStatus(201);
        $this->assertSame(7, strlen($response->json('short_code')));
    }

    public function test_rejects_duplicate_custom_alias_with_409(): void
    {
        $payload = [
            'long_url' => 'https://example.com/first',
            'custom_alias' => 'dup-code',
        ];

        $this->postJson('/api/v1/urls', $payload)->assertStatus(201);
        $this->postJson('/api/v1/urls', $payload)->assertStatus(409);
    }

    public function test_rejects_reserved_aliases_and_invalid_urls(): void
    {
        foreach (['api', 'demo', 'health', 'admin', 'docs', 'up'] as $reserved) {
            $this->postJson('/api/v1/urls', [
                'long_url' => 'https://example.com',
                'custom_alias' => $reserved,
            ])->assertStatus(422);
        }

        $this->postJson('/api/v1/urls', [
            'long_url' => 'javascript:alert(1)',
        ])->assertStatus(422);
    }

    public function test_expired_short_url_returns_410_and_is_deleted(): void
    {
        ShortUrl::create([
            'short_code' => 'old-link',
            'long_url' => 'https://example.com/expired',
            'is_custom' => true,
            'is_blocked' => false,
            'expires_at' => now()->subMinute(),
        ]);

        $this->get('/old-link')->assertStatus(410);
        $this->assertDatabaseMissing('short_urls', ['short_code' => 'old-link']);
    }

    public function test_deletes_short_url(): void
    {
        $this->postJson('/api/v1/urls', [
            'long_url' => 'https://example.com/to-delete',
            'custom_alias' => 'del-me',
        ])->assertStatus(201);

        $this->deleteJson('/api/v1/urls/del-me')->assertStatus(204);
        $this->get('/del-me')->assertStatus(404);
    }

    public function test_demo_routes_are_not_shadowed_by_short_code_catch_all(): void
    {
        $this->getJson('/demo/circuit/status')
            ->assertStatus(200)
            ->assertJsonStructure(['state', 'failures_in_window']);
    }
}
