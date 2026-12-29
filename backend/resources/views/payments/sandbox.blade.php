{{--
    The pretend bank (stage 10-4), only for development and browser checks: SandboxBankController
    answers 404 in production. It looks like a test page on purpose and has no card fields.
--}}
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    @include('partials.favicon')
    <title>بانک آزمایشی | BAIKU</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px;
            background: #c8c8c8; color: #080808;
            font-family: Vazirmatn, Tahoma, "Segoe UI", system-ui, sans-serif; line-height: 1.9;
        }
        main { width: 100%; max-width: 30rem; background: #cacaca; border: 2px dashed #080808; padding: 28px; }
        .tag { display: inline-block; background: #080808; color: #fff; font-size: 12px; font-weight: 700; padding: 2px 10px; margin: 0 0 12px; }
        h1 { font-size: 22px; margin: 0 0 8px; line-height: 1.5; }
        p { font-size: 14px; margin: 0 0 12px; }
        dl { margin: 16px 0; font-size: 14px; }
        dl div { display: flex; justify-content: space-between; gap: 12px; padding: 8px 0; border-bottom: 1px solid rgb(8 8 8 / .28); }
        dt, dd { margin: 0; }
        dd { font-weight: 700; }
        .ltr { direction: ltr; unicode-bidi: isolate; overflow-wrap: anywhere; }
        form { display: grid; gap: 8px; margin-top: 20px; }
        button {
            height: 46px; font: inherit; font-size: 14px; font-weight: 700; cursor: pointer;
            border: 1px solid #080808; background: transparent; color: #080808;
        }
        button.primary { background: #880a03; border-color: #880a03; color: #fff; }
        button:hover { text-decoration: underline; }
        button:focus-visible { outline: 2px solid #880a03; outline-offset: 2px; }
    </style>
</head>
<body>
    <main>
        <p class="tag">محیط آزمایشی</p>
        <h1>بانک آزمایشی</h1>
        <p>این صفحه بانک واقعی نیست و هیچ پولی جابه‌جا نمی‌شود. نتیجهٔ پرداخت را خودتان انتخاب کنید.</p>
        <dl>
            <div><dt>بابت</dt><dd>{{ $payment['description'] }}</dd></div>
            <div><dt>مبلغ</dt><dd>{{ \App\Support\Formatting\Toman::number($payment['amount_rial']) }} ریال</dd></div>
            <div><dt>معادل</dt><dd>{{ \App\Support\Formatting\Toman::format($toman) }}</dd></div>
        </dl>
        @if ($payment['outcome'] !== null)
            <p><b>نتیجهٔ این پرداخت قبلاً انتخاب شده است</b> و تغییر نمی‌کند.</p>
            <form method="post" action="{{ route('payments.sandbox.choose', $authority) }}">
                @csrf
                <button class="primary" name="outcome" value="{{ $payment['outcome'] }}">بازگشت به فروشگاه</button>
            </form>
        @else
            <form method="post" action="{{ route('payments.sandbox.choose', $authority) }}">
                @csrf
                <button class="primary" name="outcome" value="paid">پرداخت موفق</button>
                <button name="outcome" value="failed">پرداخت ناموفق</button>
                <button name="outcome" value="cancelled">انصراف از پرداخت</button>
            </form>
        @endif
    </main>
</body>
</html>
