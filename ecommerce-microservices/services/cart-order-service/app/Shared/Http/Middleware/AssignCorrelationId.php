<?php

namespace App\Shared\Http\Middleware;

use App\Shared\Messaging\CausationContext;
use App\Shared\Messaging\CorrelationContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * CONTRACTS §2.1: keep a valid incoming X-Correlation-ID (alias X-Request-ID), otherwise mint a UUID,
 * and carry it into logs, outgoing calls, events and the response.
 */
class AssignCorrelationId
{
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = $request->headers->get('X-Correlation-ID') ?? $request->headers->get('X-Request-ID');
        $id = CorrelationContext::isValid($incoming) ? (string) $incoming : (string) Str::uuid();

        CorrelationContext::set($id);
        CausationContext::clear();
        $request->headers->set('X-Correlation-ID', $id);
        Log::withContext(['correlation_id' => $id]);

        $response = $next($request);
        $response->headers->set('X-Correlation-ID', $id);

        return $response;
    }

    public function terminate(): void
    {
        // PHP-FPM reuses nothing between requests, but long-lived runtimes would: start clean.
        CorrelationContext::clear();
    }
}
