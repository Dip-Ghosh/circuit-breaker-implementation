<?php

namespace Tests\Feature\Ecommerce;

use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class AuthJwtSecurityTest extends EcommerceTestCase
{
    public function test_register_login_refresh_rotation_and_reuse_detection(): void
    {
        // 1. Register user
        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $registerResponse->assertCreated()
            ->assertJsonStructure(['user', 'access_token', 'token_type', 'expires_in'])
            ->assertCookie('ecom_refresh_token');

        $oldRefreshCookie = $registerResponse->getCookie('ecom_refresh_token', false);
        $this->assertNotNull($oldRefreshCookie);
        $oldRawRefresh = $oldRefreshCookie->getValue();

        // Raw refresh token must NEVER be stored in plaintext
        $this->assertDatabaseMissing('refresh_tokens', ['token_hash' => $oldRawRefresh]);
        $this->assertDatabaseHas('refresh_tokens', ['token_hash' => hash('sha256', $oldRawRefresh)]);

        // 2. Rotate refresh token
        $refreshResponse = $this->withCredentials()
            ->withUnencryptedCookie('ecom_refresh_token', $oldRawRefresh)
            ->postJson('/api/v1/auth/refresh');

        $refreshResponse->assertOk()
            ->assertJsonStructure(['access_token', 'user']);

        $newRefreshCookie = $refreshResponse->getCookie('ecom_refresh_token', false);
        $newAccessToken = $refreshResponse->json('access_token');
        $this->assertNotSame($oldRawRefresh, $newRefreshCookie->getValue());

        // Old refresh token is revoked immediately
        $oldRow = RefreshToken::where('token_hash', hash('sha256', $oldRawRefresh))->first();
        $this->assertNotNull($oldRow->revoked_at);

        // 3. CRITICAL: Replay already-revoked refresh token -> must revoke ALL sessions!
        $reuseResponse = $this->withCredentials()
            ->withUnencryptedCookie('ecom_refresh_token', $oldRawRefresh)
            ->postJson('/api/v1/auth/refresh');

        $reuseResponse->assertUnauthorized()
            ->assertJsonFragment(['message' => 'Refresh token reuse detected. All active sessions have been revoked for security. Please log in again.']);

        $this->assertSame(0, RefreshToken::whereNull('revoked_at')->count());

        // Previously valid access token must now be rejected due to bumped token_version
        auth('api')->forgetUser();
        $this->withHeader('Authorization', "Bearer {$newAccessToken}")
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_logout_blocklists_jwt_jti_immediately(): void
    {
        $user = User::create([
            'name' => 'Bob',
            'email' => 'bob@example.com',
            'password' => Hash::make('Password123!'),
            'token_version' => 1,
        ]);
        $user->assignRole('Customer');

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'bob@example.com',
            'password' => 'Password123!',
        ])->assertOk();

        $token = $login->json('access_token');
        $refresh = $login->getCookie('ecom_refresh_token', false)->getValue();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->withCredentials()
            ->withUnencryptedCookie('ecom_refresh_token', $refresh)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        // Blocklisted JTI must be rejected immediately
        auth('api')->forgetUser();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_admin_ban_revokes_active_jwt_immediately(): void
    {
        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => Hash::make('Password123!'),
            'token_version' => 1,
        ]);
        $admin->assignRole('Super Admin');

        $victim = User::create([
            'name' => 'Victim',
            'email' => 'victim@example.com',
            'password' => Hash::make('Password123!'),
            'token_version' => 1,
        ]);
        $victim->assignRole('Customer');

        $adminToken = $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'Password123!'])->json('access_token');
        $this->resetJwtGuard();
        $victimToken = $this->postJson('/api/v1/auth/login', ['email' => 'victim@example.com', 'password' => 'Password123!'])->json('access_token');

        $this->resetJwtGuard();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("/api/v1/admin/users/{$victim->id}/ban", ['is_banned' => true])
            ->assertOk();

        $this->resetJwtGuard();
        $this->withHeader('Authorization', "Bearer {$victimToken}")
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403);
    }
}
