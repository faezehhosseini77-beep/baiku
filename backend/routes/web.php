<?php

use App\Http\Controllers\Site\PageController;
use Illuminate\Support\Facades\Route;

// Storefront (stage 8-3): only the whitelisted pages of the Vite build. Every other path
// stays with its own routes (/admin, /livewire-*, /filament, /api, /sanctum, /up) or the
// web server (/uploads, /site/assets), and anything else is a real 404.
Route::get('/', PageController::class)->name('site.home');
Route::get('/{page}', PageController::class)
    ->whereIn('page', PageController::pageNames())
    ->name('site.page');
