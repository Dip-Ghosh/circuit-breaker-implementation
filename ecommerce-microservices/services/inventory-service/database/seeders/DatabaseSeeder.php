<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Safe to run again: the catalogue seeder skips when products exist. */
    public function run(): void
    {
        $this->call(CatalogSeeder::class);
    }
}
