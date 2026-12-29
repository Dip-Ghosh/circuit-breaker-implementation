<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('session_token', 128)->nullable()->index();
            $table->string('status', 20)->default('active')->index(); // active|merged|converted|abandoned
            $table->string('coupon_code', 64)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'carts_user_status_idx');
            $table->index(['session_token', 'status'], 'carts_session_status_idx');
            $table->index(['status', 'updated_at'], 'carts_abandoned_lookup_idx');
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained('carts')->cascadeOnDelete();
            // Logical FK to catalog_db.product_variants.id (no cross-DB FK constraint)
            $table->unsignedBigInteger('product_variant_id')->index();
            $table->unsignedInteger('quantity');
            $table->timestamp('added_at')->useCurrent();

            $table->unique(['cart_id', 'product_variant_id'], 'cart_items_unique_variant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }
};
