<?php

namespace App\Modules\Cart\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CouponUsage extends Model
{
    public $timestamps = false;

    protected $table = 'coupon_usages';

    protected $fillable = ['coupon_id', 'user_id', 'order_id', 'discount_applied', 'used_at'];

    protected function casts(): array
    {
        return [
            'discount_applied' => 'decimal:2',
            'used_at' => 'datetime',
        ];
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }
}
