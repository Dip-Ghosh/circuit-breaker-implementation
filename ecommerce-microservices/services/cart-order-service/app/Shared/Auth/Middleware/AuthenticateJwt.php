<?php

namespace App\Shared\Auth\Middleware;

use App\Shared\Auth\InvalidTokenException;
use App\Shared\Auth\JwtVerifier;
use App\Shared\Exceptions\ServiceException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * `jwt`: a valid Bearer access token is required (401 UNAUTHENTICATED otherwise).
 * The verified caller is available as $request->user() (an AuthUser).
 */
class AuthenticateJwt
{
    protected bool $optional = false;

    public function __construct(private readonly JwtVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            if ($this->optional) {
                return $next($request);
            }

            throw ServiceException::unauthenticated();
        }

        try {
            $user = $this->verifier->verify($token);
        } catch (InvalidTokenException $e) {
            // A bad token is refused even where a token is optional (CONTRACTS §2.3).
            throw ServiceException::unauthenticated('Your session has expired. Please sign in again.');
        }

        $request->setUserResolver(static fn () => $user);
        Log::withContext(['user_id' => $user->id]);

        return $next($request);
    }
}
