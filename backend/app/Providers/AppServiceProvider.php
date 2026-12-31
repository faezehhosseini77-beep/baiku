<?php

namespace App\Providers;

use App\Services\Payments\PaymentGateway;
use App\Services\Sms\SmsSender;
use App\Support\Media\MediaDisks;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Stage 9-3: one SMS sender per application, chosen by SMS_DRIVER (config/sms.php).
        // A singleton, so the fake driver in tests shows what the code under test sent.
        $this->app->singleton(SmsSender::class, function ($app): SmsSender {
            $driver = (string) config('sms.driver');
            $class = config("sms.drivers.{$driver}");

            if (! is_string($class) || ! is_subclass_of($class, SmsSender::class)) {
                throw new InvalidArgumentException("Unknown SMS driver [{$driver}]: see config/sms.php.");
            }

            return $app->make($class, [
                'channel' => (string) config('sms.log_channel'),
                'apiKey' => (string) config('sms.kavenegar.api_key'),
                'templates' => (array) config('sms.kavenegar.templates'),
                'timeout' => max(1, (int) config('sms.kavenegar.timeout')),
            ]);
        });

        // Stage 10-1: one payment gateway per application, chosen by PAYMENT_DRIVER (config/payment.php).
        $this->app->singleton(PaymentGateway::class, function ($app): PaymentGateway {
            $driver = (string) config('payment.driver');
            $class = config("payment.drivers.{$driver}");

            if (! is_string($class) || ! is_subclass_of($class, PaymentGateway::class)) {
                throw new InvalidArgumentException("Unknown payment driver [{$driver}]: see config/payment.php.");
            }

            return $app->make($class);
        });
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

        // Stage 8-1: in production every generated URL (redirects, Filament assets, signed
        // Livewire upload URLs) uses https, even when TLS ends at a proxy in front of PHP.
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // Stage 6 decision 3: uploaded originals only on the private disk, public files only re-encoded.
        MediaDisks::guard();

        // Public API: a fixed number of requests per minute per client IP (429 + Retry-After above it).
        RateLimiter::for('catalog', fn (Request $request) => Limit::perMinute(
            max(1, (int) config('catalog.rate_limit_per_minute')),
        )->by($request->ip()));

        // Health checks (stage 8-2): a separate counter, per IP, larger than the catalog's.
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(
            max(1, (int) config('catalog.health_rate_limit_per_minute')),
        )->by('health:'.$request->ip()));

        // Cart quote (B-7-3): per signed-in user, otherwise per IP.
        RateLimiter::for('cart-quote', fn (Request $request) => Limit::perMinute(
            max(1, (int) config('catalog.cart_rate_limit_per_minute')),
        )->by(($request->user('sanctum')?->getAuthIdentifier() !== null ? 'user:'.$request->user('sanctum')->getAuthIdentifier() : 'ip:'.$request->ip())));

        // Checkout (B-7-3): per user; the route needs a signed-in user.
        RateLimiter::for('orders', fn (Request $request) => Limit::perMinute(
            max(1, (int) config('catalog.order_rate_limit_per_minute')),
        )->by('user:'.$request->user()?->getAuthIdentifier()));

        // Customer sign-in (stage 9-5, decision 4). Per IP: a few code requests an hour (one
        // address texting many numbers) and a few code checks a minute (guessing). The limits
        // per number and for the whole shop are in OtpService. Persian 429 with Retry-After.
        RateLimiter::for('otp-send', fn (Request $request) => Limit::perHour(
            max(1, (int) config('otp.send_per_ip_hourly')),
        )->by('otp-send:'.$request->ip())->response(self::tooManyOtpRequests(...)));

        // Online payment (stage 10-3): starting an attempt per user, the bank's callback per IP.
        RateLimiter::for('payment-start', fn (Request $request) => Limit::perMinute(
            max(1, (int) config('payment.start_per_minute')),
        )->by('payment-start:'.$request->user()?->getAuthIdentifier()));

        RateLimiter::for('payment-callback', fn (Request $request) => Limit::perMinute(
            max(1, (int) config('payment.callback_per_minute')),
        )->by('payment-callback:'.$request->ip()));

        RateLimiter::for('otp-verify', fn (Request $request) => Limit::perMinute(
            max(1, (int) config('otp.verify_per_ip_minute')),
        )->by('otp-verify:'.$request->ip())->response(self::tooManyOtpRequests(...)));
    }

    /**
     * @param  array<string, string>  $headers  Retry-After and the X-RateLimit headers
     */
    private static function tooManyOtpRequests(Request $request, array $headers): JsonResponse
    {
        return response()->json([
            'message' => 'درخواست‌های زیادی از این اتصال آمده است؛ کمی بعد دوباره تلاش کنید.',
            'reason' => 'ip_limit',
            'retry_after' => (int) ($headers['Retry-After'] ?? 60),
        ], 429, $headers);
    }
}
