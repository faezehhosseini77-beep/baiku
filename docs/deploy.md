# راهنمای انتشار BAIKU روی baikucyclet.com

این راهنما برای همین سرور نوشته شده است: Ubuntu 24.04، Nginx 1.24، PHP 8.4-FPM، MySQL 8.0،
Node.js 22 و گواهی Let's Encrypt (Certbot). کد در `/var/www/baiku` است.

| چه چیزی | آدرس |
|---|---|
| فروشگاه | `https://baikucyclet.com` |
| **ورود به پنل مدیریت** | **`https://baikucyclet.com/admin/login`** |
| سلامت سایت | `https://baikucyclet.com/api/v1/health` |

- برای آوردن مرحله‌ی ۱۰ روی سرور (بار اول با این چیدمان): **بخش ۲**، از اول تا آخر.
- برای به‌روزرسانی‌های بعدی: بخش ۵.

## ۱. شکل کلی

- همه‌چیز روی یک دامنه است: فروشگاه، API، پنل و تصاویر. ریشه‌ی Nginx فقط
  **`/var/www/baiku/backend/public`** است، نه `dist`، نه `backend` و نه ریشه‌ی مخزن.
- صفحه‌های فروشگاه را Laravel از خروجی `npm run build:site` سرو می‌کند (`backend/config/site.php`).

| مسیر | چه کسی جواب می‌دهد |
|---|---|
| `/site/assets/*` | Nginx (JS، CSS و تصاویر فروشگاه) |
| `/uploads/*` | Nginx (تصاویر محصول) |
| `/css/*`، `/js/*`، `/fonts/*` | Nginx (فایل‌های پنل) |
| `/site/*.html` | هیچ‌کس: ۴۰۴ |
| بقیه، از جمله `/product/*`، `/payments/*`، `/admin`، `/api` | Laravel |

### کدام build؟

| دستور | خروجی | کاربرد |
|---|---|---|
| **`npm run build:site`** | `backend/public/site` با base برابر `/site/` | **همین سرور** |
| `npm run build` | `dist/` با base برابر `/baiku/` | فقط نسخه‌ی نمایشی GitHub Pages |

مقدار `base: '/baiku/'` در `vite.config.js` برای GitHub Pages است؛ برای همین build معمولی روی
دامنه CSS و JS را پیدا نمی‌کرد. `build:site` خودش base درست را می‌گذارد، پس دیگر نه به
`npx vite build --base=/` نیازی هست و نه به تغییر `vite.config.js`.

## ۲. آوردن مرحله‌ی ۱۰ روی سرور

پیش‌نیاز: PR مرحله‌ی ۱۰ روی `main` مرج شده باشد. دستورها را به ترتیب و با کاربری که مالک
`/var/www/baiku` است اجرا کنید. اگر دستوری خطا داد، ادامه ندهید.

دستورهای `artisan` با `sudo -u www-data` اجرا می‌شوند تا فایل‌های لاگ و cache مال کاربر PHP-FPM
باشند؛ وگرنه سایت بعداً نمی‌تواند در آن‌ها بنویسد و خطای ۵۰۰ می‌دهد.

### ۲-۱. بررسی اولیه

```bash
cd /var/www/baiku
git status --short          # باید خالی باشد
git branch --show-current   # باید main باشد
php -v | head -1            # باید 8.4.1 یا بالاتر باشد
node -v                     # باید 22.12 یا بالاتر باشد
php -r 'foreach (["pdo_mysql","mbstring","intl","gd","exif","fileinfo","bcmath","zip","openssl","tokenizer","xml","ctype","curl"] as $e) if (!extension_loaded($e)) echo "کم است: $e\n"; var_dump(gd_info()["WebP Support"]);'
```

خط آخر باید فقط `bool(true)` بدهد. افزونه‌ی کم را با `sudo apt install php8.4-<نام>` نصب کنید
(برای `pdo_mysql` بسته‌ی `php8.4-mysql`).

سپس مطمئن شوید هیچ سفارشی با «پرداخت در محل» نیست (نام دیتابیس این‌جا `baiku` فرض شده است):

```bash
sudo mysql baiku -e "SELECT COUNT(*) FROM orders WHERE payment_method = 'cash_on_delivery';"
```

باید `0` باشد. اگر نبود، مایگریشن مرحله‌ی ۱۰ عمداً متوقف می‌شود و چیزی را تغییر نمی‌دهد؛ اول
تکلیف آن سفارش‌ها باید روشن شود.

### ۲-۲. پشتیبان

```bash
sudo install -d -m 700 /var/backups/baiku
sudo bash -c 'set -o pipefail; mysqldump --single-transaction --routines --triggers --no-tablespaces baiku | gzip > /var/backups/baiku/before-stage-10.sql.gz'
sudo bash -c 'gunzip -c /var/backups/baiku/before-stage-10.sql.gz | tail -1'   # باید Dump completed بدهد
sudo cp -p backend/.env /var/backups/baiku/env-before-stage-10
git rev-parse HEAD | sudo tee /var/backups/baiku/commit-before-stage-10
```

### ۲-۳. دسترسی پوشه‌ها

کاربر PHP-FPM فقط در این سه پوشه می‌نویسد. بقیه‌ی کد برایش فقط‌خواندنی است.

```bash
cd /var/www/baiku/backend
mkdir -p public/uploads
sudo chown -R "$USER":www-data storage bootstrap/cache public/uploads
sudo chmod -R ug+rwX storage bootstrap/cache public/uploads
sudo find storage bootstrap/cache public/uploads -type d -exec chmod g+s {} +
sudo chown "$USER":www-data .env
sudo chmod 640 .env
```

### ۲-۴. حالت تعمیر و دریافت کد

```bash
sudo -u www-data php artisan down --retry=60
sudo -u www-data php artisan optimize:clear
cd /var/www/baiku
git pull --ff-only
```

### ۲-۵. فایل `.env`

`backend/.env` را باز کنید (`nano /var/www/baiku/backend/.env`) و این مقدارها را **دقیقاً** همین
بگذارید. هر کدام نبود اضافه کنید. `APP_KEY` و `DB_*` را که الان کار می‌کنند عوض **نکنید**.

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://baikucyclet.com

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning

SESSION_DOMAIN=null
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
SESSION_SECURE_COOKIE=true

SANCTUM_STATEFUL_DOMAINS=baikucyclet.com
TRUSTED_PROXIES=

SMS_DRIVER=log
PAYMENT_DRIVER=sandbox
PAYMENT_HOLD_MINUTES=15
```

- ⚠️ `APP_ENV` باید `production` باشد. با هر مقدار دیگری (مثلاً `local`) صفحه‌ی «بانک آزمایشی»
  روی سایت باز می‌شود و هر کسی می‌تواند سفارشش را بدون پول «پرداخت‌شده» کند.
- `SMS_DRIVER=log` و `PAYMENT_DRIVER=sandbox` موقتی‌اند، تا سرویس پیامک و درگاه واقعی وصل شوند
  (بخش ۴). خالی‌شان **نگذارید**: با `PAYMENT_DRIVER` خالی، لغو خودکار سفارش‌های پرداخت‌نشده هم
  از کار می‌افتد.
- دستور `php artisan key:generate` را دوباره اجرا نکنید؛ `APP_KEY` تازه همه را از حساب بیرون می‌کند.

### ۲-۶. بسته‌ها و ساخت فروشگاه

```bash
cd /var/www/baiku/backend
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
cd /var/www/baiku
npm ci
npm run build:site
```

`composer install` فایل‌های CSS و JS پنل را هم در `backend/public` می‌سازد.

### ۲-۷. دیتابیس و cache

```bash
cd /var/www/baiku/backend
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan optimize
sudo -u www-data php artisan filament:optimize
```

داده‌ی نمایشی (`db:seed`) را روی این سرور اجرا نکنید؛ محصول‌ها از پنل وارد می‌شوند.

### ۲-۸. تنظیم PHP برای آپلود عکس

پیش‌فرض PHP فقط ۲ مگابایت را می‌پذیرد، ولی عکس محصول تا ۵ مگابایت مجاز است.

```bash
printf 'upload_max_filesize = 8M\npost_max_size = 8M\nmemory_limit = 256M\n' | sudo tee /etc/php/8.4/fpm/conf.d/99-baiku.ini
sudo systemctl restart php8.4-fpm
```

### ۲-۹. Nginx

فایل کامل در بخش ۳ است. اول ببینید تنظیم فعلی در کدام فایل است و از آن پشتیبان بگیرید:

```bash
sudo grep -rl baikucyclet.com /etc/nginx/sites-enabled /etc/nginx/conf.d
sudo cp -aL /etc/nginx/sites-enabled /var/backups/baiku/nginx-before-stage-10
```

فایل هدرها و فایل سایت را طبق بخش ۳ بسازید، بعد تنظیم قبلی را غیرفعال و جدید را فعال کنید.
به‌جای `<فایل قبلی>` نامی را بگذارید که دستور `grep` نشان داد:

```bash
sudo rm /etc/nginx/sites-enabled/<فایل قبلی>
sudo ln -s /etc/nginx/sites-available/baikucyclet.com /etc/nginx/sites-enabled/baikucyclet.com
sudo nginx -t
sudo systemctl reload nginx
```

اگر فایل قبلی هم همین نام `baikucyclet.com` را دارد، فقط محتوایش را عوض کنید و دو خط اول را
اجرا نکنید. اگر `nginx -t` خطا داد، reload نکنید؛ سایت با تنظیم قبلی به کار ادامه می‌دهد.

### ۲-۱۰. cron

لغو خودکار سفارش‌های پرداخت‌نشده و پاک کردن کدهای پیامکی قدیمی به این خط وابسته‌اند.

```bash
sudo crontab -u www-data -e
```

```cron
* * * * * cd /var/www/baiku/backend && php artisan schedule:run >> /dev/null 2>&1
```

بررسی: `sudo -u www-data php artisan schedule:list` باید `baiku:expire-payments` (هر دقیقه) و
`model:prune` (هر روز ۳:۳۰) را نشان دهد.

### ۲-۱۱. بررسی و باز کردن سایت

```bash
cd /var/www/baiku/backend
sudo -u www-data php artisan baiku:check-production
```

فعلاً باید **۱۳ مورد از ۱۵ سبز** باشد. فقط «سرویس پیامک» و «درگاه پرداخت» قرمزند، چون هنوز
واقعی نیستند. اگر مورد دیگری قرمز بود، اول آن را درست کنید. سپس:

```bash
sudo systemctl reload php8.4-fpm
sudo -u www-data php artisan up
```

آزمون سریع:

```bash
curl -s https://baikucyclet.com/api/v1/health                              # "status":"ok"
curl -sI https://baikucyclet.com/ | head -1                                # 200
curl -sI https://baikucyclet.com/payment-result.html | head -1             # 200
curl -sI https://baikucyclet.com/site/index.html | head -1                 # 404
curl -sI https://baikucyclet.com/.env | head -1                            # 404
curl -sI https://baikucyclet.com/css/filament/filament/app.css | head -1   # 200
curl -sI https://www.baikucyclet.com/ | grep -i '^location'                # https://baikucyclet.com/
curl -sI https://baikucyclet.com/product/none | grep -i '^x-frame-options' # یعنی به Laravel رسیده است
```

و در مرورگر: صفحه‌ی اصلی، فهرست لاستیک‌ها و ورود به پنل. پوشه‌ی `/var/www/baiku/dist` دیگر
استفاده نمی‌شود.

### ۲-۱۲. ساخت اولین حساب مدیر

```bash
cd /var/www/baiku/backend
sudo -u www-data php artisan baiku:create-admin
```

دستور این‌ها را به ترتیب می‌پرسد:

1. `Name`: نام شما
2. `Email`: ایمیلی که با آن وارد پنل می‌شوید
3. `Password`: حداقل ۱۲ کاراکتر، شامل حرف و عدد (هنگام نوشتن دیده نمی‌شود)
4. `Password again`: تکرار رمز

بعد از پیام `Created admin` از **`https://baikucyclet.com/admin/login`** با همان ایمیل و رمز
وارد شوید.

- رمز را در خود دستور ننویسید؛ دستور آن را می‌پرسد تا در history سرور نماند.
- برای کارمند (سفارش‌ها، محصولات و موجودی): `sudo -u www-data php artisan baiku:create-admin --staff`
- ورود پنل با ایمیل و رمز است و به پیامک نیازی ندارد. مشتری‌ها جدا و با موبایل وارد می‌شوند.
- بازیابی رمز در پنل نیست. اگر رمز گم شد، با همین دستور و یک ایمیل دیگر حساب تازه بسازید.

## ۳. تنظیم کامل Nginx

فایل اول، هدرهای امنیتی برای فایل‌هایی که Nginx خودش می‌دهد:

```bash
sudo nano /etc/nginx/snippets/baiku-security-headers.conf
```

```nginx
add_header X-Content-Type-Options "nosniff" always;
add_header Referrer-Policy "strict-origin-when-cross-origin" always;
add_header X-Frame-Options "SAMEORIGIN" always;
```

فایل دوم، خود سایت:

```bash
sudo nano /etc/nginx/sites-available/baikucyclet.com
```

```nginx
# http -> https
server {
    listen 80;
    server_name baikucyclet.com www.baikucyclet.com;
    return 301 https://baikucyclet.com$request_uri;
}

# www -> دامنه‌ی اصلی (ورود مشتری فقط روی یک دامنه کار می‌کند)
server {
    listen 443 ssl http2;
    server_name www.baikucyclet.com;

    ssl_certificate /etc/letsencrypt/live/baikucyclet.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/baikucyclet.com/privkey.pem;
    include /etc/letsencrypt/options-ssl-nginx.conf;
    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;

    return 301 https://baikucyclet.com$request_uri;
}

server {
    listen 443 ssl http2;
    server_name baikucyclet.com;

    ssl_certificate /etc/letsencrypt/live/baikucyclet.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/baikucyclet.com/privkey.pem;
    include /etc/letsencrypt/options-ssl-nginx.conf;
    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;

    root /var/www/baiku/backend/public;
    index index.php;
    charset utf-8;
    client_max_body_size 8m;
    server_tokens off;

    # فایل‌های پنهان (.env، .git و ...) هرگز
    location ~ /\.(?!well-known) { return 404; }

    # فایل‌های build فروشگاه: نام hash‌دار، cache یک‌ساله
    location ^~ /site/assets/ {
        include snippets/baiku-security-headers.conf;
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files $uri =404;
        access_log off;
    }

    # نسخه‌ی خام صفحه‌ها؛ صفحه‌ها فقط از Laravel سرو می‌شوند
    location ^~ /site/ { return 404; }

    # تصاویر محصول؛ هیچ اسکریپتی این‌جا اجرا نمی‌شود
    location ^~ /uploads/ {
        include snippets/baiku-security-headers.conf;
        add_header Cache-Control "public, max-age=86400";
        try_files $uri =404;
        location ~ (\.php$|/\.) { return 404; }
    }

    # فایل‌های پنل مدیریت
    location ~ ^/(css|js|fonts)/ {
        include snippets/baiku-security-headers.conf;
        add_header Cache-Control "public, max-age=604800";
        try_files $uri =404;
    }

    location = /favicon.ico { include snippets/baiku-security-headers.conf; access_log off; log_not_found off; }
    location = /robots.txt  { include snippets/baiku-security-headers.conf; access_log off; log_not_found off; }

    # بقیه: Laravel (صفحه‌ها، /product، /payments، /api، /admin)
    location / {
        try_files $uri /index.php?$query_string;
    }

    # فقط index.php اجرا می‌شود
    location = /index.php {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ \.php$ { return 404; }
}
```

- مسیر گواهی را با `sudo certbot certificates` مقایسه کنید؛ گواهی باید هر دو نام
  `baikucyclet.com` و `www.baikucyclet.com` را داشته باشد.
- Nginx 1.24 دستور `http2 on;` را نمی‌شناسد (از 1.25.1 آمده است)؛ `listen 443 ssl http2;` درست است.
- هدرهای امنیتی پاسخ‌های Laravel را خود Laravel می‌گذارد. آن‌ها را در سطح `server` تکرار نکنید.
- بعد از فعال شدن، تمدید گواهی را یک بار امتحان کنید: `sudo certbot renew --dry-run`

## ۴. پیامک و پرداخت

تا وقتی سرویس‌های واقعی وصل نشده‌اند:

| کار | وضعیت |
|---|---|
| دیدن فروشگاه، کار با پنل، وارد کردن محصول | کار می‌کند |
| ورود مشتری | پیامک نمی‌رود؛ کد فقط در `backend/storage/logs/sms.log` نوشته می‌شود |
| پرداخت | پیام «اتصال به درگاه پرداخت برقرار نشد» و لغو خودکار سفارش بعد از ۱۵ دقیقه |

`sms.log` شماره‌ی موبایل و کد ورود دارد؛ آن را جایی نفرستید و بعد از وصل شدن سرویس واقعی پاک کنید.

**پرداخت چطور کار می‌کند:**

- سفارش با وضعیت «در انتظار پرداخت» ثبت می‌شود و موجودی `PAYMENT_HOLD_MINUTES` دقیقه (پیش‌فرض
  ۱۵) نگه داشته می‌شود. در این مدت مشتری می‌تواند دوباره پرداخت کند.
- بعد از مهلت، cron هر دقیقه سفارش را لغو می‌کند و موجودی را برمی‌گرداند. اگر سفارش‌های
  پرداخت‌نشده لغو نمی‌شوند، اول cron را بررسی کنید (بخش ۲-۱۰).
- بانک مشتری را به `https://baikucyclet.com/payments/callback/...` برمی‌گرداند و نتیجه همیشه از
  خود درگاه پرسیده می‌شود. پرداختی که بعد از مهلت برسد تأیید نمی‌شود و درگاه پول را برمی‌گرداند.
- مبلغ‌ها در سایت تومان‌اند و هنگام ارسال به درگاه به ریال تبدیل می‌شوند.
- **بازگشت وجه خودکار نیست.** اگر سفارش پرداخت‌شده لغو شود، پول باید از پنل درگاه برگردانده شود.
  این سفارش‌ها در پنل با فیلتر «وضعیت پرداخت: لغوشده پس از پرداخت» پیدا می‌شوند.

**وصل کردن پیامک (کاوه‌نگار):** ارسال با متد lookup است و شماره‌ی خط لازم ندارد. این الگوها را در
پنل کاوه‌نگار، بخش «اعتبارسنجی»، بسازید و تا تأیید آن‌ها صبر کنید:

| نام الگو | چه وقت می‌رود | متن |
|---|---|---|
| `baikulogin` | ورود یا ثبت‌نام مشتری | متن زیر جدول |
| `baikuorder` | وقتی پرداخت سفارش تأیید شد | `سفارش شما با کد %token در بایکو ثبت شد.` |
| `baikuadmin` | هم‌زمان با `baikuorder`، به شماره‌های مدیر (اختیاری) | `سفارش جدید با کد %token در بایکو ثبت و پرداخت شد.` |

```text
کد ورود شما به BAIKU: %token
این کد را به هیچ‌کس ندهید؛ BAIKU هرگز آن را از شما نمی‌پرسد.

@baikucyclet.com #%token
```

خط آخر کد را در مرورگرهای اندرویدی خودکار پر می‌کند. اگر کاوه‌نگار آن را نپذیرفت، بدون آن ثبت کنید.
بعد این‌ها را در `.env` سرور بگذارید (`SMS_DRIVER=log` را عوض کنید، خط دوم اضافه نکنید):

```ini
SMS_DRIVER=kavenegar
KAVENEGAR_API_KEY=
KAVENEGAR_LOGIN_TEMPLATE=baikulogin
KAVENEGAR_ORDER_TEMPLATE=baikuorder
KAVENEGAR_ADMIN_ORDER_TEMPLATE=baikuadmin
KAVENEGAR_ADMIN_PHONES=
```

در `KAVENEGAR_ADMIN_PHONES` یک یا چند شماره را با کاما و **بدون فاصله** بنویسید؛ مثل
`09120000000,09350000000`. اگر خالی باشد، پیامک مدیر نمی‌رود و الگوی `baikuadmin` هم لازم نیست.

سپس `sudo -u www-data php artisan optimize` و `baiku:check-production` را اجرا کنید، یک بار با موبایل
خودتان وارد شوید و `sms.log` را پاک کنید. این بررسی فقط پر بودن تنظیمات را می‌بیند، نه درستی کلید یا
تأیید الگو را. خطای ارسال در `storage/logs/laravel*.log` با کد کاوه‌نگار نوشته می‌شود: ۴۱۸ اعتبار ندارد،
۴۲۴ الگو پیدا یا تأیید نشده، ۴۲۶ سرویس پیشرفته فعال نیست. اگر پیامک مشتری یا مدیر نرود، خود
سفارش و پرداخت آسیبی نمی‌بیند.

**وقتی درگاه واقعی به کد اضافه شد:** نسخه‌ی جدید را بیاورید (بخش ۵)، `PAYMENT_DRIVER` و کلیدهایش را
در `.env` بگذارید، `sudo -u www-data php artisan optimize` را اجرا کنید و `baiku:check-production`
را ببینید. فروش واقعی را وقتی شروع کنید که **هر ۱۵ مورد** سبز باشد.

## ۵. به‌روزرسانی‌های بعدی

`git pull` به‌تنهایی کافی نیست. هر بار:

```bash
cd /var/www/baiku
git status --short                       # باید خالی باشد
git rev-parse HEAD | sudo tee /var/backups/baiku/last-commit
sudo bash -c 'set -o pipefail; mysqldump --single-transaction --routines --triggers --no-tablespaces baiku | gzip > /var/backups/baiku/baiku-$(date +%F-%H%M).sql.gz'
cd backend
sudo -u www-data php artisan down --retry=60
sudo -u www-data php artisan optimize:clear
cd ..
git pull --ff-only
cd backend
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
cd ..
npm ci
npm run build:site
cd backend
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan optimize
sudo -u www-data php artisan filament:optimize
sudo -u www-data php artisan baiku:check-production
sudo systemctl reload php8.4-fpm
sudo -u www-data php artisan up
```

بعد از هر تغییر `.env` هم `sudo -u www-data php artisan optimize` لازم است، وگرنه مقدار تازه
خوانده نمی‌شود.

## ۶. برگشت به نسخه‌ی قبلی

`migrate:rollback` و `migrate:fresh` روی این سرور عمداً قفل‌اند تا داده‌ای پاک نشود. برگشت یعنی کد
قبلی، و اگر دیتابیس عوض شده، پشتیبان همان به‌روزرسانی.

**فقط کد (مایگریشنی اجرا نشده بود):**

```bash
cd /var/www/baiku/backend
sudo -u www-data php artisan down
sudo -u www-data php artisan optimize:clear
cd ..
git checkout "$(sudo cat /var/backups/baiku/last-commit)"
```

سپس مثل بخش ۵ از `composer install` تا `up`، بدون `migrate`. برای به‌روزرسانی بعدی اول
`git checkout main` بزنید.

**مایگریشن هم اجرا شده بود:** پیش از `composer install` پشتیبان را برگردانید. ⚠️ این کار همه‌ی
سفارش‌ها و تغییرهای بعد از زمان پشتیبان را پاک می‌کند؛ اول از وضعیت فعلی هم پشتیبان بگیرید.

```bash
sudo bash -c 'mysql -e "DROP DATABASE baiku; CREATE DATABASE baiku CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"'
sudo bash -c 'gunzip -c /var/backups/baiku/<نام فایل>.sql.gz | mysql baiku'
```

**برگشت از خود مرحله‌ی ۱۰** (فایل‌های `before-stage-10`): علاوه بر این‌ها، `.env` و تنظیم Nginx را هم از
`/var/backups/baiku` برگردانید، چون نسخه‌ی قبلی از `dist` سرو می‌شد. اگر سفارش آنلاینی ثبت شده باشد،
کد قبلی آن را نمی‌تواند بخواند.

## ۷. نگهداری

- پشتیبان روزانه‌ی دیتابیس و عکس‌ها، در فایل `/etc/cron.d/baiku-backup`:

  ```cron
  15 4 * * * root bash -c 'set -o pipefail; mysqldump --single-transaction --no-tablespaces baiku | gzip > /var/backups/baiku/daily-$(date +\%F).sql.gz'
  30 4 * * 5 root tar -czf /var/backups/baiku/media-$(date +\%F).tar.gz -C /var/www/baiku/backend storage/app/media-originals public/uploads
  0 5 * * * root find /var/backups/baiku -maxdepth 1 \( -name 'daily-*' -o -name 'media-*' \) -mtime +30 -delete
  ```

  پشتیبان روی همین سرور کافی نیست؛ هر هفته یک نسخه را جای دیگری هم نگه دارید.
- لاگ‌ها: `backend/storage/logs/laravel-*.log` (روزانه).
- مانیتورینگ: `https://baikucyclet.com/api/v1/health`؛ پاسخ `503` یعنی دیتابیس در دسترس نیست.
- `baiku:check-production` را بعد از هر تغییر `.env` اجرا کنید.
- HSTS و CSP هنوز فعال نیستند. HSTS را بعد از چند روز کار پایدار اضافه کنید.
- آزمون کارایی ۱۰ هزار محصول روی این سرور اجرا نمی‌شود.
