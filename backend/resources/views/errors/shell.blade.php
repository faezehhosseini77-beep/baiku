{{--
    Shared shell for the Persian error pages (stage 9-2): 403, 419 and 503.

    Self-contained on purpose: inline CSS, system fonts, no JavaScript and nothing from the
    Vite build, so it still renders when the storefront build is missing (503) or during
    `php artisan down`. It never prints exception messages or request details.
    API requests never get here: bootstrap/app.php renders JSON for api/* (shouldRenderJsonWhen).
--}}
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    @include('partials.favicon')
    <title>@yield('title') | BAIKU</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px;
            background: #c8c8c8; color: #080808;
            font-family: Vazirmatn, Tahoma, "Segoe UI", system-ui, sans-serif; line-height: 1.9;
        }
        main { width: 100%; max-width: 30rem; background: #cacaca; border: 1px solid rgb(8 8 8 / .28); border-top: 4px solid #880a03; padding: 32px 28px; }
        .brand { font-weight: 900; letter-spacing: .12em; font-size: 14px; margin: 0 0 24px; direction: ltr; text-align: right; }
        .code { font-size: 13px; font-weight: 700; color: #880a03; margin: 0; direction: ltr; text-align: right; }
        h1 { font-size: 22px; margin: 4px 0 12px; line-height: 1.5; }
        p { font-size: 14px; margin: 0 0 12px; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 24px; }
        .actions form { margin: 0; }
        .btn {
            display: inline-flex; align-items: center; justify-content: center; height: 44px; padding: 0 20px;
            font: inherit; font-size: 14px; font-weight: 700; text-decoration: none; cursor: pointer;
            border: 1px solid #080808; background: transparent; color: #080808;
        }
        .btn-primary { background: #880a03; border-color: #880a03; color: #fff; }
        .btn:hover { text-decoration: underline; }
        .btn:focus-visible { outline: 2px solid #880a03; outline-offset: 2px; }
    </style>
</head>
<body>
    <main>
        <p class="brand">BAIKU</p>
        <p class="code">خطای @yield('code')</p>
        <h1>@yield('heading')</h1>
        @yield('body')
        <div class="actions">
            @yield('actions')
        </div>
    </main>
</body>
</html>
