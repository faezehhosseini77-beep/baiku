# راهنمای انتشار BAIKU (Laravel + فروشگاه)

این راهنما مستقل از هاست نوشته شده است. انتخاب هاست، دامنه، روش پرداخت (D7) و
پیامک (D2) در مرحله‌ی ۸-۶ انجام می‌شود و هر جا در زیر `shop.example.ir` آمده باید
با دامنه‌ی واقعی عوض شود.

## ۱. شکل کلی

- یک دامنه، یک origin: فروشگاه، API، پنل مدیریت و تصاویر همه زیر `https://shop.example.ir`.
  ورود مشتری (Sanctum با کوکی) و پنل از همین برمی‌آیند؛ CORS لازم نیست.
- ریشه‌ی وب‌سرور (document root) فقط `backend/public` است، هرگز ریشه‌ی مخزن یا `backend`.
- صفحه‌های فروشگاه را Laravel با فهرست سفید سرو می‌کند (`config/site.php`):
  `/`، `/index.html`، `/tires.html` و ... ، `/account.html`، و `/product/{slug}`.
  وب‌سرور فقط فایل‌های ایستا را مستقیم می‌دهد:

| مسیر | چه کسی جواب می‌دهد |
|---|---|
| `/site/assets/*` | وب‌سرور (JS/CSS/تصاویر hash‌دار، خروجی `npm run build:site`) |
| `/uploads/*` | وب‌سرور (فقط WebP بازسازی‌شده‌ی تصاویر محصول) |
| `/css/filament/*`، `/js/filament/*`، `/fonts/*` | وب‌سرور (فایل‌های پنل) |
| `/site/*.html` | **هیچ‌کس: در وب‌سرور ۴۰۴ شود** (بخش ۶) |
| بقیه | `public/index.php` (Laravel) |

- مسیرهای رزروشده که صفحه‌ی فروشگاه نیستند: `/admin`، `/livewire-*`، `/filament`،
  `/api`، `/sanctum`، `/up`، `/uploads`، `/site`.
- سلامت: `GET /api/v1/health` ← `200 {"status":"ok","database":"ok"}` یا `503` وقتی
  دیتابیس در دسترس نیست. برای مانیتورینگ همین را بزنید (محدودیت ۳۰۰ درخواست در دقیقه
  برای هر IP). `/up` فقط زنده بودن PHP را نشان می‌دهد.
- صف لازم نیست: تبدیل تصاویر و ارسال پیامک هنگام همان درخواست انجام می‌شود (B-9، مرحله‌ی ۹).
- **cron لازم است** (از مرحله‌ی ۹-۷): یک خط `schedule:run` هر دقیقه (بخش ۴، گام ۵). فعلاً
  تنها کار زمان‌بندی‌شده پاک کردن کدهای پیامکی قدیمی است (`model:prune` برای `OtpCode`، هر روز
  ساعت ۳:۳۰ به وقت تهران)، تا شماره‌ها و IPها بیش از `OTP_KEEP_DAYS` روز (پیش‌فرض ۷) نمانند.
  فهرست کارها: `php artisan schedule:list`.

## ۲. حداقل‌های هاست

| مورد | حداقل |
|---|---|
| PHP | 8.4 یا 8.5 (CI روی هر دو اجرا می‌شود)، با PHP-FPM |
| افزونه‌های PHP | `pdo_mysql`، `mbstring`، `intl`، `gd` **با پشتیبانی WebP**، `exif`، `fileinfo`، `bcmath`، `zip`، `openssl`، `tokenizer`، `xml`، `ctype`، `curl` |
| MySQL | 8.4 (همان نسخه‌ی CI)، `utf8mb4`؛ کاربر جدا برای برنامه فقط روی دیتابیس `baiku` |
| وب‌سرور | Nginx یا Apache با HTTPS (گواهی معتبر، مثلاً Let's Encrypt) |
| Composer | 2.x روی سرور |
| Node.js | 22 (`^20.19` یا `>=22.12` برای Vite 8): فقط روی ماشین build؛ روی سرور لازم نیست اگر خروجی را آپلود کنید |
| دسترسی | SSH، و امکان اجرای `php artisan` |
| حجم آپلود | `upload_max_filesize` و `post_max_size` ≥ `8M`، Nginx: `client_max_body_size 8m` (عکس محصول حداکثر ۵MB است) |
| حافظه | `memory_limit` ≥ `256M` (تبدیل تصویر با GD) |
| دیسک | جای کد، دو نسخه‌ی قبلی، `storage/app/media-originals` (عکس‌های اصلی)، `public/uploads` و نسخه‌های پشتیبان دیتابیس |

اجرای `php -r 'var_dump(gd_info()["WebP Support"]);'` روی سرور باید `true` بدهد.

## ۳. چیدمان پوشه‌ها روی سرور

هر انتشار یک پوشه‌ی جدا است و `current` به نسخه‌ی فعال اشاره می‌کند؛ rollback یعنی
عوض کردن همین پیوند. چیزهایی که باید بین نسخه‌ها بمانند در `shared` هستند:

```
/var/www/baiku/
  releases/2026-12-20-1530/        ← یک نسخه (کل مخزن)
  current -> releases/2026-12-20-1530
  shared/
    .env                            ← فقط این‌جا، chmod 640، مالک: کاربر deploy، گروه: کاربر وب‌سرور
    storage/                        ← کل backend/storage (لاگ، session فایل، media-originals)
    uploads/                        ← backend/public/uploads
  backups/                          ← خروجی mysqldump
```

ریشه‌ی وب‌سرور: `/var/www/baiku/current/backend/public`.

در هر نسخه‌ی جدید این پیوندها ساخته می‌شوند:

```bash
ln -sfn /var/www/baiku/shared/.env     backend/.env
rm -rf backend/storage   && ln -sfn /var/www/baiku/shared/storage backend/storage
rm -rf backend/public/uploads && ln -sfn /var/www/baiku/shared/uploads backend/public/uploads
```

بار اول `shared/storage` را از `backend/storage` یک نسخه کپی کنید تا زیرپوشه‌ها
(`app`، `framework/{cache,sessions,views}`، `logs`) وجود داشته باشند.

## ۴. نخستین راه‌اندازی (یک بار)

1. دیتابیس و کاربر:
   ```sql
   CREATE DATABASE baiku CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'baiku_app'@'localhost' IDENTIFIED BY '...';
   GRANT ALL PRIVILEGES ON baiku.* TO 'baiku_app'@'localhost';
   ```
   رمز را مستقیم در کنسول MySQL وارد کنید، نه در فایل یا history شل.
2. `.env`: از `backend/.env.production.example` کپی کنید و `APP_URL`،
   `SANCTUM_STATEFUL_DOMAINS` (فقط host، بدون https)، `DB_PASSWORD`، `SMS_DRIVER` (سرویس
   پیامک واقعی)، `PAYMENT_DRIVER` (درگاه پرداخت واقعی) و در صورت نیاز `TRUSTED_PROXIES` را پر کنید. سپس `php artisan key:generate`.
   `APP_KEY` را جایی امن نگه دارید: بدون آن sessionها و داده‌ی رمزشده باز نمی‌شوند.
3. یک انتشار کامل طبق بخش ۵ (در اولین بار مرحله‌ی پشتیبان دیتابیس خالی است).
4. ساخت حساب مدیر (فقط تعاملی؛ رمز را خودِ دستور می‌پرسد و در history نمی‌ماند):
   ```bash
   php artisan baiku:create-admin
   php artisan baiku:create-admin --staff   # در صورت نیاز، کارمند انبار
   ```
5. cron زمان‌بند لاراول، با **کاربر وب‌سرور** (همان که در `storage` می‌نویسد، مثلاً `www-data`)
   تا فایل‌های لاگ و cache مالک درست داشته باشند:
   ```bash
   sudo crontab -u www-data -e
   ```
   و این یک خط (مسیر `current`، تا بعد از هر انتشار نسخه‌ی جدید اجرا شود):
   ```cron
   * * * * * cd /var/www/baiku/current/backend && php artisan schedule:run >> /dev/null 2>&1
   ```
   بررسی: `php artisan schedule:list` باید `model:prune --model='App\Models\OtpCode'` را با
   `30 3 * * *` نشان دهد. فردای راه‌اندازی، کم شدن ردیف‌های قدیمی جدول `otp_codes` را ببینید.
   در حالت `php artisan down` هم زمان‌بند کاری اجرا نمی‌کند، که برای این کار درست است.
6. داده‌ی نمایشی (`CatalogSeeder`) را روی production اجرا **نکنید**؛ محصولات واقعی از پنل وارد می‌شوند.

## ۵. ترتیب انتشار

همه‌ی دستورهای `artisan` از پوشه‌ی `backend` نسخه‌ی جدید اجرا می‌شوند، مگر خلافش گفته شود.

1. **دریافت کد** در پوشه‌ی تازه:
   ```bash
   cd /var/www/baiku/releases
   git clone --depth 1 --branch main https://github.com/<owner>/baiku.git 2026-12-20-1530
   ```
2. **پیوندهای shared** (بخش ۳).
3. **وابستگی‌های PHP** (بدون بسته‌های توسعه؛ `filament:upgrade` فایل‌های پنل را منتشر می‌کند):
   ```bash
   composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
   ```
4. **ساخت فروشگاه** (در ریشه‌ی مخزن):
   ```bash
   npm ci
   npm run build:site        # خروجی: backend/public/site (base = /site/)
   ```
   اگر Node روی سرور نیست، همین دو دستور را روی ماشین build با همان commit اجرا کنید
   و پوشه‌ی `backend/public/site` را به همان مسیر نسخه‌ی جدید آپلود کنید.
   `npm run build` (خروجی `dist/` برای GitHub Pages) این‌جا به کار نمی‌آید.
5. **پشتیبان دیتابیس، پیش از هر migrate**:
   ```bash
   mysqldump --single-transaction --routines --triggers --no-tablespaces \
     -u baiku_app -p baiku | gzip > /var/www/baiku/backups/baiku-$(date +%F-%H%M).sql.gz
   ```
   رمز را خودِ `mysqldump` می‌پرسد (یا از `~/.my.cnf` با chmod 600 می‌خواند).
   بررسی کنید فایل خالی نباشد (`gunzip -c ... | tail -1` باید `-- Dump completed` بدهد).
6. **حالت تعمیر** روی نسخه‌ی فعلی (اگر migration دارد):
   ```bash
   php /var/www/baiku/current/backend/artisan down --retry=60
   ```
7. **migration**:
   ```bash
   php artisan migrate --force
   ```
8. **cacheها** (بعد از هر تغییر `.env` هم دوباره):
   ```bash
   php artisan optimize          # config، route، view و event
   php artisan filament:optimize # کامپوننت‌ها و آیکون‌های پنل
   ```
9. **دسترسی پوشه‌ها**: کاربر وب‌سرور (مثلاً `www-data`) فقط روی این‌ها حق نوشتن دارد:
   ```bash
   chgrp -R www-data /var/www/baiku/shared/storage /var/www/baiku/shared/uploads backend/bootstrap/cache
   chmod -R ug+rwX,o-rwx /var/www/baiku/shared/storage /var/www/baiku/shared/uploads backend/bootstrap/cache
   ```
   بقیه‌ی کد برای وب‌سرور فقط‌خواندنی است. `.env` را وب‌سرور نمی‌نویسد.
10. **بررسی پیش از فعال‌سازی**:
    ```bash
    php artisan baiku:check-production
    ```
    باید هر ۱۵ مورد سبز و کد خروج ۰ باشد (APP_ENV و APP_DEBUG، APP_KEY، آدرس https با
    دامنه‌ی واقعی، تنظیمات کوکی session، SANCTUM_STATEFUL_DOMAINS، سطح لاگ، اتصال دیتابیس،
    پوشه‌های نوشتنی، build فروشگاه، سرویس پیامک و درگاه پرداخت). در غیر این صورت فعال نکنید.
    مورد سرویس پیامک تا وقتی `SMS_DRIVER` خالی، `log` یا `fake` است شکست می‌خورد: این دو
    درایور پیامکی نمی‌فرستند و مشتری‌ها بدون کد نمی‌توانند وارد شوند (سرویس واقعی: D2).
    مورد درگاه پرداخت تا وقتی `PAYMENT_DRIVER` خالی، `sandbox` یا `fake` است، یا
    `PAYMENT_HOLD_MINUTES` کمتر از ۵ است، شکست می‌خورد: این دو درایور پول واقعی نمی‌گیرند
    (درگاه واقعی بعد از اینماد انتخاب می‌شود؛ مرحله‌ی ۱۰).
    مورد build فروشگاه می‌سنجد که همه‌ی صفحه‌های `config/site.php` در `public/site` باشند و
    خالی نباشند، `public/site/assets` فایل JS داشته باشد، و `index.html` با base درست
    (`/site/`) ساخته شده باشد؛ یعنی خروجی `npm run build` (برای GitHub Pages، base `/baiku/`)
    به‌جای آن کپی نشده باشد. بدون build درست، صفحه‌های فروشگاه `503` می‌دهند یا خالی می‌مانند.
11. **فعال‌سازی** (اتمی):
    ```bash
    ln -sfn /var/www/baiku/releases/2026-12-20-1530 /var/www/baiku/current.tmp
    mv -T /var/www/baiku/current.tmp /var/www/baiku/current
    sudo systemctl reload php8.5-fpm   # پاک شدن OPcache نسخه‌ی قبلی
    php /var/www/baiku/current/backend/artisan up
    ```
12. **آزمون دود** (smoke test):
    ```bash
    curl -fsS https://shop.example.ir/api/v1/health
    curl -sI https://shop.example.ir/ | grep -iE '^(HTTP|cache-control|x-content-type-options)'
    curl -sI https://shop.example.ir/site/index.html | head -1          # باید 404
    curl -sI http://shop.example.ir/ | grep -i '^location'               # باید https://
    ```
    و در مرورگر: صفحه‌ی اصلی، یک محصول (`/product/...`)، سبد، ورود به پنل.
13. **پاک‌سازی**: فقط دو نسخه‌ی آخر در `releases` و نسخه‌های پشتیبان ۳۰ روز اخیر را نگه دارید.

## ۶. وب‌سرور

### Nginx

```nginx
# /etc/nginx/snippets/baiku-security-headers.conf
# همان هدرهای SecurityHeaders لاراول، برای فایل‌هایی که PHP نمی‌بیند.
add_header X-Content-Type-Options "nosniff" always;
add_header Referrer-Policy "strict-origin-when-cross-origin" always;
add_header X-Frame-Options "SAMEORIGIN" always;
```

```nginx
server {
    listen 80;
    server_name shop.example.ir;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    http2 on;
    server_name shop.example.ir;
    # ssl_certificate ...; ssl_certificate_key ...;

    root /var/www/baiku/current/backend/public;
    index index.php;
    charset utf-8;
    client_max_body_size 8m;
    server_tokens off;

    # فایل‌ها و پوشه‌های پنهان (.env، .git و ...) هرگز
    location ~ /\.(?!well-known) { deny all; return 404; }

    # فایل‌های build فروشگاه: نام hash‌دار، cache یک‌ساله
    location ^~ /site/assets/ {
        include snippets/baiku-security-headers.conf;
        add_header Cache-Control "public, max-age=31536000, immutable" always;
        try_files $uri =404;
        access_log off;
    }
    # بقیه‌ی /site/، از جمله نسخه‌ی خام صفحه‌ها (/site/index.html و ...): ۴۰۴.
    # صفحه‌ها فقط از مسیرهای Laravel (/، /tires.html، /product/...) با فهرست سفید و هدرها سرو می‌شوند.
    location ^~ /site/ { return 404; }

    # تصاویر محصول (WebP بازسازی‌شده)؛ هیچ اسکریپتی این‌جا اجرا نمی‌شود
    location ^~ /uploads/ {
        include snippets/baiku-security-headers.conf;
        add_header Cache-Control "public, max-age=86400" always;
        try_files $uri =404;
        location ~ (\.php$|/\.) { return 404; }
    }

    # فایل‌های پنل Filament
    location ~ ^/(css|js|fonts)/ {
        include snippets/baiku-security-headers.conf;
        add_header Cache-Control "public, max-age=604800" always;
        try_files $uri =404;
    }

    location = /favicon.ico { include snippets/baiku-security-headers.conf; access_log off; log_not_found off; }
    location = /robots.txt  { include snippets/baiku-security-headers.conf; access_log off; log_not_found off; }

    location / {
        try_files $uri /index.php?$query_string;
    }

    # فقط index.php اجرا می‌شود
    location = /index.php {
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ \.php$ { return 404; }
}
```

نکته‌ها:
- هدرهای امنیتی فقط در locationهای ایستا آمده‌اند، نه در سطح `server`: پاسخ‌های PHP این هدرها
  را از middleware لاراول می‌گیرند و تکرارشان هدر دوتایی می‌سازد. در Nginx یک `add_header`
  درون location همه‌ی `add_header`های سطح بالاتر را خنثی می‌کند؛ برای همین snippet در هر
  location جدا include شده است.
- `$realpath_root` لازم است تا بعد از عوض شدن پیوند `current`، PHP-FPM فایل نسخه‌ی جدید را ببیند.
- CSP و HSTS هنوز اضافه نشده‌اند (تصمیم ۸). HSTS را بعد از چند روز کار پایدار روی https با
  `max-age` کوتاه شروع کنید.
- اگر پشت load balancer یا CDN هستید، `TRUSTED_PROXIES` را در `.env` با آدرس‌های آن پر کنید،
  وگرنه ForceHttps درخواست‌ها را http می‌بیند و محدودیت‌ها همه‌ی کاربران را یک IP می‌شمارند.

### Apache (اگر هاست Nginx ندارد)

`AllowOverride All` روی `backend/public` لازم است تا `.htaccess` لاراول کار کند. این‌ها را
به VirtualHost (یا بالای `.htaccess`) اضافه کنید:

```apache
<IfModule mod_headers.c>
    <LocationMatch "^/(site/assets|uploads|css/filament|js/filament|fonts)/">
        Header always set X-Content-Type-Options "nosniff"
        Header always set Referrer-Policy "strict-origin-when-cross-origin"
        Header always set X-Frame-Options "SAMEORIGIN"
    </LocationMatch>
    <LocationMatch "^/site/assets/">
        Header always set Cache-Control "public, max-age=31536000, immutable"
    </LocationMatch>
</IfModule>

RedirectMatch 404 "^/site/(?!assets/).*"
RedirectMatch 404 "/\.(?!well-known)"

<Directory /var/www/baiku/current/backend/public/uploads>
    Options -Indexes -ExecCGI
    <FilesMatch "\.(php|phar|phtml)$">
        Require all denied
    </FilesMatch>
</Directory>
```

## ۷. Rollback

**فقط کد عوض شده (بدون migration):**
```bash
ln -sfn /var/www/baiku/releases/<نسخه‌ی قبلی> /var/www/baiku/current.tmp
mv -T /var/www/baiku/current.tmp /var/www/baiku/current
sudo systemctl reload php8.5-fpm
```
cacheهای نسخه‌ی قبلی همراه خودش در `bootstrap/cache` هستند. اگر `.env` هم عوض شده بود،
پس از برگرداندن آن `php artisan optimize` را در نسخه‌ی قبلی دوباره اجرا کنید.

**migration هم اجرا شده بود:**
1. `php artisan down` روی نسخه‌ی فعلی.
2. اگر migrationهای جدید فقط جدول یا ستون **اضافه** کرده‌اند، معمولاً برگرداندن کد کافی است
   و دیتابیس می‌تواند بماند. در غیر این صورت:
3. `php artisan migrate:rollback --step=<تعداد migrationهای همین انتشار> --force` از نسخه‌ی
   **جدید** (که فایل migrationها را دارد)، پیش از برگرداندن پیوند؛
   یا اگر `down()` امن نیست، بازگردانی نسخه‌ی پشتیبان همان انتشار:
   ```bash
   gunzip -c /var/www/baiku/backups/baiku-<زمان>.sql.gz | mysql -u baiku_app -p baiku
   ```
   ⚠️ بازگردانی پشتیبان سفارش‌ها و تغییرات موجودی بعد از زمان پشتیبان را پاک می‌کند؛ پیش از
   آن از وضعیت فعلی هم یک پشتیبان جدا بگیرید تا سفارش‌های این فاصله دستی منتقل شوند.
4. برگرداندن پیوند `current` (بالا)، reload PHP-FPM، `php artisan up`، آزمون دود.

## ۸. پس از انتشار

- `storage/logs/laravel-*.log` (روزانه، سطح warning به بالا) را مرور کنید.
- `GET /api/v1/health` را در مانیتورینگ هر دقیقه بزنید؛ `503` یعنی دیتابیس.
- cron زمان‌بند (بخش ۴، گام ۵) پس از هر جابه‌جایی سرور یا تغییر کاربر دوباره بررسی شود؛
  اگر اجرا نشود، کدهای پیامکی قدیمی پاک نمی‌شوند (محدودیت‌ها همچنان درست کار می‌کنند).
- پشتیبان دیتابیس روزانه (cron سیستم، همان دستور بخش ۵) و پشتیبان هفتگی
  `shared/storage/app/media-originals` و `shared/uploads`.
- `php artisan baiku:check-production` را پس از هر تغییر `.env` اجرا کنید.
- آزمون کارایی ۱۰ هزار محصول دستی است و روی production اجرا نمی‌شود.

## ۹. GitHub Pages

`.github/workflows/deploy.yml` از مرحله‌ی ۸ فقط دستی است (`workflow_dispatch`) و با push به
`main` اجرا نمی‌شود. نسخه‌ی Pages بک‌اند ندارد و برای فروشگاه واقعی به کار نمی‌آید؛ فقط برای
یک نسخه‌ی نمایشی آگاهانه، از تب Actions اجرا شود.
