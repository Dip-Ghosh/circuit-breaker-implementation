<?php

namespace App\Modules\Cart\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Cart\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class CartController extends Controller
{
    public function __construct(
        private readonly CartService $cartService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $userId = $this->optionalJwtUserId();
        $sessionToken = $request->cookie(config('ecommerce.cart.guest_cookie_name', 'ecom_session_token'));

        return response()->json([
            'cart' => $this->cartService->getSerializedCart($userId, $sessionToken),
        ]);
    }

    public function addItem(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_variant_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $userId = $this->optionalJwtUserId();
        $cookieName = config('ecommerce.cart.guest_cookie_name', 'ecom_session_token');
        $sessionToken = $request->cookie($cookieName);

        try {
            $result = $this->cartService->addItem(
                $userId,
                $sessionToken,
                (int) $validated['product_variant_id'],
                (int) $validated['quantity'],
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        }

        $response = response()->json(['cart' => $result['cart']], 201);

        if ($result['new_session_token']) {
            $response->withCookie(cookie(
                name: $cookieName,
                value: $result['new_session_token'],
                minutes: (int) config('ecommerce.cart.guest_cookie_days', 30) * 24 * 60,
                path: '/',
                domain: null,
                secure: (bool) config('ecommerce.auth.refresh_cookie_secure', false),
                httpOnly: true,
                raw: false,
                sameSite: 'lax',
            ));
        }

        return $response;
    }

    public function updateItem(Request $request, int $variantId): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:100'],
        ]);

        $userId = $this->optionalJwtUserId();
        $sessionToken = $request->cookie(config('ecommerce.cart.guest_cookie_name', 'ecom_session_token'));

        try {
            $cart = $this->cartService->updateItemQuantity($userId, $sessionToken, $variantId, (int) $validated['quantity']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        }

        return response()->json(['cart' => $cart]);
    }

    public function applyCoupon(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'coupon_code' => ['nullable', 'string', 'max:64'],
        ]);

        $userId = $this->optionalJwtUserId();
        $sessionToken = $request->cookie(config('ecommerce.cart.guest_cookie_name', 'ecom_session_token'));

        try {
            $cart = $this->cartService->applyCoupon($userId, $sessionToken, $validated['coupon_code'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        }

        return response()->json(['cart' => $cart]);
    }

    private function optionalJwtUserId(): ?int
    {
        try {
            $user = auth('api')->user();

            return $user?->id;
        } catch (\Throwable) {
            return null;
        }
    }
}
