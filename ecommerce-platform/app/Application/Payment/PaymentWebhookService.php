<?php

namespace App\Application\Payment;

use App\Application\Inventory\InventoryService;
use App\Application\Order\OrderStateMachine;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Shared\Exceptions\ShopException;
use App\Infrastructure\Messaging\RabbitMqPublisher;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Server-to-server webhook processor for Stripe, bKash, and SSLCommerz.
 * Treats webhooks as the source of truth for payment state and executes Saga rollback
 * (restoring multi-warehouse stock) on failure.
 */
class PaymentWebhookService
{
    public function __construct(
        private readonly OrderStateMachine $stateMachine,
        private readonly InventoryService $inventoryService,
        private readonly RabbitMqPublisher $publisher,
    ) {}

    public function verifySignature(string $provider, string $rawPayload, ?string $signature): bool
    {
        $secret = (string) config("ecommerce.payments.webhook_secrets.{$provider}", '');
        if ($secret === '' || ! $signature) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawPayload, $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handle(string $provider, array $payload): array
    {
        $orderNumber = (string) ($payload['order_number'] ?? '');
        $providerRef = (string) ($payload['provider_reference'] ?? '');
        $eventStatus = strtoupper((string) ($payload['status'] ?? ''));

        $payment = Payment::query()
            ->when($providerRef !== '', fn ($q) => $q->where('provider_reference', $providerRef))
            ->when($providerRef === '' && $orderNumber !== '', fn ($q) => $q->whereHas('order', fn ($oq) => $oq->where('order_number', $orderNumber)))
            ->first();

        if (! $payment) {
            throw new ShopException('Matching payment record not found.', 404);
        }

        $successEvents = ['SUCCEEDED', 'PAID', 'CAPTURED', 'COMPLETED'];
        $failureEvents = ['FAILED', 'CANCELLED', 'DECLINED'];

        return DB::transaction(function () use ($payment, $eventStatus, $payload, $providerRef, $successEvents, $failureEvents) {
            // Lock the order, then re-read the payment under that lock, so two
            // webhooks for one payment are applied one after the other.
            $order = Order::with(['items', 'shipments.items.orderItem'])->lockForUpdate()->findOrFail($payment->order_id);
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);

            // Providers retry and deliver out of order. Once money is captured, a
            // repeat success is a no-op, and a late failure must not undo the capture.
            if ($payment->status === 'CAPTURED' && in_array($eventStatus, [...$successEvents, ...$failureEvents], true)) {
                return [
                    'status' => in_array($eventStatus, $successEvents, true) ? 'already_processed' : 'ignored_after_capture',
                    'order_number' => $order->order_number,
                    'order_status' => $order->status,
                ];
            }

            // Money arrived after the order had already failed and its stock was
            // released. Do not quietly mark it paid: someone must refund it or
            // re-open the order by hand.
            if ($payment->status === 'FAILED'
                && $order->status !== OrderStatus::PENDING->value
                && in_array($eventStatus, $successEvents, true)) {
                Log::warning('Payment succeeded after its order failed: refund or re-open it by hand', [
                    'order_number' => $order->order_number,
                    'payment_id' => $payment->id,
                ]);
                $payment->update(['provider_payload' => $payload]);

                return ['status' => 'needs_review', 'order_number' => $order->order_number, 'order_status' => $order->status];
            }

            if (in_array($eventStatus, $successEvents, true)) {
                $payment->update([
                    'status' => 'CAPTURED',
                    'provider_reference' => $providerRef ?: $payment->provider_reference,
                    'provider_payload' => $payload,
                    'paid_at' => now(),
                ]);

                if ($order->status === OrderStatus::PENDING->value) {
                    $this->stateMachine->transition($order, OrderStatus::CONFIRMED, null, 'Payment webhook verified');

                    $this->publisher->publish('order.placed', $this->buildOrderPlacedPayload($order));
                }

                return ['status' => 'confirmed', 'order_number' => $order->order_number, 'order_status' => $order->status];
            }

            if (in_array($eventStatus, $failureEvents, true)) {
                $payment->update([
                    'status' => 'FAILED',
                    'provider_payload' => $payload,
                ]);

                if ($order->status === OrderStatus::PENDING->value) {
                    // Saga compensation: restore deducted warehouse stock
                    $allocations = [];
                    foreach ($order->shipments as $shipment) {
                        foreach ($shipment->items as $shipItem) {
                            $allocations[$shipment->warehouse_id][] = [
                                'product_variant_id' => $shipItem->orderItem->product_variant_id,
                                'quantity' => $shipItem->quantity,
                            ];
                        }
                    }
                    $this->inventoryService->restoreAllocations($allocations);

                    $this->stateMachine->transition($order, OrderStatus::FAILED, null, 'Payment webhook reported failure; stock restored');

                    $this->publisher->publish('payment.failed', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'user_id' => $order->user_id,
                        'reason' => $payload['reason'] ?? 'Gateway declined payment',
                    ]);
                }

                return ['status' => 'failed_and_rolled_back', 'order_number' => $order->order_number, 'order_status' => $order->status];
            }

            return ['status' => 'ignored', 'order_status' => $order->status];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function buildOrderPlacedPayload(Order $order): array
    {
        $order->loadMissing(['items', 'shipments.items', 'shipments.warehouse', 'user']);

        // Category and brand live in the MongoDB catalogue. If it cannot be
        // read, the sale still loads; only those two columns stay empty.
        $products = collect();
        try {
            $products = Product::query()
                ->with('category')
                ->whereIn('id', $order->items->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all())
                ->get()
                ->keyBy('id');
        } catch (\Throwable $e) {
            Log::warning('Catalogue unavailable while building order.placed', ['error' => $e->getMessage()]);
        }

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'user_id' => $order->user_id,
            'email_hash' => hash('sha256', strtolower($order->user?->email ?? '')),
            'customer_cohort' => $order->user?->created_at?->format('Y-m') ?? now()->format('Y-m'),
            'status' => $order->status,
            'payment_method' => $order->payment_method,
            'subtotal' => (float) $order->subtotal,
            'discount_total' => (float) $order->discount_total,
            'tax_total' => (float) $order->tax_total,
            'shipping_total' => (float) $order->shipping_total,
            'grand_total' => (float) $order->grand_total,
            'occurred_at' => ($order->confirmed_at ?? $order->created_at ?? now())->toIso8601String(),
            'items' => $order->items->map(function ($item) use ($order, $products) {
                $shipment = $order->shipments
                    ->first(fn ($s) => $s->items->contains('order_item_id', $item->id));
                $warehouseId = $shipment?->warehouse_id;
                $product = $products->get((int) $item->product_id);

                return [
                    'order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'sku' => $item->sku,
                    'product_name' => $item->product_name,
                    'category_name' => $product?->category?->name,
                'brand' => $product?->brand,
                'warehouse_id' => $warehouseId,
                'warehouse' => $shipment?->warehouse ? [
                    'code' => $shipment->warehouse->code,
                    'name' => $shipment->warehouse->name,
                    'city' => $shipment->warehouse->city,
                ] : null,
                    'quantity' => $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'gross_amount' => (float) $item->line_subtotal,
                    'discount_amount' => (float) $item->allocated_discount,
                    'tax_amount' => (float) $item->tax_amount,
                    'net_revenue' => max(0, (float) $item->line_subtotal - (float) $item->allocated_discount),
                ];
            })->values()->all(),
        ];
    }
}
