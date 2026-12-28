<?php

namespace App\Modules\Cart\Services;

use App\Modules\Cart\Models\Cart;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Services\InventoryService;
use Illuminate\Support\Str;
use RuntimeException;

class CartService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly CartMergeService $cartMergeService,
    ) {}

    /**
     * @return array{cart: Cart, new_session_token: ?string}
     */
    public function resolveActiveCart(?int $userId, ?string $sessionToken, bool $create = false): array
    {
        if ($userId !== null) {
            $cart = Cart::where('user_id', $userId)->where('status', 'active')->first();
            if (! $cart && $create) {
                $cart = Cart::create(['user_id' => $userId, 'status' => 'active']);
            }

            return ['cart' => $cart, 'new_session_token' => null];
        }

        if ($sessionToken) {
            $cart = Cart::where('session_token', $sessionToken)->where('status', 'active')->first();
            if ($cart) {
                return ['cart' => $cart, 'new_session_token' => null];
            }
        }

        if (! $create) {
            return ['cart' => null, 'new_session_token' => null];
        }

        $newToken = $sessionToken ?: Str::random(64);
        $cart = Cart::create([
            'session_token' => $newToken,
            'status' => 'active',
        ]);

        return ['cart' => $cart, 'new_session_token' => $newToken];
    }

    /**
     * @return array{cart: array<string, mixed>, new_session_token: ?string}
     */
    public function addItem(?int $userId, ?string $sessionToken, int $variantId, int $quantity): array
    {
        $variant = ProductVariant::with('product')->find($variantId);
        if (! $variant || ! $variant->is_active || $variant->product?->status !== 'active') {
            throw new RuntimeException('Product variant is unavailable.', 404);
        }

        $liveStock = $this->inventoryService->getLiveAvailableStock($variantId);
        $resolved = $this->resolveActiveCart($userId, $sessionToken, true);
        $cart = $resolved['cart'];

        $existing = CartItem::where('cart_id', $cart->id)->where('product_variant_id', $variantId)->first();
        $newQty = ($existing?->quantity ?? 0) + $quantity;

        if ($newQty > $liveStock) {
            throw new RuntimeException("Only {$liveStock} unit(s) available in stock.", 422);
        }

        if ($existing) {
            $existing->update(['quantity' => $newQty]);
        } else {
            CartItem::create([
                'cart_id' => $cart->id,
                'product_variant_id' => $variantId,
                'quantity' => $newQty,
                'added_at' => now(),
            ]);
        }

        $cart->touch();

        return [
            'cart' => $this->cartMergeService->serializeCart($cart->refresh(), $userId),
            'new_session_token' => $resolved['new_session_token'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateItemQuantity(?int $userId, ?string $sessionToken, int $variantId, int $quantity): array
    {
        $resolved = $this->resolveActiveCart($userId, $sessionToken, false);
        $cart = $resolved['cart'];
        if (! $cart) {
            throw new RuntimeException('Cart not found.', 404);
        }

        $item = CartItem::where('cart_id', $cart->id)->where('product_variant_id', $variantId)->first();
        if (! $item) {
            throw new RuntimeException('Item not found in cart.', 404);
        }

        if ($quantity <= 0) {
            $item->delete();
        } else {
            $liveStock = $this->inventoryService->getLiveAvailableStock($variantId);
            if ($quantity > $liveStock) {
                throw new RuntimeException("Only {$liveStock} unit(s) available in stock.", 422);
            }
            $item->update(['quantity' => $quantity]);
        }

        $cart->touch();

        return $this->cartMergeService->serializeCart($cart->refresh(), $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyCoupon(?int $userId, ?string $sessionToken, ?string $couponCode): array
    {
        $resolved = $this->resolveActiveCart($userId, $sessionToken, false);
        $cart = $resolved['cart'];
        if (! $cart) {
            throw new RuntimeException('Cart is empty.', 404);
        }

        $normalized = $couponCode ? strtoupper(trim($couponCode)) : null;
        $cart->update(['coupon_code' => $normalized]);

        return $this->cartMergeService->serializeCart($cart->refresh(), $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSerializedCart(?int $userId, ?string $sessionToken): array
    {
        $resolved = $this->resolveActiveCart($userId, $sessionToken, false);
        if (! $resolved['cart']) {
            return [
                'id' => null,
                'status' => 'active',
                'coupon_code' => null,
                'item_count' => 0,
                'pricing' => [
                    'currency' => config('ecommerce.pricing.currency', 'BDT'),
                    'items' => [],
                    'subtotal' => 0.0,
                    'discount_total' => 0.0,
                    'tax_total' => 0.0,
                    'shipping_total' => 0.0,
                    'grand_total' => 0.0,
                    'coupon' => null,
                    'coupon_error' => null,
                ],
            ];
        }

        return $this->cartMergeService->serializeCart($resolved['cart'], $userId);
    }
}
