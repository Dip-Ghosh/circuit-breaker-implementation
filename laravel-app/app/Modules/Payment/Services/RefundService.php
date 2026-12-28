<?php

namespace App\Modules\Payment\Services;

use App\Modules\Notification\Services\RabbitMqPublisher;
use App\Modules\Order\Enums\OrderStatus;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use App\Modules\Order\Services\OrderStateMachine;
use App\Modules\Payment\Models\Payment;
use App\Modules\Payment\Models\PaymentRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Partial refund calculator that proportionally deducts allocated coupon discounts
 * so customers are never over-refunded on discounted multi-item orders.
 */
class RefundService
{
    public function __construct(
        private readonly OrderStateMachine $stateMachine,
        private readonly RabbitMqPublisher $publisher,
    ) {}

    public function refundOrderItem(Order $order, OrderItem $item, int $quantity, ?int $actorUserId = null, ?string $reason = null): PaymentRefund
    {
        if ($item->order_id !== $order->id) {
            throw new RuntimeException('Order item does not belong to this order.', 422);
        }

        $refundableQty = $item->quantity - $item->refunded_quantity;
        if ($quantity <= 0 || $quantity > $refundableQty) {
            throw new RuntimeException("Refund quantity must be between 1 and {$refundableQty}.", 422);
        }

        return DB::transaction(function () use ($order, $item, $quantity, $actorUserId, $reason) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $item = OrderItem::lockForUpdate()->findOrFail($item->id);
            $payment = Payment::where('order_id', $order->id)->whereIn('status', ['CAPTURED', 'PARTIALLY_REFUNDED'])->first();

            if (! $payment) {
                throw new RuntimeException('No captured payment found for refund.', 422);
            }

            $ratio = $quantity / max(1, $item->quantity);
            $grossAmount = round((float) $item->line_subtotal * $ratio, 2);
            $couponAdjustment = round((float) $item->allocated_discount * $ratio, 2);
            $taxRefund = round((float) $item->tax_amount * $ratio, 2);
            $refundAmount = round(max(0, ($grossAmount - $couponAdjustment) + $taxRefund), 2);

            $refund = PaymentRefund::create([
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'order_item_id' => $item->id,
                'quantity' => $quantity,
                'gross_amount' => $grossAmount,
                'coupon_adjustment' => $couponAdjustment,
                'refund_amount' => $refundAmount,
                'reason' => $reason,
                'status' => 'COMPLETED',
                'provider_refund_id' => 're_'.Str::random(16),
            ]);

            $item->increment('refunded_quantity', $quantity);
            $newRefundedTotal = round((float) $order->refunded_total + $refundAmount, 2);
            $order->update(['refunded_total' => $newRefundedTotal]);

            $allItemsRefunded = $order->items()->get()->every(fn ($oi) => $oi->refunded_quantity >= $oi->quantity);
            $payment->update(['status' => $allItemsRefunded ? 'REFUNDED' : 'PARTIALLY_REFUNDED']);

            $targetStatus = $allItemsRefunded ? OrderStatus::REFUNDED : OrderStatus::PARTIALLY_REFUNDED;
            $this->stateMachine->transition($order, $targetStatus, $actorUserId, $reason ?? 'Partial refund issued');

            $this->publisher->publish('payment.refunded', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'order_item_id' => $item->id,
                'quantity' => $quantity,
                'refund_amount' => $refundAmount,
            ]);

            return $refund;
        });
    }
}
