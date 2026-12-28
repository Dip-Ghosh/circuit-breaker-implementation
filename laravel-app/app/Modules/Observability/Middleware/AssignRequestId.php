<?php

namespace App\Modules\Observability\Middleware;

use App\Modules\Observability\Services\PrometheusMetricsService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attaches a correlation `X-Request-ID` to every HTTP request, response, Monolog log context,
 * and records Prometheus HTTP request count + duration histogram metrics.
 */
class AssignRequestId
{
    public const HEADER = 'X-Request-ID';

    public function __construct(
        private readonly PrometheusMetricsService $metrics,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = (string) ($request->header(self::HEADER) ?: Str::uuid());
        $request->headers->set(self::HEADER, $requestId);
        $request->attributes->set('request_id', $requestId);

        // Attach correlation ID & basic request metadata to every Monolog entry in this lifecycle
        Log::withContext([
            'request_id' => $requestId,
            'http_method' => $request->method(),
            'http_path' => $request->path(),
            'client_ip' => $request->ip(),
        ]);

        // Attach Sentry scope metadata safely without forcing premature guard resolution
        if (app()->bound('sentry')) {
            try {
                \Sentry\configureScope(function (\Sentry\State\Scope $scope) use ($requestId, $request): void {
                    $scope->setTag('request_id', $requestId);
                    $scope->setExtra('route', $request->path());
                });
            } catch (\Throwable) {
                // Never break request lifecycle due to telemetry
            }
        }

        $start = microtime(true);

        /** @var Response $response */
        $response = $next($request);

        // Enrich Sentry scope with authenticated user & roles after route middleware has run
        if (app()->bound('sentry')) {
            try {
                $user = $request->user('api');
                if ($user) {
                    \Sentry\configureScope(function (\Sentry\State\Scope $scope) use ($user): void {
                        $scope->setUser([
                            'id' => (string) $user->id,
                            'email' => $user->email,
                        ]);
                        $scope->setTag('user_roles', implode(',', $user->getRoleNames()->all()));
                    });
                }
            } catch (\Throwable) {
                // Never break request lifecycle due to telemetry
            }
        }

        $durationSeconds = max(0.0, microtime(true) - $start);
        $response->headers->set(self::HEADER, $requestId);

        // Skip recording scrapes of /metrics itself
        if ($request->path() !== 'metrics') {
            $routeLabel = $request->route()?->uri() ?: $request->path();
            $this->metrics->recordHttpRequest(
                $request->method(),
                $routeLabel,
                $response->getStatusCode(),
                $durationSeconds,
            );
        }

        return $response;
    }
}
