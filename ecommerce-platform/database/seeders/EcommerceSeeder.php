<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds the shop.
 *
 * Outside production: a complete demo shop (roles, staff and customer
 * accounts, warehouses, catalogue with stock, coupons).
 *
 * In production: roles only. The demo accounts share a known password, so
 * they are never created there unless ALLOW_DEMO_SEED=true (for a staging
 * box that runs with APP_ENV=production). Create real staff with
 * `php artisan ecommerce:create-admin`.
 *
 * Every seeder is idempotent, so it can be run again safely.
 */
class EcommerceSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RoleSeeder::class);

        if (app()->isProduction() && ! config('ecommerce.allow_demo_seed')) {
            $this->command?->warn('Production: seeded roles only. Demo accounts and catalogue were skipped.');

            return;
        }

        $this->call([
            UserSeeder::class,
            WarehouseSeeder::class,
            CatalogSeeder::class,
            CouponSeeder::class,
        ]);
    }
}
