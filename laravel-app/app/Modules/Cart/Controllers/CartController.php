<?php

namespace App\Modules\Cart\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Cart\Services\CartService;
use App\Modules\Cart\Support\CartIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Thin HTTP layer: validate, resolve who the cart is for, delegate.
 * Business errors are ShopExceptions, rendered as JSON by bootstrap/app.php.
 */
class CartController extends Controller
{
    public function __construct(
        private readonly CartService $cartService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'cart' => $this->cartService->getSerializedCart(CartIdentity::fromRequest($request)),
        ]);
    }

    public function addItem(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_variant_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->cartService->addItem(
            CartIdentity::fromRequest($request),
            (int) $validated['product_variant_id'],
            (int) $validated['quantity'],
        );

        return CartIdentity::attachCookie(
            response()->json(['cart' => $result['cart']], 201),
            $result['new_session_token'],
        );
    }

    public function updateItem(Request $request, int $variantId): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:100'],
        ]);

        return response()->json([
            'cart' => $this->cartService->updateItemQuantity(
                CartIdentity::fromRequest($request),
                $variantId,
                (int) $validated['quantity'],
            ),
        ]);
    }

    public function removeItem(Request $request, int $variantId): JsonResponse
    {
        return response()->json([
            'cart' => $this->cartService->updateItemQuantity(CartIdentity::fromRequest($request), $variantId, 0),
        ]);
    }

    public function applyCoupon(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'coupon_code' => ['nullable', 'string', 'max:64'],
        ]);

        return response()->json([
            'cart' => $this->cartService->applyCoupon(
                CartIdentity::fromRequest($request),
                $validated['coupon_code'] ?? null,
            ),
        ]);
    }
}
