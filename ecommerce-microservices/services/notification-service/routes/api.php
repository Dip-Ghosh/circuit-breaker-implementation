<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\NotificationController;
use Illuminate\Support\Facades\Route;

/*
| Public routes live under /api/v1/... and are reached through the gateway,
| which forwards the path unchanged. /internal/... is service-to-service only.
*/

Route::get('/health/live', [HealthController::class, 'live']);
Route::get('/health/ready', [HealthController::class, 'ready']);

Route::prefix('api/v1')->middleware('jwt')->group(function () {
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id');
});

Route::prefix('internal')->middleware('internal')->group(function () {
    //
});
