<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class EcommerceMigrateCommand extends Command
{
    protected $signature = 'ecommerce:migrate {--fresh : Wipe all three databases before migrating} {--seed : Run the EcommerceSeeder after migrating}';

    protected $description = 'Migrate all 3 databases: core_db and analytics_dw (PostgreSQL), catalog_db (MongoDB).';

    public function handle(): int
    {
        $fresh = (bool) $this->option('fresh');
        $command = $fresh ? 'migrate:fresh' : 'migrate';

        $targets = [
            ['name' => 'core_db (default)', 'connection' => config('database.default'), 'path' => 'database/migrations'],
            ['name' => 'catalog_db (catalog, MongoDB)', 'connection' => 'catalog', 'path' => 'database/migrations/catalog'],
            ['name' => 'analytics_dw (analytics)', 'connection' => 'analytics', 'path' => 'database/migrations/analytics'],
        ];

        foreach ($targets as $target) {
            $this->info("Migrating {$target['name']}...");
            $exitCode = $this->call($command, [
                '--database' => $target['connection'],
                '--path' => $target['path'],
                '--force' => true,
            ]);

            if ($exitCode !== self::SUCCESS) {
                $this->error("Migration failed on {$target['name']}.");

                return self::FAILURE;
            }
        }

        if ($this->option('seed')) {
            $this->info('Seeding E-Commerce sample data...');
            $this->call('db:seed', ['--class' => 'Database\\Seeders\\EcommerceSeeder', '--force' => true]);
            // Warehouses (and any existing orders) into analytics_dw, so the dashboard has its dimensions.
            $this->call('ecommerce:analytics-backfill');
        }

        $this->info('All 3 databases migrated successfully.');

        return self::SUCCESS;
    }
}
