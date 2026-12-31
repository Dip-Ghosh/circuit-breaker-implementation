<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Public routes live under /api/v1/... and are reached through the gateway,
| which forwards the path unchanged. /internal/... is service-to-service only.
*/

Route::get('/health/live', [HealthController::class, 'live']);
Route::get('/health/ready', [HealthController::class, 'ready']);

Route::prefix('api/v1')->group(function () {
    Route::middleware('jwt')->group(function () {
        Route::post('orders/{orderNumber}/payment', [PaymentController::class, 'start']);
        Route::get('payments/sandbox/{reference}', [PaymentController::class, 'showSandbox']);
        Route::post('payments/sandbox/{reference}', [PaymentController::class, 'completeSandbox']);
    });

    // Signed by the gateway (X-Signature), not by a user token.
    Route::post('payments/webhooks/{provider}', [PaymentWebhookController::class, 'handle']);
});

Route::prefix('internal')->middleware('internal')->group(function () {
    //
});
