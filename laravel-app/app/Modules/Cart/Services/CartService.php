<?php

namespace App\Modules\Cart\Services;

use App\Modules\Cart\Models\Cart;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Cart\Support\CartIdentity;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Shared\Exceptions\ShopException;
use Illuminate\Support\Str;

class CartService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly CartMergeService $cartMergeService,
    ) {}

    /**
     * The active cart for a user or guest, optionally creating it. A new guest
     * cart comes back with the session token to set as a cookie.
     *
     * @return array{cart: ?Cart, new_session_token: ?string}
     */
    public function resolveActiveCart(CartIdentity $identity, bool $create = false): array
    {
        if ($identity->userId !== null) {
            $cart = Cart::where('user_id', $identity->userId)->where('status', 'active')->first();
            if (! $cart && $create) {
                $cart = Cart::create(['user_id' => $identity->userId, 'status' => 'active']);
            }

            return ['cart' => $cart, 'new_session_token' => null];
        }

        if ($identity->sessionToken) {
            $cart = Cart::where('session_token', $identity->sessionToken)->where('status', 'active')->first();
            if ($cart) {
                return ['cart' => $cart, 'new_session_token' => null];
            }
        }

        if (! $create) {
            return ['cart' => null, 'new_session_token' => null];
        }

        // Never reuse a token the client made up: always mint a fresh one.
        $newToken = Str::random(64);
        $cart = Cart::create(['session_token' => $newToken, 'status' => 'active']);

        return ['cart' => $cart, 'new_session_token' => $newToken];
    }

    /**
     * @return array{cart: array<string, mixed>, new_session_token: ?string}
     */
    public function addItem(CartIdentity $identity, int $variantId, int $quantity): array
    {
        $variant = ProductVariant::with('product')->find($variantId);
        if (! $variant || ! $variant->is_active || $variant->product?->status !== 'active') {
            throw ShopException::notFound('This product is no longer available.');
        }

        $resolved = $this->resolveActiveCart($identity, create: true);
        $cart = $resolved['cart'];

        $existing = CartItem::where('cart_id', $cart->id)->where('product_variant_id', $variantId)->first();
        $newQty = ($existing?->quantity ?? 0) + $quantity;
        $this->assertInStock($variantId, $newQty);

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
            'cart' => $this->cartMergeService->serializeCart($cart->refresh(), $identity->userId),
            'new_session_token' => $resolved['new_session_token'],
        ];
    }

    /**
     * Set a line's quantity; 0 removes it.
     *
     * @return array<string, mixed>
     */
    public function updateItemQuantity(CartIdentity $identity, int $variantId, int $quantity): array
    {
        $cart = $this->resolveActiveCart($identity)['cart']
            ?? throw ShopException::notFound('Your cart is empty.');

        $item = CartItem::where('cart_id', $cart->id)->where('product_variant_id', $variantId)->first()
            ?? throw ShopException::notFound('This item is not in your cart.');

        if ($quantity <= 0) {
            $item->delete();
        } else {
            $this->assertInStock($variantId, $quantity);
            $item->update(['quantity' => $quantity]);
        }

        $cart->touch();

        return $this->cartMergeService->serializeCart($cart->refresh(), $identity->userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyCoupon(CartIdentity $identity, ?string $couponCode): array
    {
        $cart = $this->resolveActiveCart($identity)['cart']
            ?? throw ShopException::notFound('Add something to your cart before using a coupon.');

        $normalized = $couponCode ? strtoupper(trim($couponCode)) : null;
        $cart->update(['coupon_code' => $normalized ?: null]);

        return $this->cartMergeService->serializeCart($cart->refresh(), $identity->userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSerializedCart(CartIdentity $identity): array
    {
        $cart = $this->resolveActiveCart($identity)['cart'];

        return $cart
            ? $this->cartMergeService->serializeCart($cart, $identity->userId)
            : $this->cartMergeService->emptyCart();
    }

    private function assertInStock(int $variantId, int $quantity): void
    {
        $live = $this->inventoryService->getLiveAvailableStock($variantId);

        if ($live <= 0) {
            throw ShopException::unprocessable('Sorry, this item is out of stock.');
        }
        if ($quantity > $live) {
            throw ShopException::unprocessable("Only {$live} left in stock.");
        }
    }
}
