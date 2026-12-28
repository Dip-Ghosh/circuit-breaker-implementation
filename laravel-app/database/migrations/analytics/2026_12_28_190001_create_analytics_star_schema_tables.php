<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Analytics DW migrations target the isolated `analytics` PostgreSQL database (analytics_dw).
     * Star-schema fact & dimension tables optimized for BI / Executive Dashboard queries.
     */
    protected $connection = 'analytics';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        $schema->create('dim_dates', function (Blueprint $table) {
            $table->unsignedInteger('date_key')->primary(); // YYYYMMDD
            $table->date('full_date')->unique();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('quarter');
            $table->unsignedTinyInteger('month');
            $table->string('month_name', 16);
            $table->unsignedTinyInteger('week_of_year');
            $table->unsignedTinyInteger('day_of_month');
            $table->unsignedTinyInteger('day_of_week');
            $table->boolean('is_weekend')->default(false);
        });

        $schema->create('dim_products', function (Blueprint $table) {
            $table->unsignedBigInteger('product_variant_id')->primary();
            $table->unsignedBigInteger('product_id')->index();
            $table->string('sku', 64)->unique();
            $table->string('product_name', 255);
            $table->string('category_name', 120)->nullable()->index();
            $table->string('brand', 120)->nullable()->index();
            $table->decimal('current_price', 12, 2)->default(0);
            $table->timestamps();
        });

        $schema->create('dim_warehouses', function (Blueprint $table) {
            $table->unsignedBigInteger('warehouse_id')->primary();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('city', 80)->index();
            $table->timestamps();
        });

        $schema->create('dim_customers', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->primary();
            $table->string('email_hash', 64)->index(); // Privacy-preserving analytics identifier
            $table->string('cohort_month', 7)->index(); // YYYY-MM for cohort retention
            $table->unsignedInteger('lifetime_orders')->default(0);
            $table->decimal('lifetime_revenue', 14, 2)->default(0);
            $table->timestamps();
        });

        $schema->create('fact_sales', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('date_key')->index();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('order_number', 40)->index();
            $table->unsignedBigInteger('order_item_id')->unique(); // Ensures idempotent ETL upserts
            $table->unsignedBigInteger('customer_id')->index();
            $table->unsignedBigInteger('product_variant_id')->index();
            $table->unsignedBigInteger('warehouse_id')->nullable()->index();
            $table->string('order_status', 32)->index();
            $table->string('payment_method', 32)->index();
            $table->unsignedInteger('quantity');
            $table->decimal('gross_amount', 12, 2);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('net_revenue', 12, 2);
            $table->decimal('refund_amount', 12, 2)->default(0);
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->foreign('date_key')->references('date_key')->on('dim_dates');
            $table->index(['date_key', 'warehouse_id'], 'fact_sales_date_wh_idx');
            $table->index(['date_key', 'product_variant_id'], 'fact_sales_date_sku_idx');
        });

        $schema->create('fact_cart_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('date_key')->index();
            $table->unsignedBigInteger('cart_id')->index();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->string('event_type', 32)->index(); // created|merged|converted|abandoned
            $table->unsignedInteger('item_count')->default(0);
            $table->decimal('estimated_value', 12, 2)->default(0);
            $table->timestamp('occurred_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('fact_cart_events');
        $schema->dropIfExists('fact_sales');
        $schema->dropIfExists('dim_customers');
        $schema->dropIfExists('dim_warehouses');
        $schema->dropIfExists('dim_products');
        $schema->dropIfExists('dim_dates');
    }
};
