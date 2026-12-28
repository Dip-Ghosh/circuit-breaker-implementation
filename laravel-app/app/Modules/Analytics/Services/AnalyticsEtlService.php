<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Analytics\Models\DimCustomer;
use App\Modules\Analytics\Models\DimDate;
use App\Modules\Analytics\Models\DimProduct;
use App\Modules\Analytics\Models\DimWarehouse;
use App\Modules\Analytics\Models\FactCartEvent;
use App\Modules\Analytics\Models\FactSale;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Idempotent Star-Schema ETL Loader targeting `analytics_dw` (`analytics` connection).
 * Triggered asynchronously by the dedicated RabbitMQ `analytics-etl` worker.
 */
class AnalyticsEtlService
{
    /**
     * @param  array<string, mixed>  $eventPayload
     */
    public function handleEvent(string $routingKey, array $eventPayload): void
    {
        match ($routingKey) {
            'order.placed' => $this->loadOrderPlaced($eventPayload),
            'order.status_changed' => $this->updateOrderStatus($eventPayload),
            'payment.refunded' => $this->applyRefund($eventPayload),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function loadOrderPlaced(array $payload): void
    {
        $occurredAt = Carbon::parse($payload['occurred_at'] ?? now());
        $dateKey = (int) $occurredAt->format('Ymd');

        $this->ensureDateDimension($occurredAt);

        $customerId = (int) $payload['user_id'];
        $customer = DimCustomer::firstOrCreate(
            ['customer_id' => $customerId],
            [
                'email_hash' => (string) ($payload['email_hash'] ?? ''),
                'cohort_month' => (string) ($payload['customer_cohort'] ?? $occurredAt->format('Y-m')),
                'lifetime_orders' => 0,
                'lifetime_revenue' => 0,
            ]
        );

        $isNewOrderFact = ! FactSale::where('order_id', (int) $payload['order_id'])->exists();

        foreach (($payload['items'] ?? []) as $item) {
            DimProduct::updateOrCreate(
                ['product_variant_id' => (int) $item['product_variant_id']],
                [
                    'product_id' => (int) $item['product_id'],
                    'sku' => (string) $item['sku'],
                    'product_name' => (string) $item['product_name'],
                    'category_name' => $item['category_name'] ?? null,
                    'brand' => $item['brand'] ?? null,
                    'current_price' => (float) $item['unit_price'],
                ]
            );

            FactSale::updateOrCreate(
                ['order_item_id' => (int) $item['order_item_id']],
                [
                    'date_key' => $dateKey,
                    'order_id' => (int) $payload['order_id'],
                    'order_number' => (string) $payload['order_number'],
                    'customer_id' => $customerId,
                    'product_variant_id' => (int) $item['product_variant_id'],
                    'warehouse_id' => isset($item['warehouse_id']) ? (int) $item['warehouse_id'] : null,
                    'order_status' => (string) ($payload['status'] ?? 'CONFIRMED'),
                    'payment_method' => (string) ($payload['payment_method'] ?? 'stripe'),
                    'quantity' => (int) $item['quantity'],
                    'gross_amount' => (float) $item['gross_amount'],
                    'discount_amount' => (float) $item['discount_amount'],
                    'tax_amount' => (float) $item['tax_amount'],
                    'net_revenue' => (float) $item['net_revenue'],
                    'occurred_at' => $occurredAt,
                ]
            );
        }

        if ($isNewOrderFact) {
            $customer->increment('lifetime_orders');
            $customer->update([
                'lifetime_revenue' => DB::raw('lifetime_revenue + '.(float) ($payload['grand_total'] ?? 0)),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function updateOrderStatus(array $payload): void
    {
        FactSale::where('order_id', (int) $payload['order_id'])->update([
            'order_status' => (string) ($payload['to_status'] ?? 'UPDATED'),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function applyRefund(array $payload): void
    {
        FactSale::where('order_item_id', (int) $payload['order_item_id'])->update([
            'refund_amount' => DB::raw('refund_amount + '.(float) ($payload['refund_amount'] ?? 0)),
            'updated_at' => now(),
        ]);
    }

    public function recordCartEvent(int $cartId, ?int $customerId, string $eventType, int $itemCount, float $estimatedValue): void
    {
        $now = now();
        $this->ensureDateDimension($now);

        FactCartEvent::create([
            'date_key' => (int) $now->format('Ymd'),
            'cart_id' => $cartId,
            'customer_id' => $customerId,
            'event_type' => $eventType,
            'item_count' => $itemCount,
            'estimated_value' => $estimatedValue,
            'occurred_at' => $now,
        ]);
    }

    public function syncWarehouseDimension(int $warehouseId, string $code, string $name, string $city): void
    {
        DimWarehouse::updateOrCreate(
            ['warehouse_id' => $warehouseId],
            ['code' => $code, 'name' => $name, 'city' => $city]
        );
    }

    public function ensureDateDimension(Carbon $date): void
    {
        $dateKey = (int) $date->format('Ymd');
        DimDate::firstOrCreate(
            ['date_key' => $dateKey],
            [
                'full_date' => $date->toDateString(),
                'year' => $date->year,
                'quarter' => $date->quarter,
                'month' => $date->month,
                'month_name' => $date->format('F'),
                'week_of_year' => $date->weekOfYear,
                'day_of_month' => $date->day,
                'day_of_week' => $date->dayOfWeek,
                'is_weekend' => $date->isWeekend(),
            ]
        );
    }
}
