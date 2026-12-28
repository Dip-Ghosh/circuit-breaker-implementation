<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryItem extends Model
{
    protected $table = 'inventory_items';

    protected $fillable = [
        'warehouse_id',
        'product_variant_id',
        'on_hand',
        'reserved',
        'version',
        'is_flash_sale',
        'flash_price',
        'flash_starts_at',
        'flash_ends_at',
    ];

    protected function casts(): array
    {
        return [
            'on_hand' => 'integer',
            'reserved' => 'integer',
            'version' => 'integer',
            'is_flash_sale' => 'boolean',
            'flash_price' => 'decimal:2',
            'flash_starts_at' => 'datetime',
            'flash_ends_at' => 'datetime',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function availableQuantity(): int
    {
        return max(0, $this->on_hand - $this->reserved);
    }
}
