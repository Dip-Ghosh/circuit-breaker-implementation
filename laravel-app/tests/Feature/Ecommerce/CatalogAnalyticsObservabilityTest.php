<?php

namespace Tests\Feature\Ecommerce;

use App\Models\User;
use App\Modules\Analytics\Services\AnalyticsEtlService;
use App\Modules\Catalog\Repositories\SemanticProductRepository;
use Illuminate\Support\Facades\Hash;

class CatalogAnalyticsObservabilityTest extends EcommerceTestCase
{
    public function test_pgvector_semantic_search_and_similar_products_ranking(): void
    {
        $a = $this->seedSampleCatalog(price: 1000.00);
        $b = $this->seedSampleCatalog(price: 1200.00);
        $c = $this->seedSampleCatalog(price: 900.00);

        $repo = app(SemanticProductRepository::class);

        $vecA = array_fill(0, 1536, 0.0);
        $vecA[0] = 1.0;

        $vecB = array_fill(0, 1536, 0.0);
        $vecB[0] = 0.95;
        $vecB[1] = 0.05;

        $vecC = array_fill(0, 1536, 0.0);
        $vecC[10] = 1.0;

        $repo->updateEmbedding($a['product']->id, $vecA);
        $repo->updateEmbedding($b['product']->id, $vecB);
        $repo->updateEmbedding($c['product']->id, $vecC);

        $similar = $this->getJson("/api/catalog/products/{$a['product']->slug}/similar")
            ->assertOk()
            ->assertJsonPath('engine', 'pgvector');

        $this->assertSame($b['product']->id, $similar->json('data.0.id'));
        $this->assertGreaterThan(0.9, $similar->json('data.0.similarity_score'));
    }

    public function test_analytics_etl_and_rbac_protected_executive_dashboard(): void
    {
        $etl = app(AnalyticsEtlService::class);
        $etl->syncWarehouseDimension(1, 'DHK-01', 'Dhaka Hub', 'Dhaka');
        $etl->loadOrderPlaced([
            'order_id' => 99,
            'order_number' => 'ORD-TEST-99',
            'user_id' => 1,
            'email_hash' => hash('sha256', 'buyer@example.com'),
            'status' => 'CONFIRMED',
            'payment_method' => 'cod',
            'grand_total' => 2500.00,
            'occurred_at' => now()->toIso8601String(),
            'items' => [
                [
                    'order_item_id' => 501,
                    'product_id' => 10,
                    'product_variant_id' => 20,
                    'sku' => 'NOVA-BLK-128',
                    'product_name' => 'Nova Pro',
                    'warehouse_id' => 1,
                    'quantity' => 2,
                    'unit_price' => 1250.00,
                    'gross_amount' => 2500.00,
                    'discount_amount' => 0.00,
                    'tax_amount' => 0.00,
                    'net_revenue' => 2500.00,
                ],
            ],
        ]);

        // Re-running ETL must be idempotent (no duplicate revenue)
        $etl->loadOrderPlaced([
            'order_id' => 99,
            'order_number' => 'ORD-TEST-99',
            'user_id' => 1,
            'status' => 'CONFIRMED',
            'payment_method' => 'cod',
            'grand_total' => 2500.00,
            'occurred_at' => now()->toIso8601String(),
            'items' => [
                [
                    'order_item_id' => 501,
                    'product_id' => 10,
                    'product_variant_id' => 20,
                    'sku' => 'NOVA-BLK-128',
                    'product_name' => 'Nova Pro',
                    'warehouse_id' => 1,
                    'quantity' => 2,
                    'unit_price' => 1250.00,
                    'gross_amount' => 2500.00,
                    'discount_amount' => 0.00,
                    'tax_amount' => 0.00,
                    'net_revenue' => 2500.00,
                ],
            ],
        ]);

        $customer = User::create(['name' => 'C', 'email' => 'c@example.com', 'password' => Hash::make('Password123!')]);
        $customer->assignRole('Customer');
        $cToken = $this->postJson('/api/auth/login', ['email' => 'c@example.com', 'password' => 'Password123!'])->json('access_token');

        $analyst = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => Hash::make('Password123!')]);
        $analyst->assignRole('Finance/Analytics Viewer');
        $this->resetJwtGuard();
        $aToken = $this->postJson('/api/auth/login', ['email' => 'a@example.com', 'password' => 'Password123!'])->json('access_token');

        // Customer blocked by Spatie RBAC
        $this->resetJwtGuard();
        $this->withHeader('Authorization', "Bearer {$cToken}")
            ->getJson('/api/admin/analytics/dashboard')
            ->assertForbidden();

        // Analyst allowed and sees exact idempotent revenue from analytics_dw
        $this->resetJwtGuard();
        $this->withHeader('Authorization', "Bearer {$aToken}")
            ->getJson('/api/admin/analytics/dashboard')
            ->assertOk()
            ->assertJsonPath('source_database', 'analytics_dw')
            ->assertJsonPath('kpis.total_orders', 1)
            ->assertJsonPath('kpis.net_revenue', 2500);
    }

    public function test_request_id_header_and_prometheus_metrics_endpoint(): void
    {
        $res = $this->withHeader('X-Request-ID', 'trace-abc-123')
            ->getJson('/api/catalog/categories')
            ->assertOk()
            ->assertHeader('X-Request-ID', 'trace-abc-123');

        $this->assertNotEmpty($res->headers->get('X-Request-ID'));

        $metrics = $this->get('/metrics')->assertOk();
        $body = $metrics->getContent();

        $this->assertStringContainsString('http_requests_total', $body);
        $this->assertStringContainsString('http_request_duration_seconds', $body);
        $this->assertStringContainsString('ecommerce_orders_placed_total', $body);
        $this->assertStringContainsString('ecommerce_flash_sale_oversell_attempts_total', $body);
        $this->assertStringContainsString('ecommerce_cart_merges_total', $body);
        $this->assertStringContainsString('rabbitmq_queue_depth', $body);
        $this->assertStringContainsString('worker_job_failures_total', $body);
    }
}
