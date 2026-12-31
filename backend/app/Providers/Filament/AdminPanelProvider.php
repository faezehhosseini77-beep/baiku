<?php

namespace App\Providers\Filament;

use App\Filament\Support\LocalAvatarProvider;
use App\Http\Controllers\Admin\ExportReportController;
use App\Http\Controllers\Admin\PrintOrderController;
use App\Http\Middleware\UsePanelLocale;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The admin panel at /admin (stage 6, B-9): Persian and right-to-left, sign-in only for
 * admin and staff (User::canAccessPanel), no public registration. Admins are made with
 * php artisan baiku:create-admin.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login() // Filament's own page: 5 attempts per minute, timeboxed, same error for customers
            ->brandName('BAIKU — پنل مدیریت')
            ->renderHook(PanelsRenderHook::HEAD_START, fn () => view('partials.favicon'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('partials.price-input'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('partials.photo-upload'))
            ->defaultAvatarProvider(LocalAvatarProvider::class) // no user names sent to ui-avatars.com
            ->colors([
                'primary' => Color::Red,
                'violet' => Color::Violet, // OrderStatus::AwaitingPayment
            ])
            ->navigationGroups(['فروش', 'کاتالوگ', 'تنظیمات'])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                UsePanelLocale::class, // first, so even the login page and its errors are in Persian
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            // Livewire's own update requests (saving a form, validation) only run persistent
            // middleware, so the locale must be persistent too or those messages fall back.
            ->persistentMiddleware([UsePanelLocale::class])
            ->authMiddleware([
                Authenticate::class,
            ])
            // The order print page (stage 7-6): a plain page for the browser's own print
            // (no PDF package), behind the panel's sign-in; OrderPolicy::print decides.
            ->authenticatedRoutes(function (): void {
                Route::get('/orders/{order:order_number}/print', PrintOrderController::class)->name('orders.print');
                Route::get('/reports/export/{report}', ExportReportController::class)
                    ->whereIn('report', ['orders', 'products'])->name('reports.export');
            });
    }
}
