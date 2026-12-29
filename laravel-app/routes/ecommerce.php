<?php

use App\Modules\Admin\Controllers\AdminCatalogController;
use App\Modules\Admin\Controllers\AdminCouponController;
use App\Modules\Admin\Controllers\AdminOrderController;
use App\Modules\Admin\Controllers\AdminUserController;
use App\Modules\Analytics\Controllers\AnalyticsController;
use App\Modules\Auth\Controllers\AuthController;
use App\Modules\Cart\Controllers\CartController;
use App\Modules\Catalog\Controllers\CatalogController;
use App\Modules\Inventory\Controllers\InventoryController;
use App\Modules\Order\Controllers\CheckoutController;
use App\Modules\Order\Controllers\OrderController;
use App\Modules\Payment\Controllers\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| E-Commerce Modular Monolith API Routes
|--------------------------------------------------------------------------
*/

// 1. Auth Module (JWT + Refresh Rotation + Redis Blocklist + Cart Merge)
Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/refresh', [AuthController::class, 'refresh']);

    Route::middleware(['auth:api', 'jwt.blocklist'])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/logout-all', [AuthController::class, 'logoutAll']);
        Route::get('/me', [AuthController::class, 'me']);
    });
});

// 2. Public Catalog, Elasticsearch 8 & pgvector Semantic Search Module
Route::prefix('catalog')->group(function () {
    Route::get('/home', [CatalogController::class, 'home']);
    Route::get('/categories', [CatalogController::class, 'categories']);
    Route::get('/products', [CatalogController::class, 'index']);
    Route::post('/semantic-search', [CatalogController::class, 'semanticSearch']);
    Route::get('/products/{slug}', [CatalogController::class, 'show']);
    Route::get('/products/{slug}/related', [CatalogController::class, 'related']);
    Route::get('/products/{slug}/similar', [CatalogController::class, 'similar']);
});

// 3. Inventory & Flash Sales (Atomic Redis Lua Script)
Route::prefix('inventory')->group(function () {
    Route::get('/variants/{variantId}', [InventoryController::class, 'availability']);
});
Route::post('/flash-sales/variants/{variantId}/reserve', [InventoryController::class, 'reserveFlashSale']);

// 4. Shopping Cart (Guest HTTP-only cookie OR authenticated user)
Route::prefix('cart')->group(function () {
    Route::get('/', [CartController::class, 'show']);
    Route::post('/items', [CartController::class, 'addItem']);
    Route::patch('/items/{variantId}', [CartController::class, 'updateItem'])->whereNumber('variantId');
    Route::delete('/items/{variantId}', [CartController::class, 'removeItem'])->whereNumber('variantId');
    Route::post('/coupon', [CartController::class, 'applyCoupon']);
});

// 5. Protected Customer Checkout & Orders
Route::middleware(['auth:api', 'jwt.blocklist'])->group(function () {
    Route::post('/checkout', [CheckoutController::class, 'store']);
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{orderNumber}', [OrderController::class, 'show']);
});

// 6. Payment Webhooks (server-to-server HMAC signed)
Route::post('/payments/webhooks/{provider}', [PaymentWebhookController::class, 'handle']);

// 7. Admin & Analytics Platform (JWT + Blocklist + Spatie RBAC)
Route::prefix('admin')
    ->middleware(['auth:api', 'jwt.blocklist'])
    ->group(function () {
        // Catalog Manager & Super Admin
        Route::middleware('role:Super Admin|Catalog Manager')->group(function () {
            Route::get('/catalog/products', [AdminCatalogController::class, 'index']);
            Route::post('/catalog/products', [AdminCatalogController::class, 'store']);
            Route::patch('/catalog/products/{productId}', [AdminCatalogController::class, 'update']);
            Route::post('/catalog/products/{productId}/embedding', [AdminCatalogController::class, 'updateEmbedding']);
            Route::post('/catalog/reindex', [AdminCatalogController::class, 'reindex']);
        });

        // Order / Warehouse Manager & Super Admin
        Route::middleware('role:Super Admin|Order/Warehouse Manager|Support Agent')->group(function () {
            Route::get('/orders', [AdminOrderController::class, 'index']);
            Route::post('/orders/{orderId}/transition', [AdminOrderController::class, 'transition']);
            Route::post('/orders/{orderId}/refund', [AdminOrderController::class, 'refundItem']);
        });

        // Analytics / Executive Dashboard (reads EXCLUSIVELY from analytics_dw)
        Route::middleware('role:Super Admin|Finance/Analytics Viewer')->group(function () {
            Route::get('/analytics/dashboard', [AnalyticsController::class, 'dashboard']);
        });

        // Super Admin user/RBAC & coupon management
        Route::middleware('role:Super Admin')->group(function () {
            Route::get('/users', [AdminUserController::class, 'index']);
            Route::post('/users/{userId}/roles', [AdminUserController::class, 'syncRoles']);
            Route::post('/users/{userId}/ban', [AdminUserController::class, 'setBanned']);
            Route::get('/coupons', [AdminCouponController::class, 'index']);
            Route::post('/coupons', [AdminCouponController::class, 'store']);
        });
    });
