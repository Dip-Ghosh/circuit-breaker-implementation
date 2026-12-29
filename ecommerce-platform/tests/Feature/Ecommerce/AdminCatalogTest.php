<?php

namespace Tests\Feature\Ecommerce;

use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Hash;

/**
 * Catalogue management on MongoDB: a product and its variants are one
 * document, and variant ids stay stable because core_db points at them.
 */
class AdminCatalogTest extends EcommerceTestCase
{
    public function test_creating_a_product_stores_variants_in_the_document_and_stock_in_core_db(): void
    {
        $warehouse = Warehouse::create(['code' => 'DHK-01', 'name' => 'Dhaka Hub', 'city' => 'Dhaka', 'priority' => 10, 'is_active' => true]);

        $response = $this->withToken($this->catalogManagerToken())->postJson('/api/v1/admin/catalog/products', [
            'name' => 'Aromatic Rice',
            'brand' => 'Paddyfield',
            'variants' => [
                ['sku' => 'rice-1kg', 'title' => '1 kg', 'price' => 160, 'attributes' => ['size' => '1 kg'], 'warehouse_id' => $warehouse->id, 'initial_stock' => 25],
                ['sku' => 'rice-5kg', 'title' => '5 kg', 'price' => 750],
            ],
        ])->assertCreated();

        $product = Product::findOrFail($response->json('data.id'));
        $this->assertSame(['RICE-1KG', 'RICE-5KG'], array_column($product->variants, 'sku'));
        $this->assertSame(160.0, $product->min_price);

        $oneKilo = $product->variantModels()->first();
        $this->assertSame(['size' => '1 kg'], $oneKilo->attributes);
        $this->assertSame(25, (int) InventoryItem::where('product_variant_id', $oneKilo->id)->value('on_hand'));

        // The storefront sees it straight away.
        $this->getJson("/api/v1/catalog/products/{$product->slug}")->assertOk()
            ->assertJsonPath('data.default_variant_id', $oneKilo->id)
            ->assertJsonPath('data.price', 160);
    }

    public function test_a_sku_already_used_by_another_product_is_rejected(): void
    {
        $existing = $this->seedSampleCatalog();

        $this->withToken($this->catalogManagerToken())->postJson('/api/v1/admin/catalog/products', [
            'name' => 'Copycat',
            'variants' => [['sku' => strtolower($existing['variant']->sku), 'title' => 'One', 'price' => 10]],
        ])->assertStatus(422)->assertJsonPath('message', 'One or more SKUs are already used by another product.');

        $this->assertSame(1, Product::count());
    }

    public function test_replacing_variants_keeps_the_id_of_an_unchanged_sku(): void
    {
        $data = $this->seedSampleCatalog(price: 500);
        $token = $this->catalogManagerToken();

        $this->withToken($token)->patchJson("/api/v1/admin/catalog/products/{$data['product']->id}", [
            'variants' => [
                ['sku' => $data['variant']->sku, 'title' => 'Black / Standard', 'price' => 450],
                ['sku' => 'SKU-NEW-WHITE', 'title' => 'White / Standard', 'price' => 470],
            ],
        ])->assertOk();

        $product = Product::findOrFail($data['product']->id);
        $this->assertSame($data['variant']->id, $product->variants[0]['id'], 'Stock and orders point at this id.');
        $this->assertNotSame($data['variant']->id, $product->variants[1]['id']);
        $this->assertSame(450.0, $product->min_price);

        $this->withToken($token)->patchJson('/api/v1/admin/catalog/products/999999', ['name' => 'Ghost'])->assertNotFound();
    }

    public function test_customers_cannot_manage_the_catalogue(): void
    {
        $customer = User::create(['name' => 'Rafi', 'email' => 'rafi@example.com', 'password' => Hash::make('Password123!'), 'token_version' => 1]);
        $customer->assignRole('Customer');
        $token = $this->postJson('/api/v1/auth/login', ['email' => 'rafi@example.com', 'password' => 'Password123!'])->json('access_token');

        $this->withToken($token)->getJson('/api/v1/admin/catalog/products')->assertForbidden();
    }

    private function catalogManagerToken(): string
    {
        $user = User::create(['name' => 'Tanvir', 'email' => 'catalog@example.com', 'password' => Hash::make('Password123!'), 'token_version' => 1]);
        $user->assignRole('Catalog Manager');

        return $this->postJson('/api/v1/auth/login', ['email' => 'catalog@example.com', 'password' => 'Password123!'])->json('access_token');
    }
}
