<?php

namespace App\Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class InventoryController extends Controller
{
    public function __construct(
        private readonly InventoryService $inventoryService,
    ) {}

    public function availability(int $variantId): JsonResponse
    {
        $items = InventoryItem::with('warehouse:id,code,name,city,priority')
            ->where('product_variant_id', $variantId)
            ->get()
            ->map(fn (InventoryItem $item) => [
                'warehouse' => $item->warehouse,
                'on_hand' => $item->on_hand,
                'reserved' => $item->reserved,
                'available' => $item->availableQuantity(),
                'is_flash_sale' => $item->is_flash_sale,
                'flash_price' => $item->flash_price !== null ? (float) $item->flash_price : null,
            ]);

        return response()->json([
            'product_variant_id' => $variantId,
            'total_available' => $items->sum('available'),
            'warehouses' => $items,
        ]);
    }

    public function reserveFlashSale(Request $request, int $variantId): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:10'],
            'reservation_key' => ['nullable', 'string', 'max:120'],
        ]);

        $reservationKey = $validated['reservation_key']
            ?? 'flash-'.$variantId.'-'.($request->user('api')?->id ?? Str::random(10)).'-'.Str::uuid();

        $result = $this->inventoryService->reserveFlashSaleStock(
            $variantId,
            (int) $validated['quantity'],
            $reservationKey,
            $request->user('api')?->id,
        );

        $status = $result['reserved'] ? 200 : 409;

        return response()->json($result, $status);
    }
}
