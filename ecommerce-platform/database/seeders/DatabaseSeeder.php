<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database with the full demo shop.
     *
     * The bulk MillionRecordsSeeder is not included: run it on its own with
     * `php artisan db:seed --class=MillionRecordsSeeder` for load testing.
     */
    public function run(): void
    {
        $this->call(EcommerceSeeder::class);
    }
}
