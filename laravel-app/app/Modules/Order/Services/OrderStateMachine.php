<?php

namespace App\Modules\Order\Services;

use App\Modules\Notification\Services\RabbitMqPublisher;
use App\Modules\Order\Enums\OrderStatus;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderStatusHistory;
use RuntimeException;

class OrderStateMachine
{
    public function __construct(
        private readonly RabbitMqPublisher $publisher,
    ) {}

    public function transition(Order $order, OrderStatus $target, ?int $actorUserId = null, ?string $reason = null): Order
    {
        $current = OrderStatus::from($order->status);

        if ($current === $target) {
            return $order;
        }

        if (! $current->canTransitionTo($target)) {
            throw new RuntimeException(
                "Invalid order state transition from {$current->value} to {$target->value}.",
                422
            );
        }

        $updates = ['status' => $target->value];
        if ($target === OrderStatus::CONFIRMED && ! $order->confirmed_at) {
            $updates['confirmed_at'] = now();
        }
        if ($target === OrderStatus::CANCELLED && ! $order->cancelled_at) {
            $updates['cancelled_at'] = now();
        }

        $order->update($updates);

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'from_status' => $current->value,
            'to_status' => $target->value,
            'changed_by_user_id' => $actorUserId,
            'reason' => $reason,
            'created_at' => now(),
        ]);

        // Synchronize shipment statuses when order progresses
        if (in_array($target, [OrderStatus::PACKED, OrderStatus::SHIPPED, OrderStatus::DELIVERED, OrderStatus::CANCELLED], true)) {
            $shipmentUpdates = ['status' => $target->value];
            if ($target === OrderStatus::SHIPPED) {
                $shipmentUpdates['shipped_at'] = now();
            }
            if ($target === OrderStatus::DELIVERED) {
                $shipmentUpdates['delivered_at'] = now();
            }
            $order->shipments()->update($shipmentUpdates);
        }

        $this->publisher->publish('order.status_changed', [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'user_id' => $order->user_id,
            'from_status' => $current->value,
            'to_status' => $target->value,
            'grand_total' => (float) $order->grand_total,
            'refunded_total' => (float) $order->refunded_total,
            'reason' => $reason,
        ]);

        return $order->refresh();
    }
}
