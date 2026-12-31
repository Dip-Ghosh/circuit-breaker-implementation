<?php

namespace App\Shared\Http\Middleware;

use App\Shared\Observability\Metrics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * http_requests_total{method,route,status} and http_request_duration_seconds{method,route}. The route
 * label is the route's URI pattern (or "unmatched"), never the raw path, so cardinality stays bounded.
 */
class RecordHttpMetrics
{
    public function __construct(private readonly Metrics $metrics) {}

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('metrics.started_at', microtime(true));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $started = (float) $request->attributes->get('metrics.started_at', microtime(true));
        $route = $request->route()?->uri() ?? 'unmatched';
        $route = '/'.ltrim($route, '/');

        if ($route === '/metrics') {
            return;
        }

        $this->metrics->increment('http_requests_total', 'HTTP requests handled.', [
            'method' => $request->getMethod(), 'route' => $route, 'status' => $response->getStatusCode(),
        ]);
        $this->metrics->observe('http_request_duration_seconds', 'HTTP request duration.', [
            'method' => $request->getMethod(), 'route' => $route,
        ], microtime(true) - $started);
    }
}
