<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\InventoryItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Prevents cache stampedes (thundering herd) on hot product pages using Redis distributed locks.
 */
class CatalogCacheService
{
    /**
     * Fetch a product by slug using a cache-aside + distributed lock pattern.
     *
     * @return array<string, mixed>|null
     */
    public function getProductBySlug(string $slug): ?array
    {
        $cacheKey = "catalog:product:slug:{$slug}";
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $lockSeconds = (int) config('ecommerce.inventory.product_lock_seconds', 5);
        $ttl = (int) config('ecommerce.inventory.product_cache_ttl_seconds', 300);

        $lock = Cache::lock("lock:{$cacheKey}", $lockSeconds);

        try {
            // Wait up to 3s for the winning process to populate the cache
            return $lock->block(3, function () use ($slug, $cacheKey, $ttl) {
                $secondCheck = Cache::get($cacheKey);
                if (is_array($secondCheck)) {
                    return $secondCheck;
                }

                $product = $this->loadProductFromDatabases($slug);
                if ($product !== null) {
                    Cache::put($cacheKey, $product, $ttl);
                }

                return $product;
            });
        } catch (\Throwable) {
            // Fail gracefully to DB read if lock times out or cache backend blips
            return $this->loadProductFromDatabases($slug);
        }
    }

    public function forgetProduct(Product $product): void
    {
        Cache::forget("catalog:product:slug:{$product->slug}");
        Cache::forget("catalog:product:id:{$product->id}");
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadProductFromDatabases(string $slug): ?array
    {
        $product = Product::with(['category', 'variants' => fn ($q) => $q->where('is_active', true)])
            ->where('slug', $slug)
            ->where('status', 'active')
            ->first();

        if (! $product) {
            return null;
        }

        $variantIds = $product->variants->pluck('id')->all();

        // Aggregate live available stock from core_db (catalog_db holds no volatile stock)
        $stockByVariant = InventoryItem::query()
            ->whereIn('product_variant_id', $variantIds)
            ->select(
                'product_variant_id',
                DB::raw('SUM(CASE WHEN on_hand > reserved THEN on_hand - reserved ELSE 0 END) as available_stock'),
                DB::raw('MAX(CASE WHEN is_flash_sale THEN 1 ELSE 0 END) as has_flash_sale'),
                DB::raw('MIN(CASE WHEN is_flash_sale AND flash_price IS NOT NULL THEN flash_price ELSE NULL END) as flash_price'),
            )
            ->groupBy('product_variant_id')
            ->get()
            ->keyBy('product_variant_id');

        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'brand' => $product->brand,
            'description' => $product->description,
            'thumbnail_url' => $product->thumbnail_url,
            'is_featured' => $product->is_featured,
            'metadata' => $product->metadata ?? [],
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->name,
                'slug' => $product->category->slug,
            ] : null,
            'variants' => $product->variants->map(function ($variant) use ($stockByVariant) {
                $stockRow = $stockByVariant->get($variant->id);
                $isFlash = (bool) ($stockRow?->has_flash_sale ?? false);
                $flashPrice = $stockRow?->flash_price !== null ? (float) $stockRow->flash_price : null;

                return [
                    'id' => $variant->id,
                    'sku' => $variant->sku,
                    'title' => $variant->title,
                    'price' => (float) $variant->price,
                    'compare_at_price' => $variant->compare_at_price !== null ? (float) $variant->compare_at_price : null,
                    'effective_price' => ($isFlash && $flashPrice !== null) ? $flashPrice : (float) $variant->price,
                    'is_flash_sale' => $isFlash,
                    'attributes' => $variant->attributes ?? [],
                    'available_stock' => (int) ($stockRow?->available_stock ?? 0),
                ];
            })->values()->all(),
        ];
    }
}
