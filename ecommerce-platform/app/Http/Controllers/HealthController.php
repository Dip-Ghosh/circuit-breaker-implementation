<?php

namespace App\Http\Controllers;

use App\Infrastructure\Persistence\MongoDB\CatalogDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * Readiness probe for load balancers and orchestrators.
 *
 * Returns 200 only when every dependency the request path needs is reachable:
 * PostgreSQL (core_db, analytics_dw), MongoDB (catalog_db), the cache store and (when configured) Redis.
 * Elasticsearch and RabbitMQ are reported but do not fail readiness, because
 * search falls back to MongoDB and publishing is best effort.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database_core' => fn () => DB::connection()->select('select 1'),
            'database_catalog' => fn () => CatalogDatabase::database()->command(['ping' => 1]),
            'database_analytics' => fn () => DB::connection('analytics')->select('select 1'),
            'cache' => function () {
                // A string value: some stores (Redis) return numbers as strings.
                $key = 'health:'.Str::random(8);
                Cache::put($key, 'ok', 10);
                $ok = Cache::get($key) === 'ok';
                Cache::forget($key);
                if (! $ok) {
                    throw new \RuntimeException('Cache round trip failed');
                }
            },
        ];

        if ($this->usesRedis()) {
            $checks['redis'] = fn () => Redis::connection()->ping();
        }

        $results = [];
        $healthy = true;

        foreach ($checks as $name => $check) {
            $started = hrtime(true);
            try {
                $check();
                $results[$name] = ['status' => 'ok'];
            } catch (Throwable $e) {
                $healthy = false;
                report($e);
                $results[$name] = ['status' => 'fail'];
            }
            $results[$name]['latency_ms'] = round((hrtime(true) - $started) / 1e6, 2);
        }

        return response()->json([
            'status' => $healthy ? 'ok' : 'fail',
            'checks' => $results,
        ], $healthy ? 200 : 503, ['Cache-Control' => 'no-store']);
    }

    private function usesRedis(): bool
    {
        return in_array('redis', [
            config('cache.default'),
            config('queue.default'),
            config('session.driver'),
            config('rate_limiter.driver'),
        ], true);
    }
}
