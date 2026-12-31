<?php

namespace Tests\Feature\Production;

use App\Services\Payments\FakePaymentGateway;
use App\Support\Media\MediaDisks;
use Closure;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesSiteFixture;
use Tests\TestCase;

class CheckProductionCommandTest extends TestCase
{
    use UsesSiteFixture;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        // Media roots point at an empty temp folder: the real public/uploads is never touched.
        $this->dir = sys_get_temp_dir().'/baiku-check-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir.'/uploads');
        File::ensureDirectoryExists($this->dir.'/originals');
        $this->useSiteFixture(); // a complete storefront build in its own temp folder

        $this->app->detectEnvironment(fn () => 'production');
        config([
            'app.debug' => false,
            'app.url' => 'https://baiku-shop.ir',
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.domain' => null,
            'sanctum.stateful' => ['baiku-shop.ir'],
            'logging.default' => 'stack',
            'logging.channels.stack.channels' => ['daily'],
            'logging.channels.daily.level' => 'warning',
            'filesystems.disks.'.MediaDisks::PUBLIC.'.root' => $this->dir.'/uploads',
            'filesystems.disks.'.MediaDisks::ORIGINALS.'.root' => $this->dir.'/originals',
            'sms.driver' => 'kavenegar',
            'sms.kavenegar.api_key' => 'test-key',
            'sms.kavenegar.templates' => ['login' => 'baikulogin', 'order' => 'baikuorder'],
            // Stands in for the real payment gateway, chosen after Enamad (stage 10, decision 7).
            'payment.drivers.gateway-stub' => FakePaymentGateway::class,
            'payment.driver' => 'gateway-stub',
            'payment.hold_minutes' => 15,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function test_safe_production_settings_pass(): void
    {
        $this->artisan('baiku:check-production')
            ->expectsOutputToContain('همهٔ تنظیمات production درست است.')
            ->assertSuccessful();
    }

    /**
     * @return array<string, array{Closure(self): void, string}>
     */
    public static function unsafeSettings(): array
    {
        return [
            'not production' => [fn (self $t) => $t->app->detectEnvironment(fn () => 'local'), 'محیط (APP_ENV)'],
            'debug on' => [fn () => config(['app.debug' => true]), 'حالت دیباگ (APP_DEBUG)'],
            'no app key' => [fn () => config(['app.key' => '']), 'کلید برنامه (APP_KEY)'],
            'http url' => [fn () => config(['app.url' => 'http://baiku-shop.ir']), 'آدرس سایت (APP_URL)'],
            'local url' => [fn () => config(['app.url' => 'https://baiku.test', 'sanctum.stateful' => ['baiku.test']]), 'آدرس سایت (APP_URL)'],
            'cookie without secure' => [fn () => config(['session.secure' => false]), 'SESSION_SECURE_COOKIE'],
            'cookie readable by js' => [fn () => config(['session.http_only' => false]), 'SESSION_HTTP_ONLY'],
            'samesite none' => [fn () => config(['session.same_site' => 'none']), 'SameSite'],
            'shared cookie domain' => [fn () => config(['session.domain' => '.baiku-shop.ir']), 'SESSION_DOMAIN'],
            'no stateful domains' => [fn () => config(['sanctum.stateful' => []]), 'SANCTUM_STATEFUL_DOMAINS'],
            'localhost stateful' => [fn () => config(['sanctum.stateful' => ['baiku-shop.ir', 'localhost:5173']]), 'localhost:5173'],
            'ipv6 loopback stateful' => [fn () => config(['sanctum.stateful' => ['baiku-shop.ir', '::1']]), '::1'],
            'bracketed ipv6 stateful' => [fn () => config(['sanctum.stateful' => ['baiku-shop.ir', '[::1]:8000']]), '[::1]:8000'],
            'stateful misses the host' => [fn () => config(['sanctum.stateful' => ['other-shop.ir']]), 'در آن نیست'],
            'debug log level' => [fn () => config(['logging.channels.daily.level' => 'debug']), 'سطح لاگ (LOG_LEVEL)'],
            'no site build' => [fn (self $t) => config(['site.path' => $t->dir.'/no-site']), 'پوشهٔ build پیدا نشد'],
            'a page is missing' => [fn (self $t) => File::delete($t->siteDir.'/account.html'), 'account.html'],
            'a page is empty' => [fn (self $t) => File::put($t->siteDir.'/product.html', ''), 'product.html'],
            'no scripts in assets' => [fn (self $t) => File::cleanDirectory($t->siteDir.'/assets'), 'فایل JS ندارد'],
            'pages build copied instead' => [fn (self $t) => File::put($t->siteDir.'/index.html', '<script type="module" src="/baiku/assets/main.js"></script>'), 'npm run build:site'],
            'sms log driver' => [fn () => config(['sms.driver' => 'log']), 'سرویس پیامک (SMS_DRIVER)'],
            'sms fake driver' => [fn () => config(['sms.driver' => 'fake']), 'فقط برای توسعه و تست'],
            'sms driver empty' => [fn () => config(['sms.driver' => '']), 'سرویس پیامک واقعی را تنظیم کنید'],
            'sms driver unknown' => [fn () => config(['sms.driver' => 'carrier-pigeon']), 'carrier-pigeon'],
            'kavenegar without a key' => [fn () => config(['sms.kavenegar.api_key' => null]), 'KAVENEGAR_API_KEY خالی است'],
            'kavenegar without a login template' => [fn () => config(['sms.kavenegar.templates.login' => '']), 'KAVENEGAR_LOGIN_TEMPLATE'],
            'kavenegar order template with an underline' => [fn () => config(['sms.kavenegar.templates.order' => 'baiku_order']), 'KAVENEGAR_ORDER_TEMPLATE'],
            'admin numbers without a template' => [fn () => config(['sms.admin_phones' => '09121111111', 'sms.kavenegar.templates.admin_order' => null]), 'KAVENEGAR_ADMIN_ORDER_TEMPLATE'],
            'a mistyped admin number' => [fn () => config(['sms.admin_phones' => '09121111111,0912']), '(به ترتیب نوشتن): 2.'],
            'payment sandbox driver' => [fn () => config(['payment.driver' => 'sandbox']), 'درگاه پرداخت (PAYMENT_DRIVER)'],
            'payment fake driver' => [fn () => config(['payment.driver' => 'fake']), 'پول واقعی نمی‌گیرد'],
            'payment driver empty' => [fn () => config(['payment.driver' => '']), 'درگاه پرداخت واقعی را تنظیم کنید'],
            'payment driver unknown' => [fn () => config(['payment.driver' => 'barter']), 'barter'],
            'payment hold too short' => [fn () => config(['payment.hold_minutes' => 4]), 'کمتر از ۵ دقیقه'],
            'missing upload folder' => [fn (self $t) => config(['filesystems.disks.'.MediaDisks::PUBLIC.'.root' => $t->dir.'/missing']), MediaDisks::PUBLIC],
        ];
    }

    /**
     * @param  Closure(self): void  $break
     */
    #[DataProvider('unsafeSettings')]
    public function test_each_unsafe_setting_fails_the_check(Closure $break, string $expected): void
    {
        $break($this);

        $this->artisan('baiku:check-production')
            ->expectsOutputToContain($expected)
            ->expectsOutputToContain('مورد درست نیست')
            ->assertFailed();
    }

    public function test_admin_numbers_with_their_template_pass_and_are_optional(): void
    {
        config(['sms.admin_phones' => '', 'sms.kavenegar.templates.admin_order' => null]);
        $this->artisan('baiku:check-production')->assertSuccessful();

        config(['sms.admin_phones' => '09121111111,09351111111', 'sms.kavenegar.templates.admin_order' => 'baikuadmin']);
        $this->artisan('baiku:check-production')->assertSuccessful();
    }

    public function test_a_mistyped_admin_number_is_not_printed(): void
    {
        config(['sms.admin_phones' => '091211111119']);

        $this->artisan('baiku:check-production')->doesntExpectOutputToContain('091211111119')->assertFailed();
    }

    public function test_an_unreachable_database_fails_without_printing_connection_details(): void
    {
        $connection = config('database.default');
        config(["database.connections.{$connection}.port" => 1, "database.connections.{$connection}.host" => '127.0.0.1']);
        DB::purge($connection);

        $this->artisan('baiku:check-production')
            ->expectsOutputToContain('وصل نمی‌شود')
            ->doesntExpectOutputToContain((string) config("database.connections.{$connection}.username"))
            ->assertFailed();
    }

    public function test_the_production_template_is_safe_and_lists_every_key(): void
    {
        $template = Dotenv::parse(File::get(base_path('.env.production.example')));
        $development = Dotenv::parse(File::get(base_path('.env.example')));

        $this->assertSame([], array_values(array_diff(array_keys($development), array_keys($template))), 'every .env.example key is in the production template');
        $this->assertSame([], array_values(array_diff(array_keys($template), array_keys($development))), 'and the other way round');

        $this->assertSame('production', $template['APP_ENV']);
        $this->assertSame('false', $template['APP_DEBUG']);
        $this->assertSame('true', $template['SESSION_SECURE_COOKIE']);
        $this->assertSame('true', $template['SESSION_HTTP_ONLY']);
        $this->assertSame('warning', $template['LOG_LEVEL']);
        $this->assertStringStartsWith('https://', $template['APP_URL']);
        $this->assertSame(parse_url($template['APP_URL'], PHP_URL_HOST), $template['SANCTUM_STATEFUL_DOMAINS']);
        $this->assertSame('', $template['APP_KEY'], 'no key committed');
        $this->assertSame('', $template['DB_PASSWORD'], 'no password committed');
        $this->assertSame('', $template['SMS_DRIVER'], 'no development SMS driver in the production template');
        $this->assertSame('', $template['KAVENEGAR_API_KEY'], 'no key committed');
        $this->assertSame('', $template['KAVENEGAR_ADMIN_PHONES'], 'no number committed');
    }

    public function test_the_template_placeholder_host_fails_until_it_is_replaced(): void
    {
        $template = Dotenv::parse(File::get(base_path('.env.production.example')));
        config(['app.url' => $template['APP_URL'], 'sanctum.stateful' => explode(',', $template['SANCTUM_STATEFUL_DOMAINS'])]);

        $this->artisan('baiku:check-production')
            ->expectsOutputToContain('host واقعی سایت نیست')
            ->assertFailed();
    }
}
