<?php

namespace App\Modules\Auth\Middleware;

use App\Modules\Observability\Services\PrometheusMetricsService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Rejects revoked JWTs in sub-millisecond time using Redis blocklist (`jwt:blocklist:{jti}`)
 * and enforces instant cutoff when an admin bans a user or increments `token_version`.
 */
class CheckJwtBlocklist
{
    public function __construct(
        private readonly PrometheusMetricsService $metrics,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $payload = JWTAuth::setRequest($request)->parseToken()->getPayload();
            $jti = (string) $payload->get('jti');
            $userId = (int) $payload->get('sub');
            $tokenVersion = (int) ($payload->get('ver') ?? 1);
        } catch (Throwable $e) {
            $this->metrics->incrementAuthBlocklistHit('invalid');

            return response()->json([
                'message' => 'Unauthorized: invalid or expired access token.',
                'error' => 'token_invalid',
            ], 401);
        }

        if ($jti !== '' && $this->isJtiBlocklisted($jti)) {
            $this->metrics->incrementAuthBlocklistHit('revoked');

            return response()->json([
                'message' => 'Unauthorized: token has been revoked.',
                'error' => 'token_revoked',
            ], 401);
        }

        // Check cached user token_version / ban status for instant role/ban revocation
        $cachedState = $this->getUserSecurityState($userId);
        if ($cachedState !== null) {
            if (($cachedState['is_banned'] ?? false) === true) {
                $this->metrics->incrementAuthBlocklistHit('banned');

                return response()->json([
                    'message' => 'Forbidden: account has been suspended.',
                    'error' => 'account_banned',
                ], 403);
            }

            if ($tokenVersion < (int) ($cachedState['token_version'] ?? 1)) {
                $this->metrics->incrementAuthBlocklistHit('version_mismatch');

                return response()->json([
                    'message' => 'Unauthorized: session invalidated due to security or role change.',
                    'error' => 'token_version_mismatch',
                ], 401);
            }
        }

        return $next($request);
    }

    private function isJtiBlocklisted(string $jti): bool
    {
        $key = config('ecommerce.auth.blocklist_prefix', 'jwt:blocklist:').$jti;

        try {
            if (config('cache.default') === 'redis') {
                return (bool) Redis::connection('default')->exists($key);
            }
        } catch (Throwable) {
            // Fall through to Cache store if Redis is unavailable in local/test mode
        }

        return Cache::has($key);
    }

    /**
     * @return array{is_banned: bool, token_version: int}|null
     */
    private function getUserSecurityState(int $userId): ?array
    {
        $key = config('ecommerce.auth.token_version_prefix', 'user:token_version:').$userId;

        try {
            if (config('cache.default') === 'redis') {
                $raw = Redis::connection('default')->get($key);
                if (is_string($raw)) {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                }
            }
        } catch (Throwable) {
            // Fallback below
        }

        $cached = Cache::get($key);

        return is_array($cached) ? $cached : null;
    }
}
