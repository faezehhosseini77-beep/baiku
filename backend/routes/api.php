<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Middleware\RequireSpaSession;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    // Uptime monitors (stage 8-2): its own, larger per-IP limit, so monitoring never
    // shares the catalog's 60/min and never gets a 429 from it.
    Route::get('/health', HealthController::class)->middleware('throttle:health')->name('health');

    // Public catalog: 60 requests per minute per IP.
    Route::middleware('throttle:catalog')->group(function () {
        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::get('/categories/{slug}/filters', [CategoryController::class, 'filters'])->name('categories.filters');
        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::get('/products/{slug}', [ProductController::class, 'show'])->name('products.show');
    });

    // Cart prices and availability from the server (stage 7-2). Public, read-only.
    Route::post('/cart/quote', [CartController::class, 'quote'])->middleware('throttle:cart-quote')->name('cart.quote');

    // Checkout and the user's own orders (stage 7-3).
    Route::middleware('auth:sanctum')->prefix('orders')->name('orders.')->group(function () {
        Route::post('/', [OrderController::class, 'store'])->middleware('throttle:orders')->name('store');
        Route::get('/', [OrderController::class, 'index'])->middleware('throttle:catalog')->name('index');
        Route::get('/{orderNumber}', [OrderController::class, 'show'])->middleware('throttle:catalog')->name('show');
    });

    // Sign-in (Sanctum SPA): only for the site's own origin, which has a session and CSRF protection.
    Route::prefix('auth')->name('auth.')->middleware(RequireSpaSession::class)->group(function () {
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register')->name('register');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
        Route::post('/logout', [AuthController::class, 'logout'])->middleware(['auth:sanctum', 'throttle:catalog'])->name('logout');
    });

    Route::get('/me', [AuthController::class, 'me'])->middleware(['auth:sanctum', 'throttle:catalog'])->name('me');
});
