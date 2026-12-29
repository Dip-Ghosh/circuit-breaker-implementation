<?php

namespace Tests\Feature\Ecommerce;

use App\Models\User;
use App\Modules\Cart\Models\Cart;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Cart\Models\Coupon;
use App\Modules\Cart\Support\CartIdentity;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Order\Models\Order;
use App\Modules\Payment\Models\Payment;
use Database\Seeders\EcommerceSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * The API the Vue storefront talks to: catalogue browsing, search, the cart
 * and the checkout and webhook edge cases fixed in the storefront refactor.
 */
class StorefrontApiTest extends EcommerceTestCase
{
    /** @var array<int, array<string, mixed>>|null */
    private ?array $elasticsearchHits = null;

    protected function setUp(): void
    {
        parent::setUp();

        // No Elasticsearch in tests unless a test sets $elasticsearchHits: every call fails fast.
        Http::fake(fn () => $this->elasticsearchHits === null
            ? Http::response(['error' => 'unavailable'], 503)
            : Http::response(['hits' => ['total' => ['value' => count($this->elasticsearchHits)], 'hits' => $this->elasticsearchHits]]));
    }

    public function test_seeder_builds_the_demo_shop_and_can_run_twice(): void
    {
        $this->seed(EcommerceSeeder::class);

        $counts = fn () => [
            'departments' => Category::whereNull('parent_id')->count(),
            'products' => Product::count(),
            'variants' => ProductVariant::count(),
            'warehouses' => Warehouse::count(),
            'users' => User::count(),
            'coupons' => Coupon::count(),
        ];
        $first = $counts();

        $this->assertSame(10, $first['departments']);
        $this->assertGreaterThanOrEqual(100, $first['products']);
        $this->assertSame(4, $first['warehouses']);
        $this->assertSame(8, $first['users']);
        $this->assertTrue(User::where('email', 'admin@example.com')->first()->hasRole('Super Admin'));
        $this->assertTrue(Hash::check('password', User::where('email', 'customer@example.com')->value('password')));
        $this->assertGreaterThan(0, InventoryItem::where('is_flash_sale', true)->count());

        $this->seed(EcommerceSeeder::class);
        $this->assertSame($first, $counts(), 'Seeding twice must not duplicate data.');
    }

    public function test_listing_falls_back_to_the_database_with_full_product_cards(): void
    {
        $this->shop();

        $response = $this->getJson('/api/catalog/products?per_page=10')->assertOk();

        $response->assertJsonPath('engine', 'catalog_db')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonStructure([
                'data' => [['id', 'name', 'slug', 'brand', 'price', 'compare_at_price', 'in_stock', 'default_variant_id', 'category' => ['slug'], 'variants' => [['id', 'effective_price', 'available_stock']]]],
                'meta' => ['total', 'page', 'per_page', 'last_page'],
                'facets' => ['brands'],
            ]);
    }

    public function test_listing_uses_elasticsearch_ids_and_keeps_their_order(): void
    {
        $shop = $this->shop();

        $this->elasticsearchHits = [
            ['_id' => (string) $shop['milk']->id, '_source' => ['id' => $shop['milk']->id]],
            ['_id' => (string) $shop['rice']->id, '_source' => ['id' => $shop['rice']->id]],
        ];

        $response = $this->getJson('/api/catalog/products?q=anything')->assertOk();

        $response->assertJsonPath('engine', 'elasticsearch')->assertJsonPath('meta.total', 2);
        $this->assertSame(['Fresh Cow Milk', 'Miniket Rice'], array_column($response->json('data'), 'name'));
        $this->assertNotEmpty($response->json('data.0.variants'), 'Cards from Elasticsearch must carry variants too.');
    }

    public function test_database_search_is_case_insensitive_and_filters_price_and_department(): void
    {
        $this->shop();

        $names = fn (string $query) => array_column($this->getJson('/api/catalog/products?'.$query)->assertOk()->json('data'), 'name');

        $this->assertSame(['Miniket Rice'], $names('q=MINIKET'));
        $this->assertSame(['Fresh Cow Milk', 'Salted Butter'], $names('category=dairy&sort=price_asc'));
        $this->assertSame(['Salted Butter', 'Fresh Cow Milk'], $names('category=dairy&sort=price_desc'));
        // Milk is ৳120 but on flash sale at ৳90, so it sorts and filters as ৳90.
        $this->assertSame(['Fresh Cow Milk', 'Red Lentils'], $names('max_price=150&sort=price_asc'));
        $this->assertSame(['Fresh Cow Milk'], $names('max_price=100'));
        $this->assertSame('Fresh Cow Milk', $names('sort=price_asc')[0]);
        $this->assertSame([], $names('category=no-such-aisle'));

        $brands = $this->getJson('/api/catalog/products?category=dairy&brand=Meadowfield')->json('facets.brands');
        $this->assertEqualsCanonicalizing(['Meadowfield', 'Golden Churn'], array_column($brands, 'name'), 'Brand facets ignore the brand filter.');
    }

    public function test_categories_home_and_related(): void
    {
        $shop = $this->shop();

        $tree = $this->getJson('/api/catalog/categories')->assertOk()->json('data');
        $dairy = collect($tree)->firstWhere('slug', 'dairy');
        $this->assertSame(2, $dairy['product_count']);

        $home = $this->getJson('/api/catalog/home')->assertOk();
        $home->assertJsonStructure(['featured', 'flash_deals', 'departments' => [['name', 'slug', 'products']]]);
        $this->assertSame(['Fresh Cow Milk'], array_column($home->json('flash_deals'), 'name'));

        $this->getJson("/api/catalog/products/{$shop['milk']->slug}")->assertOk()
            ->assertJsonPath('data.is_flash_sale', true)
            ->assertJsonPath('data.price', 90)
            ->assertJsonPath('data.compare_at_price', 120);

        $related = $this->getJson("/api/catalog/products/{$shop['milk']->slug}/related")->assertOk()->json('data');
        $this->assertSame(['Salted Butter'], array_column($related, 'name'));

        $this->getJson('/api/catalog/products/does-not-exist')->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_flash_price_only_applies_inside_its_window(): void
    {
        $shop = $this->shop();
        InventoryItem::where('product_variant_id', $shop['milkVariant']->id)->update(['flash_ends_at' => now()->subMinute()]);

        $this->getJson("/api/catalog/products/{$shop['milk']->slug}")->assertOk()
            ->assertJsonPath('data.is_flash_sale', false)
            ->assertJsonPath('data.price', 120);
    }

    public function test_guest_cart_add_update_and_remove(): void
    {
        $shop = $this->shop();
        $cookie = CartIdentity::cookieName();

        $add = $this->postJson('/api/cart/items', ['product_variant_id' => $shop['riceVariant']->id, 'quantity' => 2])
            ->assertCreated()
            ->assertJsonPath('cart.item_count', 2)
            ->assertJsonPath('cart.pricing.items.0.available_stock', 50);
        $token = $add->getCookie($cookie, false)?->getValue();
        $this->assertNotEmpty($token);

        $this->withCredentials()->withUnencryptedCookie($cookie, $token)
            ->patchJson("/api/cart/items/{$shop['riceVariant']->id}", ['quantity' => 5])
            ->assertOk()->assertJsonPath('cart.item_count', 5);

        $this->withCredentials()->withUnencryptedCookie($cookie, $token)
            ->patchJson("/api/cart/items/{$shop['riceVariant']->id}", ['quantity' => 51])
            ->assertStatus(422)->assertJsonPath('message', 'Only 50 left in stock.');

        $this->withCredentials()->withUnencryptedCookie($cookie, $token)
            ->deleteJson("/api/cart/items/{$shop['riceVariant']->id}")
            ->assertOk()->assertJsonPath('cart.item_count', 0);

        $this->postJson('/api/cart/items', ['product_variant_id' => $shop['soldOutVariant']->id, 'quantity' => 1])
            ->assertStatus(422)->assertJsonPath('message', 'Sorry, this item is out of stock.');
    }

    public function test_empty_cart_has_the_same_shape_as_a_full_one(): void
    {
        $this->getJson('/api/cart')->assertOk()
            ->assertJsonPath('cart.item_count', 0)
            ->assertJsonPath('cart.pricing.items', [])
            ->assertJsonStructure(['cart' => ['id', 'status', 'coupon_code', 'free_shipping_threshold', 'pricing' => ['subtotal', 'grand_total']]]);
    }

    public function test_a_made_up_guest_cookie_never_becomes_the_cart_token(): void
    {
        $shop = $this->shop();
        $cookie = CartIdentity::cookieName();

        $response = $this->withCredentials()->withUnencryptedCookie($cookie, 'attacker-chosen-value')
            ->postJson('/api/cart/items', ['product_variant_id' => $shop['riceVariant']->id, 'quantity' => 1])
            ->assertCreated();

        $issued = $response->getCookie($cookie, false)?->getValue();
        $this->assertNotSame('attacker-chosen-value', $issued);
        $this->assertSame(0, Cart::where('session_token', 'attacker-chosen-value')->count());
    }

    public function test_checkout_key_can_be_retried_after_a_failed_attempt(): void
    {
        $shop = $this->shop();
        [$user, $token] = $this->customer();
        $payload = $this->checkoutPayload('cod');

        // First attempt fails: the cart is empty.
        $this->withToken($token)->withHeader('Idempotency-Key', 'retry-me')
            ->postJson('/api/checkout', $payload)
            ->assertStatus(422)->assertJsonPath('message', 'Your shopping cart is empty.');

        $cart = Cart::create(['user_id' => $user->id, 'status' => 'active']);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $shop['riceVariant']->id, 'quantity' => 1]);

        // Same key, same request: now allowed to go through.
        $this->withToken($token)->withHeader('Idempotency-Key', 'retry-me')
            ->postJson('/api/checkout', $payload)
            ->assertCreated()->assertHeader('Idempotency-Replayed', 'false');

        $this->assertSame(1, Order::count());
    }

    public function test_late_failure_webhook_does_not_undo_a_captured_payment(): void
    {
        $shop = $this->shop();
        [$user, $token] = $this->customer();
        $cart = Cart::create(['user_id' => $user->id, 'status' => 'active']);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $shop['riceVariant']->id, 'quantity' => 2]);

        $checkout = $this->withToken($token)->withHeader('Idempotency-Key', 'paid-then-failed')
            ->postJson('/api/checkout', $this->checkoutPayload('stripe'))
            ->assertCreated();
        $reference = $checkout->json('payment.provider_reference');

        $this->webhook(['provider_reference' => $reference, 'status' => 'SUCCEEDED'])->assertJsonPath('status', 'confirmed');
        $this->webhook(['provider_reference' => $reference, 'status' => 'FAILED'])->assertJsonPath('status', 'ignored_after_capture');

        $this->assertSame('CAPTURED', Payment::where('provider_reference', $reference)->value('status'));
        $this->assertSame('CONFIRMED', Order::value('status'));
        $this->assertSame(48, (int) InventoryItem::where('product_variant_id', $shop['riceVariant']->id)->sum('on_hand'));
    }

    /**
     * Two departments, five products, one flash deal, one sold-out item.
     *
     * @return array<string, mixed>
     */
    private function shop(): array
    {
        $warehouse = Warehouse::firstOrCreate(['code' => 'DHK-01'], ['name' => 'Dhaka Hub', 'city' => 'Dhaka', 'priority' => 10, 'is_active' => true]);

        $grocery = Category::create(['name' => 'Rice & Grocery', 'slug' => 'grocery', 'is_active' => true]);
        $rice = Category::create(['name' => 'Rice', 'slug' => 'rice', 'parent_id' => $grocery->id, 'is_active' => true]);
        $dairy = Category::create(['name' => 'Dairy', 'slug' => 'dairy', 'is_active' => true]);

        $make = function (Category $category, string $name, string $brand, float $price, int $stock, ?float $flash = null) use ($warehouse) {
            $product = Product::create([
                'category_id' => $category->id,
                'name' => $name,
                'slug' => str($name)->slug()->value(),
                'brand' => $brand,
                'status' => 'active',
                'is_featured' => true,
            ]);
            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'sku' => strtoupper(str($name)->slug()->value()),
                'title' => '1 unit',
                'price' => $price,
                'is_active' => true,
            ]);
            InventoryItem::create(array_filter([
                'warehouse_id' => $warehouse->id,
                'product_variant_id' => $variant->id,
                'on_hand' => $stock,
                'reserved' => 0,
                'version' => 1,
                'is_flash_sale' => $flash !== null,
                'flash_price' => $flash,
                'flash_starts_at' => $flash !== null ? now()->subDay() : null,
                'flash_ends_at' => $flash !== null ? now()->addDay() : null,
            ], fn ($value) => $value !== null));

            return [$product, $variant];
        };

        [$riceProduct, $riceVariant] = $make($rice, 'Miniket Rice', 'Paddyfield', 380, 50);
        [, $lentilVariant] = $make($grocery, 'Red Lentils', 'Paddyfield', 110, 20);
        [$milk, $milkVariant] = $make($dairy, 'Fresh Cow Milk', 'Meadowfield', 120, 30, flash: 90);
        [, $butterVariant] = $make($dairy, 'Salted Butter', 'Golden Churn', 260, 10);
        [, $soldOutVariant] = $make($grocery, 'Chinigura Rice', 'Paddyfield', 450, 0);

        return [
            'rice' => $riceProduct, 'riceVariant' => $riceVariant,
            'milk' => $milk, 'milkVariant' => $milkVariant,
            'lentilVariant' => $lentilVariant, 'butterVariant' => $butterVariant,
            'soldOutVariant' => $soldOutVariant,
        ];
    }

    /** @return array{0: User, 1: string} */
    private function customer(): array
    {
        $user = User::create([
            'name' => 'Nadia',
            'email' => 'nadia@example.com',
            'phone' => '+8801711111111',
            'password' => Hash::make('Password123!'),
            'token_version' => 1,
        ]);
        $user->assignRole('Customer');

        $token = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'Password123!'])->json('access_token');

        return [$user, $token];
    }

    /** @return array<string, mixed> */
    private function checkoutPayload(string $method): array
    {
        return [
            'payment_method' => $method,
            'shipping_address' => [
                'recipient_name' => 'Nadia',
                'phone' => '+8801711111111',
                'address_line' => 'House 12, Road 5, Dhanmondi',
                'city' => 'Dhaka',
            ],
        ];
    }

    /** @param  array<string, mixed>  $body */
    private function webhook(array $body): TestResponse
    {
        $raw = json_encode($body);
        $signature = hash_hmac('sha256', $raw, config('ecommerce.payments.webhook_secrets.stripe'));

        return $this->call('POST', '/api/payments/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
        ], $raw)->assertOk();
    }
}
