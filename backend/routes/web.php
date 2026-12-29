<?php

use App\Http\Controllers\Site\PageController;
use App\Http\Controllers\Site\PaymentCallbackController;
use App\Http\Controllers\Site\SandboxBankController;
use App\Http\Controllers\Site\SitemapController;
use App\Http\Controllers\Site\SwitchToPanelController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// Storefront (stage 8-3): only the whitelisted pages of the Vite build. Every other path
// stays with its own routes (/admin, /livewire-*, /filament, /api, /sanctum, /up) or the
// web server (/uploads, /site/assets), and anything else is a real 404.
Route::get('/', PageController::class)->name('site.home');

// For search engines; no session or cookies, so it can be cached.
Route::get('/sitemap.xml', SitemapController::class)
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])
    ->name('site.sitemap');

// The logout button on the 403 page (stage 9-2): log out, then the panel login.
Route::post('/logout', SwitchToPanelController::class)->name('site.logout');

// Product pages (stage 8-4, D6): a real 404 for a missing or hidden product; old
// product.html?id={slug} links get a 301 to the new address.
Route::get('/product/{slug}', [PageController::class, 'product'])
    ->where('slug', PageController::SLUG_PATTERN)
    ->name('site.product');
Route::get('/product.html', [PageController::class, 'legacyProduct'])->name('site.product.legacy');

// The bank sends the customer back here (stage 10-3), by GET or by POST from its own site. The
// result is asked from the gateway, never read from the request. No session, cookies or CSRF
// token (stage 10-4): a POST from another site comes without our cookies (SameSite), and a new
// session cookie in the answer would sign the customer out.
Route::match(['get', 'post'], '/payments/callback/{payment:token}', PaymentCallbackController::class)
    ->where('payment', '[A-Za-z0-9]{40}')
    ->middleware('throttle:payment-callback')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])
    ->name('payments.callback');

// The pretend bank of the sandbox driver (stage 10-4): 404 in production or with another driver.
Route::controller(SandboxBankController::class)
    ->prefix('/payments/sandbox/{authority}')
    ->where(['authority' => 'SBX[A-Za-z0-9]{32}'])
    ->name('payments.sandbox.')
    ->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'choose')->name('choose');
    });

Route::get('/{page}', PageController::class)
    ->whereIn('page', PageController::pageNames())
    ->name('site.page');
