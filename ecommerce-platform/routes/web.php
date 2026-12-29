<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\Observability\MetricsController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/store');

// Readiness probe: checks every database, the cache and Redis. Liveness is /up.
Route::get('/health/ready', HealthController::class)->name('health.ready');

// Prometheus scrape endpoint (bearer token and/or private network only)
Route::get('/metrics', MetricsController::class)->name('metrics');

// Vue 3 storefront & admin SPAs (client-side routing)
Route::view('/store/{any?}', 'ecommerce')->where('any', '.*')->name('store');
Route::view('/admin/{any?}', 'ecommerce')->where('any', '.*')->name('admin');
