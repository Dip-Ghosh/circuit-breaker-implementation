<?php

namespace App\Modules\Analytics\Services;

use Illuminate\Support\Facades\DB;

/**
 * Executive BI query service — reads EXCLUSIVELY from `analytics_dw` (`analytics` connection).
 * Zero read load is ever placed on the transactional `core_db` database.
 */
class AnalyticsQueryService
{
    /**
     * @return array<string, mixed>
     */
    public function executiveDashboard(int $days = 30): array
    {
        $dw = DB::connection('analytics');
        $startDateKey = (int) now()->subDays(max(1, $days))->format('Ymd');

        $kpis = $dw->table('fact_sales')
            ->where('date_key', '>=', $startDateKey)
            ->whereNotIn('order_status', ['CANCELLED', 'FAILED'])
            ->selectRaw('
                COUNT(DISTINCT order_id) as total_orders,
                COALESCE(SUM(net_revenue), 0) as net_revenue,
                COALESCE(SUM(gross_amount), 0) as gross_sales,
                COALESCE(SUM(discount_amount), 0) as total_discounts,
                COALESCE(SUM(refund_amount), 0) as total_refunds,
                COALESCE(SUM(quantity), 0) as units_sold
            ')
            ->first();

        $dailyRevenue = $dw->table('fact_sales as fs')
            ->join('dim_dates as dd', 'dd.date_key', '=', 'fs.date_key')
            ->where('fs.date_key', '>=', $startDateKey)
            ->whereNotIn('fs.order_status', ['CANCELLED', 'FAILED'])
            ->groupBy('dd.full_date', 'fs.date_key')
            ->orderBy('fs.date_key')
            ->selectRaw('
                dd.full_date as date,
                COUNT(DISTINCT fs.order_id) as orders,
                COALESCE(SUM(fs.net_revenue), 0) as revenue
            ')
            ->get();

        $topSkus = $dw->table('fact_sales as fs')
            ->leftJoin('dim_products as dp', 'dp.product_variant_id', '=', 'fs.product_variant_id')
            ->where('fs.date_key', '>=', $startDateKey)
            ->whereNotIn('fs.order_status', ['CANCELLED', 'FAILED'])
            ->groupBy('fs.product_variant_id', 'dp.sku', 'dp.product_name')
            ->orderByDesc(DB::raw('SUM(fs.net_revenue)'))
            ->limit(10)
            ->selectRaw('
                fs.product_variant_id,
                COALESCE(dp.sku, \'UNKNOWN\') as sku,
                COALESCE(dp.product_name, \'Unknown Product\') as product_name,
                SUM(fs.quantity) as units_sold,
                COALESCE(SUM(fs.net_revenue), 0) as revenue
            ')
            ->get();

        $warehousePerformance = $dw->table('fact_sales as fs')
            ->leftJoin('dim_warehouses as dw_wh', 'dw_wh.warehouse_id', '=', 'fs.warehouse_id')
            ->where('fs.date_key', '>=', $startDateKey)
            ->whereNotIn('fs.order_status', ['CANCELLED', 'FAILED'])
            ->groupBy('fs.warehouse_id', 'dw_wh.code', 'dw_wh.name', 'dw_wh.city')
            ->orderByDesc(DB::raw('SUM(fs.net_revenue)'))
            ->selectRaw('
                fs.warehouse_id,
                COALESCE(dw_wh.code, \'UNASSIGNED\') as code,
                COALESCE(dw_wh.name, \'Unassigned\') as name,
                COALESCE(dw_wh.city, \'-\') as city,
                COUNT(DISTINCT fs.order_id) as orders,
                SUM(fs.quantity) as units_shipped,
                COALESCE(SUM(fs.net_revenue), 0) as revenue
            ')
            ->get();

        $cartFunnel = $dw->table('fact_cart_events')
            ->where('date_key', '>=', $startDateKey)
            ->selectRaw('
                SUM(CASE WHEN event_type = \'created\' THEN 1 ELSE 0 END) as carts_created,
                SUM(CASE WHEN event_type = \'converted\' THEN 1 ELSE 0 END) as carts_converted,
                SUM(CASE WHEN event_type = \'abandoned\' THEN 1 ELSE 0 END) as carts_abandoned,
                COALESCE(SUM(CASE WHEN event_type = \'abandoned\' THEN estimated_value ELSE 0 END), 0) as abandoned_value
            ')
            ->first();

        $totalOrders = (int) ($kpis->total_orders ?? 0);
        $netRevenue = (float) ($kpis->net_revenue ?? 0);
        $cartsCreated = (int) ($cartFunnel->carts_created ?? 0);
        $cartsConverted = (int) ($cartFunnel->carts_converted ?? 0);

        $conversionRate = $cartsCreated > 0
            ? round(($cartsConverted / $cartsCreated) * 100, 2)
            : ($totalOrders > 0 ? 100.0 : 0.0);

        return [
            'source_database' => 'analytics_dw',
            'period_days' => $days,
            'kpis' => [
                'total_orders' => $totalOrders,
                'net_revenue' => round($netRevenue, 2),
                'gross_sales' => round((float) ($kpis->gross_sales ?? 0), 2),
                'total_discounts' => round((float) ($kpis->total_discounts ?? 0), 2),
                'total_refunds' => round((float) ($kpis->total_refunds ?? 0), 2),
                'units_sold' => (int) ($kpis->units_sold ?? 0),
                'average_order_value' => $totalOrders > 0 ? round($netRevenue / $totalOrders, 2) : 0.0,
                'conversion_rate' => $conversionRate,
                'abandoned_carts' => (int) ($cartFunnel->carts_abandoned ?? 0),
                'abandoned_value' => round((float) ($cartFunnel->abandoned_value ?? 0), 2),
            ],
            'daily_revenue' => $dailyRevenue,
            'top_skus' => $topSkus,
            'warehouse_performance' => $warehousePerformance,
        ];
    }
}
