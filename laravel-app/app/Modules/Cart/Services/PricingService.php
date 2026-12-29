<?php

namespace App\Modules\Cart\Services;

use App\Modules\Cart\Models\Coupon;
use App\Modules\Cart\Models\CouponUsage;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Order\Models\Order;
use Illuminate\Support\Collection;

/**
 * Dynamic server-side pricing engine (Zero Client Trust).
 * Computes subtotals, single non-stacking coupon discounts, proportional per-line
 * discount allocations (for accurate partial refunds), tax, and shipping dynamically.
 */
class PricingService
{
    /**
     * @param  Collection<int, object>  $cartItems  Items with product_variant_id & quantity
     * @return array<string, mixed>
     */
    public function calculate(Collection $cartItems, ?string $couponCode = null, ?int $userId = null): array
    {
        if ($cartItems->isEmpty()) {
            return [
                'currency' => config('ecommerce.pricing.currency', 'BDT'),
                'items' => [],
                'subtotal' => 0.0,
                'discount_total' => 0.0,
                'tax_total' => 0.0,
                'shipping_total' => 0.0,
                'grand_total' => 0.0,
                'coupon' => null,
                'coupon_error' => null,
            ];
        }

        $variantIds = $cartItems->pluck('product_variant_id')->unique()->all();

        $variants = ProductVariant::with('product:id,name,slug,thumbnail_url,status,metadata')
            ->whereIn('id', $variantIds)
            ->get()
            ->keyBy('id');

        // Live stock and running flash prices (inside their start/end window).
        $stock = InventoryItem::stockSummary($variantIds);

        $lines = [];
        $subtotal = 0.0;

        foreach ($cartItems as $item) {
            $variant = $variants->get($item->product_variant_id);
            if (! $variant || ! $variant->is_active || $variant->product?->status !== 'active') {
                continue;
            }

            $qty = (int) $item->quantity;
            $basePrice = (float) $variant->price;
            $flashPrice = $stock[$variant->id]['flash_price'] ?? null;
            $isFlash = $flashPrice !== null && $flashPrice < $basePrice;
            $unitPrice = $isFlash ? $flashPrice : $basePrice;
            $compareAt = max($basePrice, (float) ($variant->compare_at_price ?? 0));

            $lineSubtotal = round($unitPrice * $qty, 2);
            $subtotal += $lineSubtotal;

            $lines[] = [
                'product_id' => $variant->product_id,
                'product_variant_id' => $variant->id,
                'product_name' => $variant->product->name,
                'product_slug' => $variant->product->slug,
                'thumbnail_url' => $variant->product->thumbnail_url,
                'icon' => $variant->product->metadata['icon'] ?? null,
                'sku' => $variant->sku,
                'title' => $variant->title,
                'attributes' => $variant->attributes ?? [],
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'compare_at_price' => $compareAt > $unitPrice ? $compareAt : null,
                'is_flash_sale' => $isFlash,
                'available_stock' => (int) ($stock[$variant->id]['available'] ?? 0),
                'line_subtotal' => $lineSubtotal,
                'allocated_discount' => 0.0,
                'tax_amount' => 0.0,
                'line_total' => $lineSubtotal,
            ];
        }

        $subtotal = round($subtotal, 2);
        $discountTotal = 0.0;
        $appliedCoupon = null;
        $couponError = null;

        if ($couponCode !== null && trim($couponCode) !== '') {
            $validation = $this->validateCoupon(strtoupper(trim($couponCode)), $subtotal, $userId);
            if ($validation['valid']) {
                $discountTotal = $validation['discount'];
                $appliedCoupon = [
                    'id' => $validation['coupon']->id,
                    'code' => $validation['coupon']->code,
                    'discount_type' => $validation['coupon']->discount_type,
                    'discount_value' => (float) $validation['coupon']->discount_value,
                    'discount_applied' => $discountTotal,
                ];
            } else {
                $couponError = $validation['error'];
            }
        }

        // Distribute coupon discount proportionally across line items (handles rounding remainder cleanly)
        $taxRate = (float) config('ecommerce.pricing.tax_rate', 0.05);
        $taxTotal = 0.0;
        $remainingDiscount = $discountTotal;

        foreach ($lines as $idx => &$line) {
            if ($discountTotal > 0 && $subtotal > 0) {
                $isLast = $idx === count($lines) - 1;
                $alloc = $isLast
                    ? round($remainingDiscount, 2)
                    : round($discountTotal * ($line['line_subtotal'] / $subtotal), 2);
                $alloc = min($alloc, $line['line_subtotal']);
                $line['allocated_discount'] = $alloc;
                $remainingDiscount -= $alloc;
            }

            $taxable = max(0, $line['line_subtotal'] - $line['allocated_discount']);
            $lineTax = round($taxable * $taxRate, 2);
            $line['tax_amount'] = $lineTax;
            $line['line_total'] = round($taxable + $lineTax, 2);
            $taxTotal += $lineTax;
        }
        unset($line);

        $taxTotal = round($taxTotal, 2);
        $taxableSubtotal = max(0, $subtotal - $discountTotal);
        $freeThreshold = (float) config('ecommerce.pricing.free_shipping_threshold', 2000.00);
        $shippingTotal = ($subtotal <= 0 || $taxableSubtotal >= $freeThreshold)
            ? 0.0
            : (float) config('ecommerce.pricing.flat_shipping_fee', 80.00);

        $grandTotal = round($taxableSubtotal + $taxTotal + $shippingTotal, 2);

        return [
            'currency' => config('ecommerce.pricing.currency', 'BDT'),
            'items' => $lines,
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'tax_total' => $taxTotal,
            'shipping_total' => $shippingTotal,
            'grand_total' => $grandTotal,
            'coupon' => $appliedCoupon,
            'coupon_error' => $couponError,
        ];
    }

    /**
     * @return array{valid: bool, discount: float, coupon: ?Coupon, error: ?string}
     */
    public function validateCoupon(string $code, float $subtotal, ?int $userId = null): array
    {
        $coupon = Coupon::where('code', $code)->first();

        if (! $coupon || ! $coupon->is_active) {
            return ['valid' => false, 'discount' => 0.0, 'coupon' => null, 'error' => 'Coupon code is invalid or inactive.'];
        }

        $now = now();
        if ($coupon->starts_at && $now->lt($coupon->starts_at)) {
            return ['valid' => false, 'discount' => 0.0, 'coupon' => null, 'error' => 'Coupon is not active yet.'];
        }
        if ($coupon->ends_at && $now->gt($coupon->ends_at)) {
            return ['valid' => false, 'discount' => 0.0, 'coupon' => null, 'error' => 'Coupon has expired.'];
        }
        if ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit) {
            return ['valid' => false, 'discount' => 0.0, 'coupon' => null, 'error' => 'Coupon usage limit reached.'];
        }
        if ($subtotal < (float) $coupon->min_order_amount) {
            return [
                'valid' => false,
                'discount' => 0.0,
                'coupon' => null,
                'error' => "Minimum order amount of {$coupon->min_order_amount} is required.",
            ];
        }

        if ($userId !== null) {
            $userUsages = CouponUsage::where('coupon_id', $coupon->id)->where('user_id', $userId)->count();
            if ($userUsages >= $coupon->per_user_limit) {
                return ['valid' => false, 'discount' => 0.0, 'coupon' => null, 'error' => 'You have already used this coupon.'];
            }

            if ($coupon->first_order_only) {
                $hasOrders = Order::where('user_id', $userId)->whereNotIn('status', ['CANCELLED', 'FAILED'])->exists();
                if ($hasOrders) {
                    return ['valid' => false, 'discount' => 0.0, 'coupon' => null, 'error' => 'This coupon is valid for first-time orders only.'];
                }
            }
        }

        $discount = $coupon->discount_type === 'percent'
            ? $subtotal * ((float) $coupon->discount_value / 100.0)
            : (float) $coupon->discount_value;

        if ($coupon->max_discount_amount !== null) {
            $discount = min($discount, (float) $coupon->max_discount_amount);
        }

        $discount = round(min($discount, $subtotal), 2);

        return ['valid' => true, 'discount' => $discount, 'coupon' => $coupon, 'error' => null];
    }
}
