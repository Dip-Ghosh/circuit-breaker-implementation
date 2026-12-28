<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MillionRecordsSeeder extends Seeder
{
    public function run(): void
    {
        // Use your catalog connection if defined, otherwise default pgsql
        $connection = config('database.connections.catalog') ? 'catalog' : config('database.default');

        if (!Schema::connection($connection)->hasTable('products')) {
            $this->command?->error("Table 'products' not found on connection '{$connection}'.");
            return;
        }

        $columns = Schema::connection($connection)->getColumnListing('products');

        // Build column/value pairs dynamically to match your actual schema
        $insertCols = [];
        $selectExprs = [];

        $map = [
            'name'        => "'Product ' || i",
            'slug'        => "'product-' || i",
            'sku'         => "'SKU-' || lpad(i::text, 7, '0')",
            'price'       => "round((random() * 490 + 10)::numeric, 2)",
            'stock'       => "(random() * 500)::int",
            'description' => "'Bulk generated description for product ' || i",
            'is_active'   => "true",
            'created_at'  => "NOW() - (random() * interval '365 days')",
            'updated_at'  => "NOW()",
        ];

        foreach ($map as $col => $expr) {
            if (in_array($col, $columns, true)) {
                $insertCols[] = $col;
                $selectExprs[] = $expr;
            }
        }

        if (empty($insertCols)) {
            $this->command?->error('No matching columns found on products table.');
            return;
        }

        $colsSql = implode(', ', $insertCols);
        $selectSql = implode(', ', $selectExprs);

        $this->command?->info("Inserting 1,000,000 records into 'products' on '{$connection}'...");
        $start = microtime(true);

        // Insert 1,000,000 rows in a single PostgreSQL statement (fast & low memory)
        DB::connection($connection)->statement("
            INSERT INTO products ({$colsSql})
            SELECT {$selectSql}
            FROM generate_series(1, 1000000) AS s(i)
            ON CONFLICT DO NOTHING
        ");

        $elapsed = round(microtime(true) - $start, 2);
        $this->command?->info("Done in {$elapsed} seconds.");
    }
}
