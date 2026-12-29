<?php

namespace Tests\Feature\Ecommerce;

use App\Infrastructure\Persistence\MongoDB\CatalogDatabase;
use App\Infrastructure\Persistence\MongoDB\CatalogSequence;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

abstract class EcommerceTestCase extends TestCase
{
    /** The catalogue collections and indexes are built once per test process. */
    private static bool $catalogMigrated = false;

    /**
     * Empty the MongoDB catalogue. Rebuilding indexes for every test is slow
     * and has crashed mongod, so the schema is migrated once and then only
     * the documents are removed.
     */
    protected function resetCatalog(): void
    {
        $database = CatalogDatabase::database();

        if (! self::$catalogMigrated) {
            $database->drop();
            Artisan::call('migrate', ['--database' => 'catalog', '--path' => 'database/migrations/catalog', '--force' => true]);
            self::$catalogMigrated = true;

            return;
        }

        foreach (['categories', 'products', 'product_embeddings', 'counters'] as $collection) {
            $database->selectCollection($collection)->deleteMany([]);
        }
    }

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

        // core_db and analytics_dw: in-memory SQLite. catalog_db: a throwaway
        // database on the real MongoDB (the `mongodb` container), dropped
        // before every test. Parallel runs get one database per process.
        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        Config::set('database.connections.catalog.database', 'catalog_test'.(ParallelTesting::token() ?: ''));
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
        Config::set('rabbitmq.enabled', false);
        // Nothing listens here: Elasticsearch calls fail at once unless a test fakes them.
        Config::set('ecommerce.elasticsearch.host', 'http://127.0.0.1:9');
        Config::set('jwt.secret', 'test-jwt-secret-key-for-phpunit-32-chars-minimum');
        Config::set('ecommerce.auth.refresh_cookie_secure', false);
        Config::set('ecommerce.auth.blocklist_prefix', 'jwt:blocklist:');
        Config::set('ecommerce.auth.token_version_prefix', 'user:token_version:');

        Cache::flush();

        Artisan::call('migrate', ['--database' => 'sqlite', '--path' => 'database/migrations', '--force' => true]);
        $this->resetCatalog();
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

        $n = CatalogSequence::next('test_widgets');
        $product = Product::create([
            'category_id' => $category->id,
            'name' => "Test Widget {$n}",
            'slug' => "test-widget-{$n}",
            'brand' => 'NovaTech',
            'description' => 'High-performance test product',
            'status' => 'active',
            'is_featured' => true,
            'variants' => [[
                'sku' => "SKU-WIDGET-{$n}",
                'title' => 'Black / Standard',
                'price' => $price,
                'attributes' => ['color' => 'Black', 'size' => 'M'],
                'is_active' => true,
            ]],
        ]);

        $variant = $product->variantModels()->first();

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
