<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers for every response.
 *
 * Nginx sets the same headers at the edge; setting them here as well keeps
 * them in place when the app runs behind a different proxy or load balancer.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'SAMEORIGIN');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(self)');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->remove('X-Powered-By');

        if ($request->isSecure() && config('security.hsts.enabled')) {
            $headers->set(
                'Strict-Transport-Security',
                'max-age='.(int) config('security.hsts.max_age').'; includeSubDomains',
            );
        }

        $csp = config('security.content_security_policy');
        if (is_string($csp) && $csp !== '' && ! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', $csp);
        }

        return $response;
    }
}
