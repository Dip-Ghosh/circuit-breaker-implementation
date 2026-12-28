<?php

namespace App\Modules\Analytics\Models;

use Illuminate\Database\Eloquent\Model;

class FactCartEvent extends Model
{
    protected $connection = 'analytics';

    protected $table = 'fact_cart_events';

    protected $fillable = [
        'date_key', 'cart_id', 'customer_id', 'event_type',
        'item_count', 'estimated_value', 'occurred_at',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
