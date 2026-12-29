<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Rows whose flash sale is running now: flagged, priced, and inside its
     * start/end window (an open end means "until switched off").
     */
    public function scopeActiveFlashSale(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_flash_sale', true)
            ->whereNotNull('flash_price')
            ->where(fn (Builder $q) => $q->whereNull('flash_starts_at')->orWhere('flash_starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('flash_ends_at')->orWhere('flash_ends_at', '>=', $now));
    }

    /**
     * Live stock and best running flash price per variant, from active warehouses only.
     *
     * @param  array<int, int>  $variantIds
     * @return array<int, array{available: int, flash_price: ?float}>
     */
    public static function stockSummary(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $rows = static::query()
            ->whereIn('product_variant_id', $variantIds)
            ->whereHas('warehouse', fn (Builder $q) => $q->where('is_active', true))
            ->get(['product_variant_id', 'on_hand', 'reserved', 'is_flash_sale', 'flash_price', 'flash_starts_at', 'flash_ends_at']);

        $now = now();
        $summary = [];

        foreach ($rows as $row) {
            $id = (int) $row->product_variant_id;
            $summary[$id] ??= ['available' => 0, 'flash_price' => null];
            $summary[$id]['available'] += $row->availableQuantity();

            $running = $row->is_flash_sale
                && $row->flash_price !== null
                && ($row->flash_starts_at === null || $row->flash_starts_at->lte($now))
                && ($row->flash_ends_at === null || $row->flash_ends_at->gte($now));

            if ($running) {
                $price = (float) $row->flash_price;
                $current = $summary[$id]['flash_price'];
                $summary[$id]['flash_price'] = $current === null ? $price : min($current, $price);
            }
        }

        return $summary;
    }
}
