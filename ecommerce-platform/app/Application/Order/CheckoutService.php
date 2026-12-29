<?php

namespace App\Application\Order;

use App\Application\Cart\PricingService;
use App\Application\Inventory\InventoryService;
use App\Application\Payment\PaymentService;
use App\Application\Payment\PaymentWebhookService;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Payment\Services\CodRiskScorer;
use App\Domain\Shared\Exceptions\ShopException;
use App\Infrastructure\Messaging\RabbitMqPublisher;
use App\Infrastructure\Observability\PrometheusMetricsService;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * High-concurrency, idempotent Checkout orchestrator:
 * - Requires `Idempotency-Key` header (prevents double charging on client retries).
 * - Zero Client Trust: ignores client-sent totals, recalculates via PricingService & catalog_db.
 * - Multi-warehouse stock allocation with SELECT ... FOR UPDATE & optimistic version checks.
 * - Atomic coupon redemption with single-use / first-order enforcement.
 * - COD fraud risk scoring.
 * - Saga rollback compensation if any downstream step fails after stock deduction.
 * - Publishes `order.placed` to RabbitMQ after commit for async notifications + Analytics ETL.
 * - A failed or abandoned attempt frees its Idempotency-Key for a retry.
 */
class CheckoutService
{
    public function __construct(
        private readonly PricingService $pricingService,
        private readonly InventoryService $inventoryService,
        private readonly CodRiskScorer $codRiskScorer,
        private readonly PaymentWebhookService $webhookService,
        private readonly PaymentService $paymentService,
        private readonly RabbitMqPublisher $publisher,
        private readonly PrometheusMetricsService $metrics,
    ) {}

    /**
     * @param  array{payment_method: string, shipping_address: array<string, mixed>, coupon_code?: string|null, notes?: string|null}  $input
     * @return array{http_code: int, body: array<string, mixed>, replayed: bool}
     */
    public function checkout(User $user, string $idempotencyKey, array $input): array
    {
        $requestHash = hash('sha256', json_encode([
            'user_id' => $user->id,
            'payment_method' => $input['payment_method'],
            'shipping_address' => $input['shipping_address'],
            'coupon_code' => $input['coupon_code'] ?? null,
        ]));

        $idemRecord = $this->claimIdempotencyKey($user, $idempotencyKey, $requestHash);
        if ($idemRecord instanceof IdempotencyKey && $idemRecord->status === 'completed') {
            return [
                'http_code' => $idemRecord->response_code ?? 200,
                'body' => $idemRecord->response_body,
                'replayed' => true,
            ];
        }

        $allocations = [];
        $placedOrder = null;
        $convertedCart = null;

        try {
            $responseBody = DB::transaction(function () use ($user, $idempotencyKey, $input, &$allocations, &$placedOrder, &$convertedCart) {
                $cart = Cart::with('items')
                    ->where('user_id', $user->id)
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->first();

                if (! $cart || $cart->items->isEmpty()) {
                    throw new ShopException('Your shopping cart is empty.', 422);
                }

                $couponCode = $input['coupon_code'] ?? $cart->coupon_code;
                $pricing = $this->pricingService->calculate($cart->items, $couponCode, $user->id);

                if (empty($pricing['items'])) {
                    throw new ShopException('No purchasable items remain in your cart.', 422);
                }

                if ($couponCode && $pricing['coupon_error']) {
                    throw new ShopException($pricing['coupon_error'], 422);
                }

                // COD Fraud / Risk Check
                $codRiskScore = 0;
                if ($input['payment_method'] === 'cod') {
                    $risk = $this->codRiskScorer->evaluate($user, (float) $pricing['grand_total'], $input['shipping_address']);
                    $codRiskScore = $risk['score'];
                    if (! $risk['allowed']) {
                        throw new ShopException(
                            'Cash on Delivery is unavailable for this order (risk check failed: '.implode(' ', $risk['flags']).'). Please pay online.',
                            422
                        );
                    }
                }

                // Multi-warehouse allocation & deduction with FOR UPDATE + optimistic version lock
                $allocations = $this->inventoryService->allocateAndDeductMultiWarehouse($pricing['items']);

                $initialStatus = $input['payment_method'] === 'cod'
                    ? OrderStatus::CONFIRMED->value
                    : OrderStatus::PENDING->value;

                $order = Order::create([
                    'order_number' => 'ORD-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                    'user_id' => $user->id,
                    'status' => $initialStatus,
                    'currency' => $pricing['currency'],
                    'subtotal' => $pricing['subtotal'],
                    'discount_total' => $pricing['discount_total'],
                    'tax_total' => $pricing['tax_total'],
                    'shipping_total' => $pricing['shipping_total'],
                    'grand_total' => $pricing['grand_total'],
                    'coupon_code' => $pricing['coupon']['code'] ?? null,
                    'payment_method' => $input['payment_method'],
                    'cod_risk_score' => $codRiskScore,
                    'shipping_address' => $input['shipping_address'],
                    'notes' => $input['notes'] ?? null,
                    'idempotency_key' => $idempotencyKey,
                    'confirmed_at' => $initialStatus === OrderStatus::CONFIRMED->value ? now() : null,
                ]);

                $orderItemsByVariant = [];
                foreach ($pricing['items'] as $line) {
                    $orderItem = OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $line['product_id'],
                        'product_variant_id' => $line['product_variant_id'],
                        'sku' => $line['sku'],
                        'product_name' => $line['product_name'],
                        'variant_attributes' => $line['attributes'],
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'line_subtotal' => $line['line_subtotal'],
                        'allocated_discount' => $line['allocated_discount'],
                        'tax_amount' => $line['tax_amount'],
                        'line_total' => $line['line_total'],
                    ]);
                    $orderItemsByVariant[$line['product_variant_id']] = $orderItem;
                }

                // Split single order into multiple shipments across warehouses (e.g., Dhaka + Chattogram)
                foreach ($allocations as $warehouseId => $warehouseItems) {
                    $shipment = Shipment::create([
                        'order_id' => $order->id,
                        'warehouse_id' => $warehouseId,
                        'shipment_number' => 'SHP-'.$order->order_number.'-W'.$warehouseId,
                        'status' => $initialStatus,
                    ]);

                    foreach ($warehouseItems as $whItem) {
                        ShipmentItem::create([
                            'shipment_id' => $shipment->id,
                            'order_item_id' => $orderItemsByVariant[$whItem['product_variant_id']]->id,
                            'quantity' => $whItem['quantity'],
                        ]);
                    }
                }

                // Atomic coupon usage enforcement
                if (! empty($pricing['coupon'])) {
                    $coupon = Coupon::lockForUpdate()->find($pricing['coupon']['id']);
                    if (! $coupon || ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit)) {
                        throw new ShopException('Coupon usage limit was just reached.', 422);
                    }
                    $coupon->increment('used_count');
                    CouponUsage::create([
                        'coupon_id' => $coupon->id,
                        'user_id' => $user->id,
                        'order_id' => $order->id,
                        'discount_applied' => $pricing['discount_total'],
                        'used_at' => now(),
                    ]);
                }

                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'from_status' => null,
                    'to_status' => $initialStatus,
                    'changed_by_user_id' => $user->id,
                    'reason' => $input['payment_method'] === 'cod' ? 'Order confirmed (COD)' : 'Awaiting payment confirmation',
                    'created_at' => now(),
                ]);

                $payment = Payment::create([
                    'order_id' => $order->id,
                    'provider' => $input['payment_method'],
                    'provider_reference' => strtoupper($input['payment_method']).'-'.strtoupper(Str::random(12)),
                    'status' => $input['payment_method'] === 'cod' ? 'AUTHORIZED' : 'PENDING',
                    'amount' => $pricing['grand_total'],
                    'currency' => $pricing['currency'],
                    'idempotency_key' => $idempotencyKey,
                ]);

                $cart->update(['status' => 'converted']);
                $convertedCart = [
                    'cart_id' => $cart->id,
                    'customer_id' => $user->id,
                    'item_count' => (int) collect($pricing['items'])->sum('quantity'),
                    'estimated_value' => (float) $pricing['subtotal'],
                    'occurred_at' => now()->toIso8601String(),
                ];

                $order->load(['items', 'shipments.warehouse:id,code,name,city', 'shipments.items', 'payments']);

                $placedOrder = $order;

                $this->metrics->incrementOrderPlaced($input['payment_method']);

                return [
                    'message' => 'Order placed successfully.',
                    'order' => $order->toArray(),
                    'payment' => [
                        'id' => $payment->id,
                        'provider' => $payment->provider,
                        'provider_reference' => $payment->provider_reference,
                        'status' => $payment->status,
                        'amount' => (float) $payment->amount,
                        // Online orders: send the shopper here to pay.
                        'redirect_url' => $this->paymentService->redirectUrlFor($order, $payment),
                    ],
                ];
            });

            $idemRecord->update([
                'status' => 'completed',
                'response_code' => 201,
                'response_body' => $responseBody,
            ]);

            // Publish only once the order is durable, so consumers never see an order that was rolled back.
            if ($placedOrder?->status === OrderStatus::CONFIRMED->value) {
                $this->publisher->publish('order.placed', $this->webhookService->buildOrderPlacedPayload($placedOrder));
            }
            if ($convertedCart !== null) {
                $this->publisher->publish('cart.converted', $convertedCart);
            }

            return ['http_code' => 201, 'body' => $responseBody, 'replayed' => false];
        } catch (Throwable $e) {
            // A failed attempt changed nothing, so the shopper may retry with the same key.
            $idemRecord->update(['status' => 'failed']);

            throw $e;
        }
    }

    /**
     * Claims the key for this attempt. Returns the completed record for a replay,
     * or the record now marked "processing" for a fresh or retryable attempt.
     */
    private function claimIdempotencyKey(User $user, string $key, string $requestHash): IdempotencyKey
    {
        return DB::transaction(function () use ($user, $key, $requestHash) {
            $record = IdempotencyKey::where('key', $key)->where('scope', 'checkout')->lockForUpdate()->first();

            if (! $record) {
                try {
                    return DB::transaction(fn () => IdempotencyKey::create([
                        'key' => $key,
                        'user_id' => $user->id,
                        'scope' => 'checkout',
                        'request_hash' => $requestHash,
                        'status' => 'processing',
                        'expires_at' => now()->addHours(24),
                    ]));
                } catch (UniqueConstraintViolationException) {
                    // Another request claimed the key between our read and insert.
                    throw new ShopException('Checkout request with this Idempotency-Key is already processing.', 409);
                }
            }

            if ((int) $record->user_id !== (int) $user->id || $record->request_hash !== $requestHash) {
                throw new ShopException('Idempotency-Key reused with different request payload.', 422);
            }

            if ($record->status === 'completed' && is_array($record->response_body)) {
                return $record;
            }

            $staleAfter = (int) config('ecommerce.checkout.processing_timeout_seconds', 120);
            $isStale = $record->status === 'processing' && $record->updated_at?->lt(now()->subSeconds($staleAfter));

            if ($record->status === 'processing' && ! $isStale) {
                throw new ShopException('Checkout request with this Idempotency-Key is already processing.', 409);
            }

            // failed, or a processing attempt that died: take the key over for this retry.
            $record->forceFill(['status' => 'processing', 'response_code' => null, 'response_body' => null])->save();
            $record->touch();

            return $record;
        });
    }
}
