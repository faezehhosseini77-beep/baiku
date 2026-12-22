<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentController;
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
        // Online payment (stage 10-3): a new attempt while the order awaits payment.
        Route::post('/{orderNumber}/pay', [PaymentController::class, 'start'])->middleware('throttle:payment-start')->name('pay');
    });

    // Customer sign-in (stage 9-5): mobile number + SMS code. Only for the site's own origin,
    // which has a session and CSRF protection (Sanctum SPA).
    Route::prefix('auth')->name('auth.')->middleware(RequireSpaSession::class)->group(function () {
        Route::post('/otp/send', [AuthController::class, 'sendCode'])->middleware('throttle:otp-send')->name('otp.send');
        Route::post('/otp/verify', [AuthController::class, 'verifyCode'])->middleware('throttle:otp-verify')->name('otp.verify');
        Route::post('/logout', [AuthController::class, 'logout'])->middleware(['auth:sanctum', 'throttle:catalog'])->name('logout');
    });

    Route::get('/me', [AuthController::class, 'me'])->middleware(['auth:sanctum', 'throttle:catalog'])->name('me');
});
