<?php

namespace App\Shared\Auth\Middleware;

use App\Shared\Auth\AuthUser;
use App\Shared\Exceptions\ServiceException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `role:ops_manager,support_agent`: the caller needs one of the roles (admin always passes). Use after `jwt`. */
class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user instanceof AuthUser) {
            throw ServiceException::unauthenticated();
        }

        if (! $user->hasRole(...$roles)) {
            throw ServiceException::forbidden();
        }

        return $next($request);
    }
}
