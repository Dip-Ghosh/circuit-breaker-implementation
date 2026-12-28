<?php

namespace App\Modules\Payment\Models;

use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefund extends Model
{
    protected $table = 'payment_refunds';

    protected $fillable = [
        'payment_id',
        'order_id',
        'order_item_id',
        'quantity',
        'gross_amount',
        'coupon_adjustment',
        'refund_amount',
        'reason',
        'status',
        'provider_refund_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'gross_amount' => 'decimal:2',
            'coupon_adjustment' => 'decimal:2',
            'refund_amount' => 'decimal:2',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
