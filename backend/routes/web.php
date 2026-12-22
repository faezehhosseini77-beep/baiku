<?php

use App\Http\Controllers\Site\PageController;
use App\Http\Controllers\Site\PaymentCallbackController;
use App\Http\Controllers\Site\SwitchToPanelController;
use Illuminate\Support\Facades\Route;

// Storefront (stage 8-3): only the whitelisted pages of the Vite build. Every other path
// stays with its own routes (/admin, /livewire-*, /filament, /api, /sanctum, /up) or the
// web server (/uploads, /site/assets), and anything else is a real 404.
Route::get('/', PageController::class)->name('site.home');

// The logout button on the 403 page (stage 9-2): log out, then the panel login.
Route::post('/logout', SwitchToPanelController::class)->name('site.logout');

// Product pages (stage 8-4, D6): a real 404 for a missing or hidden product; old
// product.html?id={slug} links get a 301 to the new address.
Route::get('/product/{slug}', [PageController::class, 'product'])
    ->where('slug', PageController::SLUG_PATTERN)
    ->name('site.product');
Route::get('/product.html', [PageController::class, 'legacyProduct'])->name('site.product.legacy');

// The bank sends the customer back here (stage 10-3), by GET or by POST (no CSRF token: see
// bootstrap/app.php). The result is asked from the gateway, never read from the request.
Route::match(['get', 'post'], '/payments/callback/{payment:token}', PaymentCallbackController::class)
    ->where('payment', '[A-Za-z0-9]{40}')
    ->middleware('throttle:payment-callback')
    ->name('payments.callback');

Route::get('/{page}', PageController::class)
    ->whereIn('page', PageController::pageNames())
    ->name('site.page');
