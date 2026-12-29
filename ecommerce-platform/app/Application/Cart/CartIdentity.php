<?php

namespace App\Application\Cart;

/**
 * Who a cart operation is for: a signed-in user, or a guest identified by the
 * session token from their cart cookie. The HTTP layer builds it from the
 * request (GuestCartCookie); the cart services only read it.
 */
final class CartIdentity
{
    public function __construct(
        public readonly ?int $userId,
        public readonly ?string $sessionToken,
    ) {}
}
