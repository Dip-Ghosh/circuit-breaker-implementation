<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catalog migrations target the isolated `catalog` PostgreSQL database (catalog_db).
     */
    protected $connection = 'catalog';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        $schema->create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        $schema->create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('name', 255);
            $table->string('slug', 255)->unique();
            $table->string('brand', 120)->nullable()->index();
            $table->text('description')->nullable();
            $table->string('status', 20)->default('active')->index(); // draft|active|archived
            $table->boolean('is_featured')->default(false)->index();
            $table->string('thumbnail_url', 512)->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();
        });

        $schema->create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('sku', 64)->unique();
            $table->string('title', 255);
            $table->decimal('price', 12, 2);
            $table->decimal('compare_at_price', 12, 2)->nullable();
            // PostgreSQL JSONB for flexible SKU attributes (color, size, material, storage, etc.)
            $table->jsonb('attributes')->nullable();
            $table->unsignedInteger('weight_grams')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        // Add PostgreSQL GIN index on JSONB attributes for fast faceted filtering
        if (DB::connection($this->connection)->getDriverName() === 'pgsql') {
            DB::connection($this->connection)->statement(
                'CREATE INDEX IF NOT EXISTS product_variants_attributes_gin ON product_variants USING GIN (attributes)'
            );
            DB::connection($this->connection)->statement(
                'CREATE INDEX IF NOT EXISTS products_metadata_gin ON products USING GIN (metadata)'
            );
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('product_variants');
        $schema->dropIfExists('products');
        $schema->dropIfExists('categories');
    }
};
