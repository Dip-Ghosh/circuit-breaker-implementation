<?php

namespace Database\Seeders;

use App\Infrastructure\Persistence\MongoDB\CatalogDatabase;
use App\Infrastructure\Persistence\MongoDB\CatalogSequence;
use Illuminate\Database\Seeder;
use MongoDB\BSON\UTCDateTime;

/**
 * Load test data: one million product documents (one variant each) in the
 * MongoDB catalogue. No stock is created, so these products show as out of
 * stock in the shop. Not part of EcommerceSeeder; run it on its own:
 *
 *   php artisan db:seed --class=MillionRecordsSeeder
 */
class MillionRecordsSeeder extends Seeder
{
    private const TOTAL = 1_000_000;

    private const BATCH = 5000;

    public function run(): void
    {
        $total = self::TOTAL;
        $collection = CatalogDatabase::collection('products');

        // One block of ids for all products and one for all variants.
        $firstProductId = CatalogSequence::reserve('products', $total);
        $firstVariantId = CatalogSequence::reserve('product_variants', $total);
        $runTag = base_convert((string) $firstProductId, 10, 36);

        $this->command?->info("Inserting {$total} products into MongoDB catalog_db...");
        $start = microtime(true);
        $now = new UTCDateTime;

        for ($offset = 0; $offset < $total; $offset += self::BATCH) {
            $documents = [];
            $end = min($total, $offset + self::BATCH);

            for ($i = $offset; $i < $end; $i++) {
                $price = round(mt_rand(1000, 50000) / 100, 2);
                $documents[] = [
                    '_id' => $firstProductId + $i,
                    'category_id' => null,
                    'name' => 'Product '.($i + 1),
                    'slug' => "product-{$runTag}-".($i + 1),
                    'brand' => 'Bulk',
                    'description' => 'Bulk generated description for product '.($i + 1),
                    'status' => 'active',
                    'is_featured' => false,
                    'metadata' => (object) [],
                    'min_price' => $price,
                    'variants' => [[
                        'id' => $firstVariantId + $i,
                        'sku' => "BULK-{$runTag}-".str_pad((string) ($i + 1), 7, '0', STR_PAD_LEFT),
                        'title' => 'Standard',
                        'price' => $price,
                        'compare_at_price' => null,
                        'attributes' => (object) [],
                        'weight_grams' => 0,
                        'is_active' => true,
                    ]],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $collection->insertMany($documents, ['ordered' => false]);
        }

        $elapsed = round(microtime(true) - $start, 2);
        $this->command?->info("Done in {$elapsed} seconds.");
    }
}
