<?php

namespace App\Http\Support;

use App\Application\Cart\CartIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The HTTP side of cart identity: reads the optional JWT and the HTTP-only
 * guest cookie, and sets the cookie when a guest cart is created. Cart routes
 * are public, so a missing or invalid token simply means "guest".
 */
final class GuestCartCookie
{
    public static function identity(Request $request): CartIdentity
    {
        try {
            $userId = auth('api')->user()?->id;
        } catch (Throwable) {
            $userId = null;
        }

        return new CartIdentity($userId, $request->cookie(self::name()));
    }

    public static function name(): string
    {
        return (string) config('ecommerce.cart.guest_cookie_name', 'ecom_session_token');
    }

    /** Attach a newly created guest session token to the response. */
    public static function attach(JsonResponse $response, ?string $newToken): JsonResponse
    {
        if (! $newToken) {
            return $response;
        }

        return $response->withCookie(cookie(
            name: self::name(),
            value: $newToken,
            minutes: (int) config('ecommerce.cart.guest_cookie_days', 30) * 24 * 60,
            path: '/',
            domain: null,
            secure: (bool) config('ecommerce.auth.refresh_cookie_secure', false),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        ));
    }
}
