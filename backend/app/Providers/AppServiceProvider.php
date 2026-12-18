<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Safety layer 3: destructive database commands (migrate:fresh, db:wipe,
        // migrate:reset, migrate:rollback) are blocked everywhere, unless we are
        // running tests AND the active database is the dedicated test database.
        $connection = config('database.default');
        $isTestDatabase = config("database.connections.{$connection}.database") === 'baiku_test';

        DB::prohibitDestructiveCommands(! ($this->app->runningUnitTests() && $isTestDatabase));

        // Public API: a fixed number of requests per minute per client IP (429 + Retry-After above it).
        RateLimiter::for('catalog', fn (Request $request) => Limit::perMinute(
            max(1, (int) config('catalog.rate_limit_per_minute')),
        )->by($request->ip()));
    }
}
