<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique(); // e.g., DHK-01, CTG-01
            $table->string('name', 120);
            $table->string('city', 80)->index();
            $table->string('address', 255)->nullable();
            $table->unsignedInteger('priority')->default(100); // Lower = preferred first
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            // Logical FK to catalog_db.product_variants.id
            $table->unsignedBigInteger('product_variant_id')->index();
            $table->unsignedInteger('on_hand')->default(0);
            $table->unsignedInteger('reserved')->default(0);
            $table->unsignedInteger('version')->default(1); // Optimistic locking version
            $table->boolean('is_flash_sale')->default(false)->index();
            $table->decimal('flash_price', 12, 2)->nullable();
            $table->timestamp('flash_starts_at')->nullable();
            $table->timestamp('flash_ends_at')->nullable();
            $table->timestamps();

            $table->unique(['warehouse_id', 'product_variant_id'], 'inventory_wh_variant_unique');
        });

        Schema::create('inventory_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('reservation_key', 128)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->unsignedBigInteger('product_variant_id')->index();
            $table->unsignedInteger('quantity');
            $table->string('status', 20)->default('held')->index(); // held|committed|released|expired
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_reservations');
        Schema::dropIfExists('inventory_items');
        Schema::dropIfExists('warehouses');
    }
};
