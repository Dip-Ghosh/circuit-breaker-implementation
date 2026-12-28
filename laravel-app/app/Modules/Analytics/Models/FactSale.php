<?php

namespace App\Modules\Analytics\Models;

use Illuminate\Database\Eloquent\Model;

class FactSale extends Model
{
    protected $connection = 'analytics';

    protected $table = 'fact_sales';

    protected $fillable = [
        'date_key', 'order_id', 'order_number', 'order_item_id',
        'customer_id', 'product_variant_id', 'warehouse_id',
        'order_status', 'payment_method', 'quantity',
        'gross_amount', 'discount_amount', 'tax_amount',
        'net_revenue', 'refund_amount', 'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'gross_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'net_revenue' => 'decimal:2',
            'refund_amount' => 'decimal:2',
        ];
    }
}
