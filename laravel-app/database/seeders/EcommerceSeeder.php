<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds a complete demo shop: roles, staff and customer accounts, warehouses,
 * the catalogue (in catalog_db) with stock (in core_db), and coupons.
 *
 * Every seeder is idempotent, so `php artisan ecommerce:migrate --seed`
 * can be run again without creating duplicates.
 */
class EcommerceSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            UserSeeder::class,
            WarehouseSeeder::class,
            CatalogSeeder::class,
            CouponSeeder::class,
        ]);
    }
}
