<?php

namespace App\Application\Analytics;

use App\Application\Cart\PricingService;
use App\Application\Payment\PaymentWebhookService;
use App\Models\Cart;
use App\Models\FactSale;
use App\Models\Order;
use App\Models\PaymentRefund;
use App\Models\Warehouse;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Rebuilds analytics_dw from core_db: warehouses, every order that was ever
 * confirmed (with its current status and refunds) and the cart funnel.
 * Safe to run again: every load is an upsert or skips what is already there.
 */
class AnalyticsBackfillService
{
    public function __construct(
        private readonly AnalyticsEtlService $etl,
        private readonly PaymentWebhookService $webhookService,
        private readonly PricingService $pricingService,
    ) {}

    /**
     * @return array{warehouses: int, orders: int, carts: int}
     */
    public function run(?CarbonInterface $since = null): array
    {
        return [
            'warehouses' => $this->warehouses(),
            'orders' => $this->orders($since),
            'carts' => $this->carts($since),
        ];
    }

    public function warehouses(): int
    {
        $count = 0;
        foreach (Warehouse::query()->orderBy('id')->get() as $warehouse) {
            $this->etl->syncWarehouseDimension($warehouse->id, (string) $warehouse->code, (string) $warehouse->name, (string) $warehouse->city);
            $count++;
        }

        return $count;
    }

    public function orders(?CarbonInterface $since = null): int
    {
        $count = 0;

        Order::query()
            ->whereNotNull('confirmed_at')
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->with(['items', 'shipments.items', 'shipments.warehouse', 'user'])
            ->chunkById(200, function ($orders) use (&$count) {
                foreach ($orders as $order) {
                    $this->etl->loadOrderPlaced($this->webhookService->buildOrderPlacedPayload($order));
                    $this->loadRefunds($order);
                    $count++;
                }
            });

        return $count;
    }

    public function carts(?CarbonInterface $since = null): int
    {
        $count = 0;

        Cart::query()
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->with('items')
            ->chunkById(200, function ($carts) use (&$count) {
                foreach ($carts as $cart) {
                    $createdAt = Carbon::parse($cart->created_at ?? now());
                    $this->etl->recordCartEvent($cart->id, $cart->user_id, 'created', 0, 0, $createdAt);

                    if (in_array($cart->status, ['converted', 'abandoned'], true)) {
                        $itemCount = (int) $cart->items->sum('quantity');
                        $this->etl->recordCartEvent(
                            $cart->id,
                            $cart->user_id,
                            $cart->status,
                            $itemCount,
                            $itemCount > 0 ? $this->cartValue($cart) : 0.0,
                            Carbon::parse($cart->updated_at ?? $createdAt),
                        );
                    }
                    $count++;
                }
            });

        return $count;
    }

    /** Sets refunds to the totals in core_db, so running twice does not double them. */
    private function loadRefunds(Order $order): void
    {
        $refunds = PaymentRefund::query()
            ->where('order_id', $order->id)
            ->where('status', 'COMPLETED')
            ->selectRaw('order_item_id, SUM(refund_amount) as total')
            ->groupBy('order_item_id')
            ->pluck('total', 'order_item_id');

        foreach ($refunds as $orderItemId => $total) {
            FactSale::where('order_item_id', (int) $orderItemId)->update(['refund_amount' => (float) $total]);
        }
    }

    private function cartValue(Cart $cart): float
    {
        try {
            return (float) $this->pricingService->calculate($cart->items, $cart->coupon_code, $cart->user_id)['subtotal'];
        } catch (Throwable) {
            return 0.0;
        }
    }
}
