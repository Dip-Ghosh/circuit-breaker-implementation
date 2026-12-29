<?php

namespace Database\Seeders;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Seeds departments, categories, products and variants into catalog_db,
 * and per-warehouse stock (with a few flash sales) into core_db.
 *
 * Data comes from database/seeders/data/catalog.php. Stock levels use a
 * fixed random seed, so every run produces the same numbers.
 */
class CatalogSeeder extends Seeder
{
    /** Stock split between warehouses, in priority order. */
    private const WAREHOUSE_SHARE = ['DHK-01' => 0.45, 'DHK-02' => 0.25, 'CTG-01' => 0.20, 'SYL-01' => 0.10];

    public function run(): void
    {
        mt_srand(20261229);

        $warehouses = Warehouse::whereIn('code', array_keys(self::WAREHOUSE_SHARE))->get()->keyBy('code');
        $departments = require __DIR__.'/data/catalog.php';
        $productCount = 0;

        foreach ($departments as $department) {
            $parent = Category::updateOrCreate(
                ['slug' => $department['slug']],
                ['name' => $department['name'], 'description' => $department['description'], 'is_active' => true, 'parent_id' => null],
            );

            foreach ($department['children'] as $child) {
                $category = Category::updateOrCreate(
                    ['slug' => $child['slug']],
                    ['name' => $child['name'], 'parent_id' => $parent->id, 'is_active' => true,
                        'description' => "{$child['name']} from our {$department['name']} range."],
                );

                foreach ($child['products'] as $entry) {
                    [$name, $brand, $variants] = $entry;
                    $this->seedProduct($category, $department, $name, $brand, $variants, $entry[3] ?? [], $warehouses);
                    $productCount++;
                }
            }
        }

        // Product pages are cached; drop stale entries after a re-seed.
        Cache::flush();

        $this->command?->info("Seeded {$productCount} products in ".count($departments).' departments.');
    }

    /**
     * @param  array<string, mixed>  $department
     * @param  array<int, array{0: string, 1: float|int, 2: float|int|null}>  $variants
     * @param  array<string, mixed>  $options
     * @param  Collection<string, Warehouse>  $warehouses
     */
    private function seedProduct(Category $category, array $department, string $name, string $brand, array $variants, array $options, $warehouses): void
    {
        $slug = Str::slug($name);

        $product = Product::updateOrCreate(
            ['slug' => $slug],
            [
                'category_id' => $category->id,
                'name' => $name,
                'brand' => $brand,
                'description' => "{$name} from {$brand}. Part of our {$category->name} range: {$department['description']}",
                'status' => 'active',
                'is_featured' => (bool) ($options['featured'] ?? false),
                'thumbnail_url' => null,
                'metadata' => [
                    'department' => $department['slug'],
                    'icon' => $department['icon'],
                    'unit' => $variants[0][0],
                ],
            ],
        );

        foreach ($variants as $index => [$title, $price, $compareAt]) {
            $variant = ProductVariant::updateOrCreate(
                ['sku' => strtoupper(Str::substr(Str::slug($brand, ''), 0, 4)).'-'.$product->id.'-'.($index + 1)],
                [
                    'product_id' => $product->id,
                    'title' => $title,
                    'price' => $price,
                    'compare_at_price' => $compareAt,
                    'attributes' => ['size' => $title],
                    'weight_grams' => 0,
                    'is_active' => true,
                ],
            );

            $outOfStock = array_key_exists('stock', $options) && (int) $options['stock'] === 0;
            $total = $outOfStock ? 0 : mt_rand(30, 400);
            $flashPrice = $index === 0 ? ($options['flash'] ?? null) : null;

            foreach (self::WAREHOUSE_SHARE as $code => $share) {
                $warehouse = $warehouses->get($code);
                if (! $warehouse) {
                    continue;
                }

                InventoryItem::updateOrCreate(
                    ['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id],
                    [
                        'on_hand' => (int) floor($total * $share),
                        'reserved' => 0,
                        'version' => 1,
                        'is_flash_sale' => $flashPrice !== null,
                        'flash_price' => $flashPrice,
                        'flash_starts_at' => $flashPrice !== null ? now()->subDay() : null,
                        'flash_ends_at' => $flashPrice !== null ? now()->addDays(14) : null,
                    ],
                );
            }
        }
    }
}
