<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\InventoryReservation;
use App\Modules\Observability\Services\PrometheusMetricsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

class InventoryService
{
    private ?string $luaScript = null;

    public function __construct(
        private readonly PrometheusMetricsService $metrics,
    ) {}

    /**
     * Get live total available stock across all active warehouses for a SKU variant.
     */
    public function getLiveAvailableStock(int $variantId): int
    {
        return (int) InventoryItem::query()
            ->where('product_variant_id', $variantId)
            ->whereHas('warehouse', fn ($q) => $q->where('is_active', true))
            ->get()
            ->sum(fn (InventoryItem $item) => $item->availableQuantity());
    }

    /**
     * Warm Redis flash-sale stock key from core_db source of truth.
     */
    public function syncFlashSaleCounterToRedis(int $variantId): int
    {
        $available = $this->getLiveAvailableStock($variantId);
        $stockKey = config('ecommerce.inventory.flash_sale_prefix', 'flash:stock:').$variantId;

        try {
            Redis::connection('default')->set($stockKey, $available);
        } catch (Throwable) {
            Cache::put($stockKey, $available, 3600);
        }

        return $available;
    }

    /**
     * Atomically reserve flash-sale stock in Redis using Lua before touching core_db.
     *
     * @return array{reserved: bool, status: string, remaining: int, reservation_key: string, expires_in: int}
     */
    public function reserveFlashSaleStock(int $variantId, int $quantity, string $reservationKey, ?int $userId = null): array
    {
        $ttl = (int) config('ecommerce.inventory.reservation_ttl_seconds', 900);
        $stockKey = config('ecommerce.inventory.flash_sale_prefix', 'flash:stock:').$variantId;
        $holdKey = config('ecommerce.inventory.reservation_prefix', 'stock:hold:').$reservationKey;
        $metadata = json_encode([
            'variant_id' => $variantId,
            'quantity' => $quantity,
            'user_id' => $userId,
            'created_at' => now()->toIso8601String(),
        ]);

        try {
            $script = $this->getLuaScript();
            $result = Redis::connection('default')->eval($script, 2, $stockKey, $holdKey, $quantity, $ttl, $metadata);

            if (is_array($result)) {
                $code = (int) ($result[0] ?? 0);
                $remaining = (int) ($result[1] ?? 0);

                if ($code === -1) {
                    // Lazy-initialize counter from core_db and retry once
                    $this->syncFlashSaleCounterToRedis($variantId);
                    $result = Redis::connection('default')->eval($script, 2, $stockKey, $holdKey, $quantity, $ttl, $metadata);
                    $code = (int) ($result[0] ?? 0);
                    $remaining = (int) ($result[1] ?? 0);
                }

                if ($code === 0) {
                    $this->metrics->incrementFlashSaleOversellAttempt($variantId);
                }

                return [
                    'reserved' => $code === 1 || $code === -2,
                    'status' => match ($code) {
                        1 => 'reserved',
                        -2 => 'already_reserved',
                        0 => 'insufficient_stock',
                        default => 'unavailable',
                    },
                    'remaining' => $remaining,
                    'reservation_key' => $reservationKey,
                    'expires_in' => $ttl,
                ];
            }
        } catch (Throwable) {
            // Fall through to DB pessimistic lock fallback if Redis is down in local test mode
        }

        // Database fallback with pessimistic locking (ensures correctness even without Redis)
        return DB::transaction(function () use ($variantId, $quantity, $reservationKey, $userId, $ttl) {
            $existing = InventoryReservation::where('reservation_key', $reservationKey)->first();
            if ($existing) {
                return [
                    'reserved' => true,
                    'status' => 'already_reserved',
                    'remaining' => $this->getLiveAvailableStock($variantId),
                    'reservation_key' => $reservationKey,
                    'expires_in' => $ttl,
                ];
            }

            $item = InventoryItem::where('product_variant_id', $variantId)
                ->whereHas('warehouse', fn ($q) => $q->where('is_active', true))
                ->orderByRaw('(on_hand - reserved) DESC')
                ->lockForUpdate()
                ->first();

            if (! $item || $item->availableQuantity() < $quantity) {
                $this->metrics->incrementFlashSaleOversellAttempt($variantId);

                return [
                    'reserved' => false,
                    'status' => 'insufficient_stock',
                    'remaining' => $item?->availableQuantity() ?? 0,
                    'reservation_key' => $reservationKey,
                    'expires_in' => 0,
                ];
            }

            $item->increment('reserved', $quantity);
            $item->increment('version');

            InventoryReservation::create([
                'reservation_key' => $reservationKey,
                'user_id' => $userId,
                'warehouse_id' => $item->warehouse_id,
                'product_variant_id' => $variantId,
                'quantity' => $quantity,
                'status' => 'held',
                'expires_at' => now()->addSeconds($ttl),
            ]);

            return [
                'reserved' => true,
                'status' => 'reserved',
                'remaining' => $item->refresh()->availableQuantity(),
                'reservation_key' => $reservationKey,
                'expires_in' => $ttl,
            ];
        });
    }

    /**
     * Release a Redis flash-sale hold (used during Saga rollback or expired hold cleanup).
     */
    public function releaseFlashSaleHold(int $variantId, int $quantity, string $reservationKey): void
    {
        $stockKey = config('ecommerce.inventory.flash_sale_prefix', 'flash:stock:').$variantId;
        $holdKey = config('ecommerce.inventory.reservation_prefix', 'stock:hold:').$reservationKey;

        try {
            $deleted = Redis::connection('default')->del($holdKey);
            if ($deleted > 0) {
                Redis::connection('default')->incrby($stockKey, $quantity);
            }
        } catch (Throwable) {
            // No-op if Redis unavailable
        }
    }

    /**
     * Allocate and atomically deduct stock across multiple warehouses using Pessimistic Locking
     * (`SELECT ... FOR UPDATE`) and Optimistic `version` increment.
     *
     * Returns allocation map: `[warehouse_id => [['product_variant_id' => ..., 'quantity' => ...]]]`
     *
     * @param  array<int, array{product_variant_id: int, quantity: int, sku: string}>  $requestedItems
     * @return array<int, array<int, array{product_variant_id: int, quantity: int, sku: string}>>
     */
    public function allocateAndDeductMultiWarehouse(array $requestedItems): array
    {
        $allocationsByWarehouse = [];

        foreach ($requestedItems as $req) {
            $variantId = (int) $req['product_variant_id'];
            $remainingToFulfill = (int) $req['quantity'];

            // Lock warehouse rows in priority order to prevent deadlocks and overselling
            $rows = InventoryItem::query()
                ->with('warehouse')
                ->where('product_variant_id', $variantId)
                ->whereHas('warehouse', fn ($q) => $q->where('is_active', true))
                ->join('warehouses', 'warehouses.id', '=', 'inventory_items.warehouse_id')
                ->select('inventory_items.*')
                ->orderBy('warehouses.priority')
                ->orderBy('inventory_items.warehouse_id')
                ->lockForUpdate()
                ->get();

            foreach ($rows as $row) {
                if ($remainingToFulfill <= 0) {
                    break;
                }

                $available = $row->availableQuantity();
                if ($available <= 0) {
                    continue;
                }

                $take = min($remainingToFulfill, $available);

                // Optimistic version check as defense-in-depth alongside FOR UPDATE
                $updated = InventoryItem::query()
                    ->where('id', $row->id)
                    ->where('version', $row->version)
                    ->update([
                        'on_hand' => $row->on_hand - $take,
                        'version' => $row->version + 1,
                        'updated_at' => now(),
                    ]);

                if ($updated !== 1) {
                    throw new RuntimeException("Concurrent inventory conflict for SKU {$req['sku']}. Please retry.", 409);
                }

                $allocationsByWarehouse[$row->warehouse_id][] = [
                    'product_variant_id' => $variantId,
                    'sku' => $req['sku'],
                    'quantity' => $take,
                ];

                $remainingToFulfill -= $take;
            }

            if ($remainingToFulfill > 0) {
                throw new RuntimeException("Insufficient stock for SKU {$req['sku']}.", 422);
            }
        }

        return $allocationsByWarehouse;
    }

    /**
     * Saga compensating action: restore deducted stock back to original warehouses.
     *
     * @param  array<int, array<int, array{product_variant_id: int, quantity: int}>>  $allocationsByWarehouse
     */
    public function restoreAllocations(array $allocationsByWarehouse): void
    {
        foreach ($allocationsByWarehouse as $warehouseId => $items) {
            foreach ($items as $item) {
                InventoryItem::query()
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_variant_id', $item['product_variant_id'])
                    ->update([
                        'on_hand' => DB::raw('on_hand + '.(int) $item['quantity']),
                        'version' => DB::raw('version + 1'),
                        'updated_at' => now(),
                    ]);
            }
        }
    }

    public function getLuaScript(): string
    {
        if ($this->luaScript === null) {
            $path = app_path('Modules/Inventory/Scripts/reserve_flash_sale.lua');
            $this->luaScript = (string) file_get_contents($path);
        }

        return $this->luaScript;
    }
}
