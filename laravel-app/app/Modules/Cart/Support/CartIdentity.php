<?php

namespace App\Modules\Cart\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Who a cart request is for: a signed-in user (JWT) or a guest (HTTP-only
 * session cookie). Cart routes are public, so the JWT is optional: a missing
 * or invalid token simply means "guest".
 */
final class CartIdentity
{
    public function __construct(
        public readonly ?int $userId,
        public readonly ?string $sessionToken,
    ) {}

    public static function fromRequest(Request $request): self
    {
        try {
            $userId = auth('api')->user()?->id;
        } catch (Throwable) {
            $userId = null;
        }

        return new self($userId, $request->cookie(self::cookieName()));
    }

    public static function cookieName(): string
    {
        return (string) config('ecommerce.cart.guest_cookie_name', 'ecom_session_token');
    }

    /** Attach a newly created guest session token to the response. */
    public static function attachCookie(JsonResponse $response, ?string $newToken): JsonResponse
    {
        if (! $newToken) {
            return $response;
        }

        return $response->withCookie(cookie(
            name: self::cookieName(),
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
