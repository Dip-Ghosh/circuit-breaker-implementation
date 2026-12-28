<?php

namespace App\Console\Commands;

use App\Modules\Analytics\Services\AnalyticsEtlService;
use App\Modules\Cart\Models\Cart;
use App\Modules\Cart\Services\PricingService;
use Illuminate\Console\Command;

class MarkAbandonedCartsCommand extends Command
{
    protected $signature = 'ecommerce:mark-abandoned-carts';

    protected $description = 'Mark inactive carts as abandoned and record funnel events in analytics_dw.';

    public function handle(PricingService $pricingService, AnalyticsEtlService $etlService): int
    {
        $hours = (int) config('ecommerce.cart.abandoned_hours', 24);
        $cutoff = now()->subHours($hours);

        $carts = Cart::with('items')
            ->where('status', 'active')
            ->where('updated_at', '<=', $cutoff)
            ->get();

        $count = 0;

        foreach ($carts as $cart) {
            $itemCount = (int) $cart->items->sum('quantity');
            $estimatedValue = 0.0;

            if ($itemCount > 0) {
                try {
                    $pricing = $pricingService->calculate($cart->items, $cart->coupon_code, $cart->user_id);
                    $estimatedValue = (float) $pricing['subtotal'];
                } catch (\Throwable) {
                    $estimatedValue = 0.0;
                }
            }

            $cart->update(['status' => 'abandoned']);

            if ($itemCount > 0) {
                try {
                    $etlService->recordCartEvent($cart->id, $cart->user_id, 'abandoned', $itemCount, $estimatedValue);
                } catch (\Throwable) {
                    // Keep core_db cleanup running even if analytics_dw is offline
                }
            }

            $count++;
        }

        $this->info("Marked {$count} inactive cart(s) as abandoned.");

        return self::SUCCESS;
    }
}
