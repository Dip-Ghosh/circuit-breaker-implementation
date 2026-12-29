<?php

namespace App\Modules\Cart\Services;

use App\Modules\Cart\Models\Cart;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Observability\Services\PrometheusMetricsService;
use Illuminate\Support\Facades\DB;

/**
 * Handles seamless Guest-to-User Cart merging on Login / Registration:
 * 1. Only Guest Cart exists  -> attach user_id and clear session_token.
 * 2. Only User Cart exists   -> return User Cart.
 * 3. Both exist              -> merge inside a DB transaction, summing overlapping SKUs,
 *                               capping at live available stock, marking guest cart `merged`,
 *                               clearing cookie, and returning `merge_notices`.
 */
class CartMergeService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly PricingService $pricingService,
        private readonly PrometheusMetricsService $metrics,
    ) {}

    /**
     * @return array{cart: array<string, mixed>|null, merge_notices: array<int, string>, clear_guest_cookie: bool}
     */
    public function mergeGuestCartIntoUser(int $userId, ?string $sessionToken): array
    {
        $notices = [];

        if (! $sessionToken) {
            $userCart = Cart::with('items')
                ->where('user_id', $userId)
                ->where('status', 'active')
                ->first();

            return [
                'cart' => $userCart ? $this->serializeCart($userCart, $userId) : null,
                'merge_notices' => [],
                'clear_guest_cookie' => false,
            ];
        }

        return DB::transaction(function () use ($userId, $sessionToken, &$notices) {
            $guestCart = Cart::with('items')
                ->where('session_token', $sessionToken)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            $userCart = Cart::with('items')
                ->where('user_id', $userId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            // Case 2: Only User Cart exists (or neither)
            if (! $guestCart || $guestCart->items->isEmpty()) {
                if ($guestCart) {
                    $guestCart->update(['status' => 'merged', 'session_token' => null]);
                }

                return [
                    'cart' => $userCart ? $this->serializeCart($userCart, $userId) : null,
                    'merge_notices' => [],
                    'clear_guest_cookie' => (bool) $guestCart,
                ];
            }

            // Case 1: Only Guest Cart exists -> attach user_id and clear session_token
            if (! $userCart) {
                $guestCart->update([
                    'user_id' => $userId,
                    'session_token' => null,
                ]);
                $notices[] = 'Your guest shopping cart has been attached to your account.';
                $this->metrics->incrementCartMerge('attached');

                return [
                    'cart' => $this->serializeCart($guestCart->refresh()->load('items'), $userId),
                    'merge_notices' => $notices,
                    'clear_guest_cookie' => true,
                ];
            }

            // Case 3: Both Guest and User Cart exist -> merge & cap at live available stock
            $userItemsByVariant = $userCart->items->keyBy('product_variant_id');

            foreach ($guestCart->items as $guestItem) {
                $variantId = $guestItem->product_variant_id;
                $liveStock = $this->inventoryService->getLiveAvailableStock($variantId);
                $existing = $userItemsByVariant->get($variantId);
                $combinedQty = ($existing?->quantity ?? 0) + $guestItem->quantity;

                if ($liveStock <= 0) {
                    $notices[] = "Variant #{$variantId} is currently out of stock and was skipped during cart merge.";

                    continue;
                }

                $finalQty = min($combinedQty, $liveStock);
                if ($finalQty < $combinedQty) {
                    $notices[] = "Quantity for variant #{$variantId} was adjusted to {$finalQty} (maximum live stock available).";
                } elseif ($existing) {
                    $notices[] = "Merged quantities for variant #{$variantId} (now {$finalQty}).";
                }

                if ($existing) {
                    $existing->update(['quantity' => $finalQty]);
                } else {
                    CartItem::create([
                        'cart_id' => $userCart->id,
                        'product_variant_id' => $variantId,
                        'quantity' => $finalQty,
                        'added_at' => now(),
                    ]);
                }
            }

            // Preserve guest coupon only if user cart doesn't already have one (no stacking!)
            if (! $userCart->coupon_code && $guestCart->coupon_code) {
                $userCart->update(['coupon_code' => $guestCart->coupon_code]);
            } elseif ($userCart->coupon_code && $guestCart->coupon_code && $userCart->coupon_code !== $guestCart->coupon_code) {
                $notices[] = "Kept account coupon {$userCart->coupon_code}; coupons cannot be stacked.";
            }

            $guestCart->update([
                'status' => 'merged',
                'session_token' => null,
            ]);
            $this->metrics->incrementCartMerge('merged');

            $userCart->refresh()->load('items');

            return [
                'cart' => $this->serializeCart($userCart, $userId),
                'merge_notices' => $notices,
                'clear_guest_cookie' => true,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeCart(Cart $cart, ?int $userId = null): array
    {
        $cart->loadMissing('items');
        $pricing = $this->pricingService->calculate($cart->items, $cart->coupon_code, $userId ?? $cart->user_id);

        return [
            'id' => $cart->id,
            'status' => $cart->status,
            'coupon_code' => $pricing['coupon']['code'] ?? $cart->coupon_code,
            'item_count' => (int) collect($pricing['items'])->sum('quantity'),
            'free_shipping_threshold' => (float) config('ecommerce.pricing.free_shipping_threshold', 2000.00),
            'pricing' => $pricing,
        ];
    }

    /**
     * The same shape as serializeCart() for a shopper with no cart yet.
     *
     * @return array<string, mixed>
     */
    public function emptyCart(): array
    {
        return [
            'id' => null,
            'status' => 'active',
            'coupon_code' => null,
            'item_count' => 0,
            'free_shipping_threshold' => (float) config('ecommerce.pricing.free_shipping_threshold', 2000.00),
            'pricing' => $this->pricingService->calculate(collect()),
        ];
    }
}
