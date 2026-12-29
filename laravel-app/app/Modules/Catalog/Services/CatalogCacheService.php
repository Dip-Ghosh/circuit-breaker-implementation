<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Product;
use Illuminate\Support\Facades\Cache;

/**
 * Prevents cache stampedes (thundering herd) on hot product pages using Redis distributed locks.
 */
class CatalogCacheService
{
    public function __construct(
        private readonly ProductPresenter $presenter,
    ) {}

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
        $product = Product::query()->where('slug', $slug)->where('status', 'active')->first();

        return $product ? $this->presenter->detail($product) : null;
    }
}
