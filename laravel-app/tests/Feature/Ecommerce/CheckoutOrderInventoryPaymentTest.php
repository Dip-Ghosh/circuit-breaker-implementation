<?php

namespace Tests\Feature\Ecommerce;

use App\Models\User;
use App\Modules\Auth\Models\RefreshToken;
use App\Modules\Cart\Models\Cart;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Cart\Models\Coupon;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Order\Models\Order;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

class CheckoutOrderInventoryPaymentTest extends EcommerceTestCase
{
    private function createAuthenticatedCustomer(string $email = 'buyer@example.com'): array
    {
        $user = User::create([
            'name' => 'Buyer',
            'email' => $email,
            'phone' => '+8801711111111',
            'password' => Hash::make('Password123!'),
            'token_version' => 1,
        ]);
        $user->assignRole('Customer');

        $token = $this->postJson('/api/auth/login', [
            'email' => $email,
            'password' => 'Password123!',
        ])->json('access_token');

        return [$user, $token];
    }

    public function test_idempotent_checkout_splits_warehouses_and_ignores_client_price(): void
    {
        $data = $this->seedSampleCatalog(price: 1000.00, dhakaStock: 2, ctgStock: 3);
        [$user, $token] = $this->createAuthenticatedCustomer();

        $cart = Cart::create(['user_id' => $user->id, 'status' => 'active']);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $data['variant']->id, 'quantity' => 4]);

        $payload = [
            'payment_method' => 'stripe',
            'grand_total' => 1.00, // Client tries to tamper price — must be IGNORED!
            'shipping_address' => [
                'recipient_name' => 'Buyer',
                'phone' => '+8801711111111',
                'address_line' => '123 Test Rd',
                'city' => 'Dhaka',
            ],
        ];

        // Missing Idempotency-Key must be rejected
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/checkout', $payload)
            ->assertStatus(400);

        $first = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('Idempotency-Key', 'idem-checkout-001')
            ->postJson('/api/checkout', $payload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'false');

        // Zero Client Trust: 4 * 1000 = 4000 subtotal + 200 tax = 4200 (free shipping >= 2000)
        $this->assertEquals(4000.0, (float) $first->json('order.subtotal'));
        $this->assertEquals(4200.0, (float) $first->json('order.grand_total'));

        // Multi-warehouse split: 2 from Dhaka + 2 from Chattogram
        $this->assertCount(2, $first->json('order.shipments'));

        // Duplicate retry with same Idempotency-Key returns cached response without double deducting stock
        $replay = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('Idempotency-Key', 'idem-checkout-001')
            ->postJson('/api/checkout', $payload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame($first->json('order.order_number'), $replay->json('order.order_number'));

        // Verify live DB stock deducted only ONCE (Dhaka 0, CTG 1)
        $dhakaRow = InventoryItem::where('warehouse_id', $data['dhaka']->id)->first();
        $ctgRow = InventoryItem::where('warehouse_id', $data['ctg']->id)->first();
        $this->assertSame(0, $dhakaRow->on_hand);
        $this->assertSame(1, $ctgRow->on_hand);
    }

    public function test_payment_webhook_failure_triggers_saga_stock_rollback(): void
    {
        $data = $this->seedSampleCatalog(price: 500.00, dhakaStock: 5, ctgStock: 0);
        [$user, $token] = $this->createAuthenticatedCustomer('saga@example.com');

        $cart = Cart::create(['user_id' => $user->id, 'status' => 'active']);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $data['variant']->id, 'quantity' => 3]);

        $checkout = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('Idempotency-Key', 'idem-saga-001')
            ->postJson('/api/checkout', [
                'payment_method' => 'stripe',
                'shipping_address' => [
                    'recipient_name' => 'Saga',
                    'phone' => '+8801711111111',
                    'address_line' => 'Dhaka',
                    'city' => 'Dhaka',
                ],
            ])->assertCreated();

        $providerRef = $checkout->json('payment.provider_reference');
        $this->assertSame(2, InventoryItem::where('warehouse_id', $data['dhaka']->id)->value('on_hand'));

        $webhookBody = json_encode([
            'provider_reference' => $providerRef,
            'status' => 'FAILED',
            'reason' => 'Insufficient funds',
        ]);
        $signature = hash_hmac('sha256', $webhookBody, config('ecommerce.payments.webhook_secrets.stripe'));

        $this->call(
            'POST',
            '/api/payments/webhooks/stripe',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $signature],
            $webhookBody
        )->assertOk()->assertJsonFragment(['status' => 'failed_and_rolled_back']);

        // Stock must be fully restored!
        $this->assertSame(5, InventoryItem::where('warehouse_id', $data['dhaka']->id)->value('on_hand'));
        $this->assertSame('FAILED', Order::where('id', $checkout->json('order.id'))->value('status'));
    }

    public function test_partial_refund_deducts_proportional_coupon_discount(): void
    {
        $data = $this->seedSampleCatalog(price: 1000.00, dhakaStock: 10, ctgStock: 0);
        [$user, $token] = $this->createAuthenticatedCustomer('refund@example.com');

        $admin = User::create([
            'name' => 'Admin',
            'email' => 'refund-admin@example.com',
            'password' => Hash::make('Password123!'),
            'token_version' => 1,
        ]);
        $admin->assignRole('Super Admin');
        $this->resetJwtGuard();
        $adminToken = $this->postJson('/api/auth/login', ['email' => 'refund-admin@example.com', 'password' => 'Password123!'])->json('access_token');

        Coupon::create([
            'code' => 'FLAT200',
            'discount_type' => 'fixed',
            'discount_value' => 200,
            'min_order_amount' => 1000,
            'per_user_limit' => 1,
            'is_active' => true,
        ]);

        $cart = Cart::create(['user_id' => $user->id, 'status' => 'active', 'coupon_code' => 'FLAT200']);
        CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $data['variant']->id, 'quantity' => 2]);

        $this->resetJwtGuard();
        $checkout = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('Idempotency-Key', 'idem-refund-001')
            ->postJson('/api/checkout', [
                'payment_method' => 'stripe',
                'shipping_address' => ['recipient_name' => 'R', 'phone' => '+8801711111111', 'address_line' => 'X', 'city' => 'Dhaka'],
            ])->assertCreated();

        $orderId = $checkout->json('order.id');
        $itemId = $checkout->json('order.items.0.id');
        $providerRef = $checkout->json('payment.provider_reference');

        // Confirm payment via webhook
        $body = json_encode(['provider_reference' => $providerRef, 'status' => 'SUCCEEDED']);
        $sig = hash_hmac('sha256', $body, config('ecommerce.payments.webhook_secrets.stripe'));
        $this->call('POST', '/api/payments/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $sig], $body)->assertOk();

        // Refund 1 of 2 items: gross=1000, proportional coupon=100, tax=45 -> refund=945
        $this->resetJwtGuard();
        $refund = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("/api/admin/orders/{$orderId}/refund", [
                'order_item_id' => $itemId,
                'quantity' => 1,
                'reason' => 'Damaged unit',
            ])->assertCreated();

        $this->assertEquals(1000.0, (float) $refund->json('data.gross_amount'));
        $this->assertEquals(100.0, (float) $refund->json('data.coupon_adjustment'));
        $this->assertEquals(945.0, (float) $refund->json('data.refund_amount'));
    }

    public function test_flash_sale_prevents_overselling_and_scheduled_commands_work(): void
    {
        $data = $this->seedSampleCatalog(price: 500.00, dhakaStock: 2, ctgStock: 0);

        $this->postJson("/api/flash-sales/variants/{$data['variant']->id}/reserve", ['quantity' => 2, 'reservation_key' => 'r1'])
            ->assertOk()
            ->assertJsonPath('reserved', true);

        $this->postJson("/api/flash-sales/variants/{$data['variant']->id}/reserve", ['quantity' => 1, 'reservation_key' => 'r2'])
            ->assertStatus(409)
            ->assertJsonPath('reserved', false);

        // Expired token pruning
        $user = User::create(['name' => 'T', 'email' => 'prune@example.com', 'password' => Hash::make('Password123!')]);
        RefreshToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'expired'),
            'family_id' => '00000000-0000-0000-0000-000000000001',
            'expires_at' => now()->subDay(),
        ]);

        Artisan::call('ecommerce:prune-expired-tokens');
        $this->assertSame(0, RefreshToken::count());

        Artisan::call('ecommerce:reconcile-payments');
        Artisan::call('ecommerce:mark-abandoned-carts');
    }
}
