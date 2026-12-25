<?php

use App\Http\Controllers\UrlShortenerController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/urls', [UrlShortenerController::class, 'store'])
        ->middleware('token_bucket:url_create');

    Route::get('/urls/{shortCode}/analytics', [UrlShortenerController::class, 'analytics'])
        ->middleware('token_bucket:url_analytics');

    Route::delete('/urls/{shortCode}', [UrlShortenerController::class, 'destroy'])
        ->middleware('token_bucket:url_delete');
});
