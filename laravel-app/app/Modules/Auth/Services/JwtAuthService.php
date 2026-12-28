<?php

namespace App\Modules\Auth\Services;

use App\Models\User;
use App\Modules\Auth\Models\RefreshToken;
use App\Modules\Cart\Services\CartMergeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use RuntimeException;
use Throwable;

class JwtAuthService
{
    public function __construct(
        private readonly CartMergeService $cartMergeService,
    ) {}

    /**
     * Register a customer account, issue dual tokens, and merge any guest cart.
     *
     * @param  array{name: string, email: string, password: string, phone?: string|null}  $data
     * @return array<string, mixed>
     */
    public function register(array $data, ?string $guestSessionToken, ?string $deviceInfo, ?string $ip): array
    {
        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'phone' => $data['phone'] ?? null,
            'password' => Hash::make($data['password']),
            'token_version' => 1,
            'is_banned' => false,
        ]);

        // Assign default Customer role if Spatie roles are seeded
        try {
            $user->assignRole(config('ecommerce.roles.customer', 'Customer'));
        } catch (Throwable) {
            // Allow registration even before RoleSeeder runs in minimal tests
        }

        $this->syncUserSecurityState($user);

        $accessToken = auth('api')->login($user);
        $refresh = $this->issueRefreshToken($user, null, $deviceInfo, $ip);
        $cartMerge = $this->cartMergeService->mergeGuestCartIntoUser($user->id, $guestSessionToken);

        return [
            'user' => $this->formatUser($user),
            'access_token' => $accessToken,
            'token_type' => 'bearer',
            'expires_in' => config('ecommerce.auth.access_ttl_minutes', 15) * 60,
            'refresh_token_raw' => $refresh['raw'],
            'refresh_expires_at' => $refresh['model']->expires_at,
            'cart' => $cartMerge['cart'],
            'merge_notices' => $cartMerge['merge_notices'],
            'clear_guest_cart_cookie' => $cartMerge['clear_guest_cookie'],
        ];
    }

    /**
     * Authenticate user, issue dual tokens, and merge guest cart inside the login response flow.
     *
     * @return array<string, mixed>
     */
    public function login(string $email, string $password, ?string $guestSessionToken, ?string $deviceInfo, ?string $ip): array
    {
        $user = User::where('email', strtolower($email))->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            throw new RuntimeException('Invalid email or password.', 401);
        }

        if ($user->is_banned) {
            throw new RuntimeException('Account has been suspended.', 403);
        }

        $this->syncUserSecurityState($user);

        $accessToken = auth('api')->login($user);
        $refresh = $this->issueRefreshToken($user, null, $deviceInfo, $ip);
        $cartMerge = $this->cartMergeService->mergeGuestCartIntoUser($user->id, $guestSessionToken);

        return [
            'user' => $this->formatUser($user),
            'access_token' => $accessToken,
            'token_type' => 'bearer',
            'expires_in' => config('ecommerce.auth.access_ttl_minutes', 15) * 60,
            'refresh_token_raw' => $refresh['raw'],
            'refresh_expires_at' => $refresh['model']->expires_at,
            'cart' => $cartMerge['cart'],
            'merge_notices' => $cartMerge['merge_notices'],
            'clear_guest_cart_cookie' => $cartMerge['clear_guest_cookie'],
        ];
    }

    /**
     * Rotate a refresh token with strict reuse detection.
     * If an already-revoked token is presented, revoke ALL refresh tokens for that user
     * and bump token_version so any stolen access tokens are immediately cut off.
     *
     * @return array<string, mixed>
     */
    public function refresh(?string $rawRefreshToken, ?string $deviceInfo, ?string $ip): array
    {
        if (! $rawRefreshToken) {
            throw new RuntimeException('Refresh token missing.', 401);
        }

        $hash = $this->hashToken($rawRefreshToken);

        $result = DB::transaction(function () use ($hash, $deviceInfo, $ip) {
            $token = RefreshToken::where('token_hash', $hash)->lockForUpdate()->first();

            if (! $token) {
                return ['error' => 'Invalid refresh token.', 'code' => 401];
            }

            // CRITICAL SECURITY CHECK: Reuse of an already-revoked refresh token indicates theft!
            // Return error instead of throwing inside DB::transaction so revocation COMMITS cleanly!
            if ($token->isRevoked()) {
                $user = User::find($token->user_id);
                if ($user) {
                    $this->revokeAllUserSessions($user);
                }

                return [
                    'error' => 'Refresh token reuse detected. All active sessions have been revoked for security. Please log in again.',
                    'code' => 401,
                ];
            }

            if ($token->isExpired()) {
                $token->update(['revoked_at' => now()]);

                return ['error' => 'Refresh token has expired. Please log in again.', 'code' => 401];
            }

            $user = User::find($token->user_id);
            if (! $user || $user->is_banned) {
                $token->update(['revoked_at' => now()]);

                return ['error' => 'Account is unavailable or suspended.', 'code' => 403];
            }

            // Issue new Refresh Token in the same family and immediately revoke the old one
            $newRefresh = $this->issueRefreshToken($user, $token->family_id, $deviceInfo, $ip);

            $token->update([
                'revoked_at' => now(),
                'replaced_by_hash' => $newRefresh['model']->token_hash,
            ]);

            $this->syncUserSecurityState($user);
            $accessToken = auth('api')->login($user);

            return [
                'user' => $this->formatUser($user),
                'access_token' => $accessToken,
                'token_type' => 'bearer',
                'expires_in' => config('ecommerce.auth.access_ttl_minutes', 15) * 60,
                'refresh_token_raw' => $newRefresh['raw'],
                'refresh_expires_at' => $newRefresh['model']->expires_at,
            ];
        });

        if (isset($result['error'])) {
            throw new RuntimeException($result['error'], $result['code']);
        }

        return $result;
    }

    /**
     * Single-device logout: blocklist the active JWT jti in Redis + revoke current refresh token.
     */
    public function logout(?string $rawRefreshToken): void
    {
        $this->blocklistCurrentAccessToken();

        if ($rawRefreshToken) {
            RefreshToken::where('token_hash', $this->hashToken($rawRefreshToken))
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }
    }

    /**
     * Global logout (all devices): blocklist current jti, revoke all refresh tokens, bump token_version.
     */
    public function logoutAll(User $user): void
    {
        $this->blocklistCurrentAccessToken();
        $this->revokeAllUserSessions($user);
    }

    /**
     * Immediately cut off a user's access (used on role demotion, ban, or token reuse detection).
     */
    public function revokeAllUserSessions(User $user): void
    {
        RefreshToken::where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $user->increment('token_version');
        $user->refresh();

        $this->syncUserSecurityState($user);
    }

    public function syncUserSecurityState(User $user): void
    {
        $key = config('ecommerce.auth.token_version_prefix', 'user:token_version:').$user->id;
        $payload = [
            'is_banned' => (bool) $user->is_banned,
            'token_version' => (int) ($user->token_version ?? 1),
        ];

        $ttl = max(3600, config('ecommerce.auth.refresh_ttl_days', 14) * 86400);

        try {
            if (config('cache.default') === 'redis') {
                Redis::connection('default')->setex($key, $ttl, json_encode($payload));

                return;
            }
        } catch (Throwable) {
            // Fallback to Laravel Cache store
        }

        Cache::put($key, $payload, $ttl);
    }

    public function blocklistCurrentAccessToken(): void
    {
        try {
            $payload = JWTAuth::parseToken()->getPayload();
            $jti = (string) $payload->get('jti');
            $exp = (int) $payload->get('exp');
            $ttl = max(1, $exp - time());

            if ($jti === '') {
                return;
            }

            $key = config('ecommerce.auth.blocklist_prefix', 'jwt:blocklist:').$jti;

            try {
                if (config('cache.default') === 'redis') {
                    Redis::connection('default')->setex($key, $ttl, '1');

                    return;
                }
            } catch (Throwable) {
                // Fallback below
            }

            Cache::put($key, '1', $ttl);
        } catch (Throwable) {
            // Token already absent/expired — nothing to blocklist
        }
    }

    /**
     * @return array{raw: string, model: RefreshToken}
     */
    private function issueRefreshToken(User $user, ?string $familyId, ?string $deviceInfo, ?string $ip): array
    {
        $raw = Str::random(80);
        $ttlDays = (int) config('ecommerce.auth.refresh_ttl_days', 14);

        $model = RefreshToken::create([
            'user_id' => $user->id,
            'token_hash' => $this->hashToken($raw),
            'family_id' => $familyId ?? (string) Str::uuid(),
            'device_info' => $deviceInfo ? Str::limit($deviceInfo, 250, '') : null,
            'ip_address' => $ip,
            'expires_at' => now()->addDays($ttlDays),
        ]);

        return ['raw' => $raw, 'model' => $model];
    }

    private function hashToken(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    /**
     * @return array<string, mixed>
     */
    public function formatUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'is_banned' => (bool) $user->is_banned,
            'roles' => $user->getRoleNames()->values()->all(),
            'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
        ];
    }
}
