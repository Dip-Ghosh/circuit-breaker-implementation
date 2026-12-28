<?php

namespace App\Console\Commands;

use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Order\Enums\OrderStatus;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Services\OrderStateMachine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcilePendingPaymentsCommand extends Command
{
    protected $signature = 'ecommerce:reconcile-payments {--minutes= : Override staleness window in minutes}';

    protected $description = 'Reconcile stuck PENDING orders older than 15 minutes and restore allocated warehouse stock.';

    public function handle(OrderStateMachine $stateMachine, InventoryService $inventoryService): int
    {
        $minutes = (int) ($this->option('minutes') ?: config('ecommerce.payments.reconcile_after_minutes', 15));
        $cutoff = now()->subMinutes($minutes);

        $stuckOrders = Order::with(['shipments.items.orderItem', 'payments'])
            ->where('status', OrderStatus::PENDING->value)
            ->where('created_at', '<=', $cutoff)
            ->get();

        $reconciled = 0;

        foreach ($stuckOrders as $order) {
            DB::transaction(function () use ($order, $stateMachine, $inventoryService, &$reconciled) {
                $allocations = [];
                foreach ($order->shipments as $shipment) {
                    foreach ($shipment->items as $shipItem) {
                        if ($shipItem->orderItem) {
                            $allocations[$shipment->warehouse_id][] = [
                                'product_variant_id' => $shipItem->orderItem->product_variant_id,
                                'quantity' => $shipItem->quantity,
                            ];
                        }
                    }
                }

                if (! empty($allocations)) {
                    $inventoryService->restoreAllocations($allocations);
                }

                $order->payments()->where('status', 'PENDING')->update(['status' => 'FAILED']);
                $stateMachine->transition($order, OrderStatus::CANCELLED, null, 'Auto-cancelled by payment reconciliation job');
                $reconciled++;
            });
        }

        $this->info("Reconciled {$reconciled} stuck PENDING order(s).");

        return self::SUCCESS;
    }
}
