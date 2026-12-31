<?php

namespace App\Shared\Http\Middleware;

use App\Shared\Exceptions\ServiceException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards /internal/* (service to service). The gateway never routes these paths; the shared token is
 * the second lock. Constant-time comparison, and closed when the token is not configured.
 */
class InternalOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.internal_token');
        $given = (string) $request->headers->get('X-Internal-Token', '');

        if ($expected === '' || ! hash_equals($expected, $given)) {
            throw ServiceException::forbidden('This endpoint is for internal use only.');
        }

        return $next($request);
    }
}
