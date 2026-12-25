<?php

use App\Http\Controllers\DemoController;
use App\Http\Controllers\UrlShortenerController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Circuit breaker & rate limiter demo routes (all GET, so no CSRF setup is needed)
Route::prefix('demo')->group(function () {
    Route::get('/products', [DemoController::class, 'products']);
    Route::get('/unstable', [DemoController::class, 'unstable']);
    Route::get('/slow', [DemoController::class, 'slow']);
    Route::get('/circuit/status', [DemoController::class, 'status']);
    Route::get('/circuit/reset', [DemoController::class, 'reset']);

    Route::get('/rate-limit', function () {
        return response()->json([
            'ok' => true,
            'message' => 'Request allowed by token bucket rate limiter.',
            'driver' => config('rate_limiter.driver'),
        ]);
    })->middleware('token_bucket:demo');
});

// Place catch-all redirect route LAST so it doesn't shadow other web routes
Route::get('/{shortCode}', [UrlShortenerController::class, 'redirect'])
    ->where('shortCode', '[a-zA-Z0-9_-]{3,32}')
    ->middleware('token_bucket:url_redirect');
