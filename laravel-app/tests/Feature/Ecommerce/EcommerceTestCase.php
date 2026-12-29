<?php

namespace Tests\Feature\Ecommerce;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

abstract class EcommerceTestCase extends TestCase
{
    protected function resetJwtGuard(): void
    {
        auth()->forgetGuards();
        JWTAuth::unsetToken();
        if (app()->bound('tymon.jwt')) {
            app('tymon.jwt')->unsetToken();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Configure 3 isolated in-memory SQLite databases matching core_db / catalog_db / analytics_dw
        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        Config::set('database.connections.catalog', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        Config::set('database.connections.analytics', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        DB::purge('sqlite');
        DB::purge('catalog');
        DB::purge('analytics');

        Config::set('cache.default', 'array');

        // Flash-sale stock uses Redis directly when it is reachable (the dev
        // stack). A fresh key prefix per test keeps runs from seeing each
        // other's counters and holds.
        Config::set('database.redis.options.prefix', 'phpunit:'.Str::random(10).':');
        Redis::purge();
        Config::set('rabbitmq.enabled', false);
        Config::set('jwt.secret', 'test-jwt-secret-key-for-phpunit-32-chars-minimum');
        Config::set('ecommerce.auth.refresh_cookie_secure', false);
        Config::set('ecommerce.auth.blocklist_prefix', 'jwt:blocklist:');
        Config::set('ecommerce.auth.token_version_prefix', 'user:token_version:');

        Cache::flush();

        Artisan::call('migrate', ['--database' => 'sqlite', '--path' => 'database/migrations', '--force' => true]);
        Artisan::call('migrate', ['--database' => 'catalog', '--path' => 'database/migrations/catalog', '--force' => true]);
        Artisan::call('migrate', ['--database' => 'analytics', '--path' => 'database/migrations/analytics', '--force' => true]);

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (['Super Admin', 'Catalog Manager', 'Order/Warehouse Manager', 'Finance/Analytics Viewer', 'Support Agent', 'Customer'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'api']);
        }
    }

    /**
     * @return array{category: Category, product: Product, variant: ProductVariant, dhaka: Warehouse, ctg: Warehouse}
     */
    protected function seedSampleCatalog(float $price = 1000.00, int $dhakaStock = 5, int $ctgStock = 5): array
    {
        $dhaka = Warehouse::firstOrCreate(
            ['code' => 'DHK-01'],
            ['name' => 'Dhaka Hub', 'city' => 'Dhaka', 'priority' => 10, 'is_active' => true]
        );
        $ctg = Warehouse::firstOrCreate(
            ['code' => 'CTG-01'],
            ['name' => 'Chattogram Hub', 'city' => 'Chattogram', 'priority' => 20, 'is_active' => true]
        );

        $category = Category::firstOrCreate(['slug' => 'electronics'], ['name' => 'Electronics', 'is_active' => true]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Test Widget '.uniqid(),
            'slug' => 'test-widget-'.uniqid(),
            'brand' => 'NovaTech',
            'description' => 'High-performance test product',
            'status' => 'active',
            'is_featured' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'SKU-'.strtoupper(substr(uniqid(), -6)),
            'title' => 'Black / Standard',
            'price' => $price,
            'attributes' => ['color' => 'Black', 'size' => 'M'],
            'is_active' => true,
        ]);

        InventoryItem::create([
            'warehouse_id' => $dhaka->id,
            'product_variant_id' => $variant->id,
            'on_hand' => $dhakaStock,
            'reserved' => 0,
            'version' => 1,
        ]);

        InventoryItem::create([
            'warehouse_id' => $ctg->id,
            'product_variant_id' => $variant->id,
            'on_hand' => $ctgStock,
            'reserved' => 0,
            'version' => 1,
        ]);

        return compact('category', 'product', 'variant', 'dhaka', 'ctg');
    }
}
