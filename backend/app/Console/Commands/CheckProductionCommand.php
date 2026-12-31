<?php

namespace App\Console\Commands;

use App\Services\Sms\AdminPhones;
use App\Support\Media\MediaDisks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Release checklist for the production settings (stage 8-1, B-7-4 and B-7-5).
 *
 * Reads the effective configuration (so it also works after config:cache), prints one line
 * per rule and exits with 1 if any rule fails. It changes nothing. Run it on the server
 * after every .env change and before opening the site (docs/deploy.md, stage 8-5).
 */
class CheckProductionCommand extends Command
{
    protected $signature = 'baiku:check-production';

    protected $description = 'Check that the production settings are safe (debug off, HTTPS, secure cookies, real host, writable folders, storefront build, SMS driver, payment gateway)';

    /** Hosts that only exist on a developer machine, or the template's placeholder. */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]', '0.0.0.0'];

    private const LOCAL_SUFFIXES = ['.test', '.local', '.localhost', '.example', '.invalid'];

    public function handle(): int
    {
        $failed = 0;

        foreach ($this->checks() as $label => $problem) {
            if ($problem === null) {
                $this->line("  <info>✓</info> {$label}");

                continue;
            }

            $failed++;
            $this->line("  <error>✗</error> {$label}: {$problem}");
        }

        $this->newLine();

        if ($failed > 0) {
            $this->error("{$failed} مورد درست نیست. پیش از انتشار اصلاحشان کنید.");

            return self::FAILURE;
        }

        $this->info('همهٔ تنظیمات production درست است.');

        return self::SUCCESS;
    }

    /**
     * @return array<string, string|null> label => problem (null when the rule holds)
     */
    private function checks(): array
    {
        $appHost = $this->host((string) config('app.url'));

        return [
            'محیط (APP_ENV)' => app()->isProduction() ? null : 'باید production باشد، الان «'.app()->environment().'» است.',
            'حالت دیباگ (APP_DEBUG)' => config('app.debug') ? 'روشن است؛ پیام خطا مسیر فایل‌ها و جزئیات کد را نشان می‌دهد.' : null,
            'کلید برنامه (APP_KEY)' => blank(config('app.key')) ? 'خالی است؛ php artisan key:generate را اجرا کنید.' : null,
            'آدرس سایت (APP_URL)' => $this->appUrlProblem((string) config('app.url'), $appHost),
            'کوکی session فقط با HTTPS (SESSION_SECURE_COOKIE)' => config('session.secure') === true ? null : 'باید true باشد.',
            'کوکی session دور از JavaScript (SESSION_HTTP_ONLY)' => config('session.http_only') === true ? null : 'باید true باشد.',
            'SameSite کوکی session' => in_array(strtolower((string) config('session.same_site')), ['lax', 'strict'], true) ? null : 'باید lax یا strict باشد.',
            'دامنهٔ کوکی (SESSION_DOMAIN)' => blank(config('session.domain')) ? null : 'باید خالی بماند تا کوکی فقط برای همین host باشد.',
            'دامنه‌های ورود SPA (SANCTUM_STATEFUL_DOMAINS)' => $this->statefulProblem($appHost),
            'سطح لاگ (LOG_LEVEL)' => $this->logLevelProblem(),
            'اتصال دیتابیس' => $this->databaseProblem(),
            'پوشه‌های نوشتنی' => $this->writableProblem(),
            'build فروشگاه (npm run build:site)' => $this->siteBuildProblem(),
            'سرویس پیامک (SMS_DRIVER)' => $this->smsProblem(),
            'درگاه پرداخت (PAYMENT_DRIVER)' => $this->paymentProblem(),
        ];
    }

    private function appUrlProblem(string $url, ?string $host): ?string
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            return 'باید با https:// شروع شود.';
        }

        if ($host === null || $this->isLocalOrPlaceholder($host)) {
            return 'host واقعی سایت نیست ('.($host ?? 'خالی').').';
        }

        return null;
    }

    private function statefulProblem(?string $appHost): ?string
    {
        $domains = array_values(array_filter(array_map(
            fn ($domain) => strtolower(trim((string) $domain)),
            (array) config('sanctum.stateful', []),
        )));

        if ($domains === []) {
            return 'خالی است؛ ورود مشتری کار نمی‌کند.';
        }

        $local = array_filter($domains, fn (string $domain) => $this->isLocalOrPlaceholder($this->hostOf($domain)));

        if ($local !== []) {
            return 'host محلی یا نمونه دارد: '.implode('، ', $local).'.';
        }

        if ($appHost !== null && ! in_array($appHost, array_map($this->hostOf(...), $domains), true)) {
            return "host آدرس سایت ({$appHost}) در آن نیست.";
        }

        return null;
    }

    private function logLevelProblem(): ?string
    {
        $default = (string) config('logging.default');
        $channels = config("logging.channels.{$default}.driver") === 'stack'
            ? (array) config("logging.channels.{$default}.channels", [])
            : [$default];

        foreach ($channels as $channel) {
            if (strtolower((string) config("logging.channels.{$channel}.level", 'debug')) === 'debug') {
                return "کانال «{$channel}» روی debug است؛ warning یا بالاتر بگذارید.";
            }
        }

        return null;
    }

    private function databaseProblem(): ?string
    {
        try {
            DB::connection()->getPdo();
        } catch (Throwable) {
            // The exception text can carry the host and user name; keep it out of the output.
            return 'وصل نمی‌شود؛ تنظیمات DB_* را بررسی کنید.';
        }

        return null;
    }

    private function writableProblem(): ?string
    {
        $paths = [
            'storage' => storage_path(),
            'bootstrap/cache' => base_path('bootstrap/cache'),
            MediaDisks::PUBLIC => (string) config('filesystems.disks.'.MediaDisks::PUBLIC.'.root'),
            MediaDisks::ORIGINALS => (string) config('filesystems.disks.'.MediaDisks::ORIGINALS.'.root'),
        ];

        $blocked = array_keys(array_filter($paths, fn (string $path) => $path === '' || ! is_dir($path) || ! is_writable($path)));

        return $blocked === [] ? null : 'این پوشه‌ها وجود ندارند یا نوشتنی نیستند: '.implode('، ', $blocked).'.';
    }

    /**
     * The storefront pages Laravel serves (config/site.php, stage 8-3). Without them every
     * shop page answers 503, so a release must not go live before `npm run build:site`.
     */
    private function siteBuildProblem(): ?string
    {
        $dir = rtrim((string) config('site.path'), '/');

        if ($dir === '' || ! is_dir($dir)) {
            return 'پوشهٔ build پیدا نشد؛ npm run build:site را اجرا کنید.';
        }

        $missing = array_values(array_filter(
            array_unique(array_values((array) config('site.pages'))),
            fn (string $file) => ! is_file("{$dir}/{$file}") || filesize("{$dir}/{$file}") === 0,
        ));

        if ($missing !== []) {
            return 'این صفحه‌ها نیستند یا خالی‌اند: '.implode('، ', $missing).'.';
        }

        if (glob("{$dir}/assets/*.js") === []) {
            return 'پوشهٔ assets فایل JS ندارد؛ build ناقص است.';
        }

        // The GitHub Pages build (npm run build, base /baiku/) looks complete but loads nothing here.
        if (! str_contains((string) file_get_contents("{$dir}/index.html"), '/site/assets/')) {
            return 'index.html با base درست (/site/) ساخته نشده؛ npm run build:site را اجرا کنید، نه npm run build.';
        }

        return null;
    }

    /**
     * Customers log in with an SMS code (stage 9): a driver that never delivers (log, fake)
     * or an unknown one means nobody can log in on the live site.
     */
    private function smsProblem(): ?string
    {
        $driver = (string) config('sms.driver');

        if ($driver === '') {
            return 'خالی است؛ سرویس پیامک واقعی را تنظیم کنید.';
        }

        if (in_array($driver, (array) config('sms.development_drivers'), true)) {
            return "«{$driver}» پیامکی نمی‌فرستد و فقط برای توسعه و تست است؛ مشتری‌ها نمی‌توانند وارد شوند.";
        }

        if (! is_string(config("sms.drivers.{$driver}"))) {
            return "درایور «{$driver}» در config/sms.php تعریف نشده است.";
        }

        return $driver === 'kavenegar' ? $this->kavenegarProblem() : null;
    }

    private function kavenegarProblem(): ?string
    {
        if (trim((string) config('sms.kavenegar.api_key')) === '') {
            return 'KAVENEGAR_API_KEY خالی است.';
        }

        $templates = ['login' => 'KAVENEGAR_LOGIN_TEMPLATE', 'order' => 'KAVENEGAR_ORDER_TEMPLATE'];
        $admins = AdminPhones::fromConfig();

        if ($admins->invalid !== []) {
            return 'در KAVENEGAR_ADMIN_PHONES این موردها شمارهٔ موبایل درستی نیستند (به ترتیب نوشتن): '.implode('، ', $admins->invalid).'.';
        }

        // No admin numbers: that SMS is off, so its template is not needed.
        if ($admins->valid !== []) {
            $templates['admin_order'] = 'KAVENEGAR_ADMIN_ORDER_TEMPLATE';
        }

        foreach ($templates as $template => $key) {
            if (preg_match('/^[A-Za-z0-9-]+\z/', (string) config("sms.kavenegar.templates.{$template}")) !== 1) {
                return "{$key} خالی یا نادرست است؛ نام الگو انگلیسی و بدون فاصله و «_» است.";
            }
        }

        return null;
    }

    private function paymentProblem(): ?string
    {
        $driver = (string) config('payment.driver');

        if ($driver === '') {
            return 'خالی است؛ درگاه پرداخت واقعی را تنظیم کنید.';
        }

        if (in_array($driver, (array) config('payment.development_drivers'), true)) {
            return "«{$driver}» پول واقعی نمی‌گیرد و فقط برای توسعه و تست است؛ سفارش‌ها پرداخت نمی‌شوند.";
        }

        if (! is_string(config("payment.drivers.{$driver}"))) {
            return "درایور «{$driver}» در config/payment.php تعریف نشده است.";
        }

        if ((int) config('payment.hold_minutes') < 5) {
            return 'PAYMENT_HOLD_MINUTES کمتر از ۵ دقیقه است؛ مشتری فرصت پرداخت ندارد.';
        }

        return null;
    }

    private function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /** "shop.ir:8443" or "shop.ir" -> "shop.ir" (Sanctum entries have no scheme). */
    private function hostOf(string $domain): string
    {
        // A bare IPv6 address ("::1") has no brackets; parse_url would read it as host ":".
        if (substr_count($domain, ':') > 1 && ! str_starts_with($domain, '[')) {
            return $domain;
        }

        return $this->host('https://'.$domain) ?? $domain;
    }

    private function isLocalOrPlaceholder(string $host): bool
    {
        $host = strtolower($host);

        if (in_array($host, self::LOCAL_HOSTS, true) || $host === 'example.com' || str_ends_with($host, '.example.com')) {
            return true;
        }

        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }
}
