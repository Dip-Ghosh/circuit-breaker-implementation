<?php

use App\Http\Controllers\Admin\AdminCatalogController;
use App\Http\Controllers\Admin\AdminCouponController;
use App\Http\Controllers\Admin\AdminOrderController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Cart\CartController;
use App\Http\Controllers\Catalog\CatalogController;
use App\Http\Controllers\Inventory\InventoryController;
use App\Http\Controllers\Order\CheckoutController;
use App\Http\Controllers\Order\OrderController;
use App\Http\Controllers\Payment\PaymentController;
use App\Http\Controllers\Payment\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| E-Commerce API (v1)
|--------------------------------------------------------------------------
|
| Every route here is served under /api/v1 (see bootstrap/app.php).
| Each group has its own token bucket preset from config/rate_limiter.php,
| on top of the coarse per-IP limits Nginx applies at the edge.
|
*/

Route::middleware('token_bucket:api')->group(function () {

    // 1. Auth (JWT + refresh token rotation + Redis blocklist + guest cart merge)
    Route::prefix('auth')->group(function () {
        Route::middleware('token_bucket:auth_login')->group(function () {
            Route::post('/register', [AuthController::class, 'register']);
            Route::post('/login', [AuthController::class, 'login']);
        });
        Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('token_bucket:auth_refresh');

        Route::middleware(['auth:api', 'jwt.blocklist'])->group(function () {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::post('/logout-all', [AuthController::class, 'logoutAll']);
            Route::get('/me', [AuthController::class, 'me']);
        });
    });

    // 2. Public catalogue: Elasticsearch 8 with a PostgreSQL fallback, pgvector similarity
    Route::prefix('catalog')->group(function () {
        Route::get('/home', [CatalogController::class, 'home']);
        Route::get('/categories', [CatalogController::class, 'categories']);
        Route::get('/products', [CatalogController::class, 'index']);
        Route::post('/semantic-search', [CatalogController::class, 'semanticSearch'])->middleware('token_bucket:search');
        Route::get('/products/{slug}', [CatalogController::class, 'show']);
        Route::get('/products/{slug}/related', [CatalogController::class, 'related']);
        Route::get('/products/{slug}/similar', [CatalogController::class, 'similar']);
    });

    // 3. Inventory & flash sales (atomic Redis Lua reservation)
    Route::get('/inventory/variants/{variantId}', [InventoryController::class, 'availability'])->whereNumber('variantId');
    Route::post('/flash-sales/variants/{variantId}/reserve', [InventoryController::class, 'reserveFlashSale'])
        ->whereNumber('variantId')
        ->middleware('token_bucket:flash_sale');

    // 4. Shopping cart (guest HTTP-only cookie OR authenticated user)
    Route::prefix('cart')->group(function () {
        Route::get('/', [CartController::class, 'show']);
        Route::middleware('token_bucket:cart_write')->group(function () {
            Route::post('/items', [CartController::class, 'addItem']);
            Route::patch('/items/{variantId}', [CartController::class, 'updateItem'])->whereNumber('variantId');
            Route::delete('/items/{variantId}', [CartController::class, 'removeItem'])->whereNumber('variantId');
            Route::post('/coupon', [CartController::class, 'applyCoupon']);
        });
    });

    // 5. Customer checkout & orders
    Route::middleware(['auth:api', 'jwt.blocklist'])->group(function () {
        Route::post('/checkout', [CheckoutController::class, 'store'])->middleware('token_bucket:checkout');
        Route::get('/orders', [OrderController::class, 'index']);
        Route::get('/orders/{orderNumber}', [OrderController::class, 'show']);

        // Online payment: "Pay now" and the development sandbox payment page
        Route::middleware('token_bucket:payments')->group(function () {
            Route::post('/orders/{orderNumber}/payment', [PaymentController::class, 'start']);
            Route::get('/payments/sandbox/{reference}', [PaymentController::class, 'showSandbox']);
            Route::post('/payments/sandbox/{reference}', [PaymentController::class, 'completeSandbox']);
        });
    });

    // 7. Admin & analytics (JWT + blocklist + Spatie RBAC)
    Route::prefix('admin')
        ->middleware(['auth:api', 'jwt.blocklist'])
        ->group(function () {
            Route::middleware('role:Super Admin|Catalog Manager')->group(function () {
                Route::get('/catalog/products', [AdminCatalogController::class, 'index']);
                Route::post('/catalog/products', [AdminCatalogController::class, 'store']);
                Route::patch('/catalog/products/{productId}', [AdminCatalogController::class, 'update'])->whereNumber('productId');
                Route::post('/catalog/products/{productId}/embedding', [AdminCatalogController::class, 'updateEmbedding'])->whereNumber('productId');
                Route::post('/catalog/reindex', [AdminCatalogController::class, 'reindex']);
            });

            Route::middleware('role:Super Admin|Order/Warehouse Manager|Support Agent')->group(function () {
                Route::get('/orders', [AdminOrderController::class, 'index']);
                Route::post('/orders/{orderId}/transition', [AdminOrderController::class, 'transition'])->whereNumber('orderId');
                Route::post('/orders/{orderId}/refund', [AdminOrderController::class, 'refundItem'])->whereNumber('orderId');
            });

            // Reads only from analytics_dw
            Route::middleware('role:Super Admin|Finance/Analytics Viewer')->group(function () {
                Route::get('/analytics/dashboard', [AnalyticsController::class, 'dashboard']);
            });

            Route::middleware('role:Super Admin')->group(function () {
                Route::get('/users', [AdminUserController::class, 'index']);
                Route::post('/users/{userId}/roles', [AdminUserController::class, 'syncRoles'])->whereNumber('userId');
                Route::post('/users/{userId}/ban', [AdminUserController::class, 'setBanned'])->whereNumber('userId');
                Route::get('/coupons', [AdminCouponController::class, 'index']);
                Route::post('/coupons', [AdminCouponController::class, 'store']);
            });
        });
});

// 6. Payment webhooks: server-to-server, HMAC signed. Own bucket so a busy
// storefront cannot starve gateway callbacks (and the reverse).
Route::post('/payments/webhooks/{provider}', [PaymentWebhookController::class, 'handle'])
    ->whereIn('provider', ['stripe', 'bkash', 'sslcommerz'])
    ->middleware('token_bucket:webhooks');
