<?php

namespace Tests\Feature\Ecommerce;

use App\Models\User;
use App\Modules\Cart\Models\Cart;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Cart\Models\Coupon;
use Illuminate\Support\Facades\Hash;

class CartMergeAndPricingTest extends EcommerceTestCase
{
    public function test_guest_cart_merges_with_user_cart_on_login_and_caps_at_live_stock(): void
    {
        $data = $this->seedSampleCatalog(price: 1500.00, dhakaStock: 3, ctgStock: 1); // total live stock = 4
        $variantId = $data['variant']->id;

        $user = User::create([
            'name' => 'Merger',
            'email' => 'merge@example.com',
            'password' => Hash::make('Password123!'),
            'token_version' => 1,
        ]);
        $user->assignRole('Customer');

        // Existing user cart has 2 units
        $userCart = Cart::create(['user_id' => $user->id, 'status' => 'active']);
        CartItem::create(['cart_id' => $userCart->id, 'product_variant_id' => $variantId, 'quantity' => 2]);

        // Guest cart has 4 units (2 + 4 = 6, must cap at live stock 4!)
        $guestToken = 'guest-session-token-xyz';
        $guestCart = Cart::create(['session_token' => $guestToken, 'status' => 'active']);
        CartItem::create(['cart_id' => $guestCart->id, 'product_variant_id' => $variantId, 'quantity' => 4]);

        $response = $this->withCredentials()
            ->withUnencryptedCookie('ecom_session_token', $guestToken)
            ->postJson('/api/auth/login', [
                'email' => 'merge@example.com',
                'password' => 'Password123!',
            ]);

        $response->assertOk()
            ->assertJsonPath('cart.item_count', 4);

        $this->assertNotEmpty($response->json('merge_notices'));
        $this->assertSame('merged', $guestCart->refresh()->status);
        $this->assertNull($guestCart->session_token);
    }

    public function test_pricing_engine_computes_dynamic_coupon_discount_and_tax(): void
    {
        $data = $this->seedSampleCatalog(price: 1000.00, dhakaStock: 10, ctgStock: 0);

        Coupon::create([
            'code' => 'SAVE10',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'min_order_amount' => 500,
            'per_user_limit' => 1,
            'is_active' => true,
        ]);

        $add = $this->postJson('/api/cart/items', [
            'product_variant_id' => $data['variant']->id,
            'quantity' => 2,
        ])->assertCreated();

        $sessionCookie = $add->getCookie('ecom_session_token', false)->getValue();

        $couponRes = $this->withCredentials()
            ->withUnencryptedCookie('ecom_session_token', $sessionCookie)
            ->postJson('/api/cart/coupon', ['coupon_code' => 'SAVE10'])
            ->assertOk();

        // Subtotal = 2000, Discount = 200, Taxable = 1800, Tax (5%) = 90, Shipping (<2000) = 80, Grand = 1970
        $pricing = $couponRes->json('cart.pricing');
        $this->assertEquals(2000.0, $pricing['subtotal']);
        $this->assertEquals(200.0, $pricing['discount_total']);
        $this->assertEquals(90.0, $pricing['tax_total']);
        $this->assertEquals(80.0, $pricing['shipping_total']);
        $this->assertEquals(1970.0, $pricing['grand_total']);
    }
}
