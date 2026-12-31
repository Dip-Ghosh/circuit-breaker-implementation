<?php

use App\Http\Controllers\Admin\AdminCatalogController;
use App\Http\Controllers\Admin\AdminInventoryController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Internal\VariantController;
use App\Http\Controllers\InventoryController;
use Illuminate\Support\Facades\Route;

/*
| Public routes live under /api/v1/... and are reached through the gateway,
| which forwards the path unchanged. /internal/... is service-to-service only.
*/

Route::get('/health/live', [HealthController::class, 'live']);
Route::get('/health/ready', [HealthController::class, 'ready']);

Route::prefix('api/v1')->group(function () {
    Route::prefix('catalog')->group(function () {
        Route::get('/home', [CatalogController::class, 'home']);
        Route::get('/categories', [CatalogController::class, 'categories']);
        Route::get('/products', [CatalogController::class, 'index']);
        Route::get('/products/{slug}', [CatalogController::class, 'show']);
        Route::get('/products/{slug}/related', [CatalogController::class, 'related']);
        Route::get('/products/{slug}/similar', [CatalogController::class, 'similar']);
    });

    Route::get('/inventory/variants/{variantId}', [InventoryController::class, 'availability'])->whereNumber('variantId');

    Route::prefix('admin')->middleware('jwt')->group(function () {
        Route::middleware('role:Super Admin|Catalog Manager')->group(function () {
            Route::get('/catalog/products', [AdminCatalogController::class, 'index']);
            Route::post('/catalog/products', [AdminCatalogController::class, 'store']);
            Route::patch('/catalog/products/{productId}', [AdminCatalogController::class, 'update'])->whereNumber('productId');
        });

        Route::put('/inventory/variants/{variantId}', [AdminInventoryController::class, 'update'])
            ->middleware('role:Super Admin|Order/Warehouse Manager')->whereNumber('variantId');
    });
});

Route::prefix('internal')->middleware('internal')->group(function () {
    Route::get('/variants', [VariantController::class, 'index']);
});
