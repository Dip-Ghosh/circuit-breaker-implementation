<?php

use App\Http\Controllers\DemoController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Circuit breaker demo routes (all GET, so no CSRF setup is needed)
Route::prefix('demo')->group(function () {
    Route::get('/products', [DemoController::class, 'products']);
    Route::get('/unstable', [DemoController::class, 'unstable']);
    Route::get('/slow', [DemoController::class, 'slow']);
    Route::get('/circuit/status', [DemoController::class, 'status']);
    Route::get('/circuit/reset', [DemoController::class, 'reset']);
});
