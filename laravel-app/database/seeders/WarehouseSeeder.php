<?php

namespace Database\Seeders;

use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Database\Seeder;

class WarehouseSeeder extends Seeder
{
    /** Lower priority number = picked first when an order is split. */
    public const WAREHOUSES = [
        ['code' => 'DHK-01', 'name' => 'Dhaka Tejgaon Hub', 'city' => 'Dhaka', 'address' => 'Tejgaon Industrial Area, Dhaka 1208', 'priority' => 10],
        ['code' => 'DHK-02', 'name' => 'Dhaka Uttara Hub', 'city' => 'Dhaka', 'address' => 'Sector 10, Uttara, Dhaka 1230', 'priority' => 20],
        ['code' => 'CTG-01', 'name' => 'Chattogram Agrabad Hub', 'city' => 'Chattogram', 'address' => 'Agrabad C/A, Chattogram 4100', 'priority' => 30],
        ['code' => 'SYL-01', 'name' => 'Sylhet Zindabazar Hub', 'city' => 'Sylhet', 'address' => 'Zindabazar, Sylhet 3100', 'priority' => 40],
    ];

    public function run(): void
    {
        foreach (self::WAREHOUSES as $warehouse) {
            Warehouse::updateOrCreate(
                ['code' => $warehouse['code']],
                $warehouse + ['is_active' => true],
            );
        }
    }
}
