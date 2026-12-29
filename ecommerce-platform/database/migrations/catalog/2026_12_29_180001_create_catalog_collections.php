<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;
use MongoDB\Laravel\Schema\Builder;

/**
 * Product catalogue in MongoDB (catalog_db). Documents have no fixed schema,
 * so this migration only creates the collections and their indexes.
 *
 *   categories          departments and categories (parent_id)
 *   products            one document per product, SKU variants embedded
 *   product_embeddings  1536-dim vectors for semantic search, by product id
 *   counters            integer id sequences (see CatalogSequence)
 */
return new class extends Migration
{
    protected $connection = 'catalog';

    public function up(): void
    {
        /** @var Builder $schema */
        $schema = Schema::connection($this->connection);

        $schema->create('categories', function (Blueprint $collection) {
            $collection->unique('slug');
            $collection->index(['parent_id' => 1, 'is_active' => 1]);
        });

        $schema->create('products', function (Blueprint $collection) {
            $collection->unique('slug');
            // A SKU and a variant id belong to one product only. Multikey
            // unique indexes enforce that across documents.
            $collection->unique('variants.sku');
            $collection->unique('variants.id');
            $collection->index(['status' => 1, 'category_id' => 1]);
            $collection->index(['status' => 1, 'is_featured' => -1, 'name' => 1]);
            $collection->index(['status' => 1, 'brand' => 1]);
            $collection->index(['status' => 1, 'min_price' => 1]);
            $collection->index(['status' => 1, 'created_at' => -1]);
        });

        $schema->create('product_embeddings');
        $schema->create('counters');
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);

        foreach (['counters', 'product_embeddings', 'products', 'categories'] as $collection) {
            $schema->dropIfExists($collection);
        }
    }
};
