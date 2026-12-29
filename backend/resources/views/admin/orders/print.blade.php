@php
    use App\Enums\OrderPaymentState;
    use App\Support\Formatting\PersianDate;
    use App\Support\Formatting\Toman;
    $payment = OrderPaymentState::of($order);
@endphp
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    @include('partials.favicon')
    <title>سفارش {{ $order->order_number }} — BAIKU</title>
    <style>
        @page { size: A4; margin: 14mm; }
        * { box-sizing: border-box; }
        body { font-family: Vazirmatn, Tahoma, "Segoe UI", sans-serif; color: #111; margin: 0; padding: 24px; font-size: 13px; line-height: 1.8; background: #fff; }
        .sheet { max-width: 800px; margin: 0 auto; }
        header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #111; padding-bottom: 10px; margin-bottom: 16px; }
        h1 { font-size: 20px; margin: 0; }
        .muted { color: #555; }
        .ltr { direction: ltr; unicode-bidi: embed; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 16px; }
        .box { border: 1px solid #bbb; padding: 10px 12px; }
        .box h2 { font-size: 13px; margin: 0 0 6px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        th, td { border: 1px solid #bbb; padding: 6px 8px; text-align: right; vertical-align: top; }
        th { background: #f2f2f2; }
        td.num { white-space: nowrap; }
        .totals { width: 320px; margin-right: auto; }
        .totals td:first-child { color: #555; }
        .totals tr.grand td { font-weight: bold; font-size: 14px; }
        .alert { border: 2px solid #111; padding: 8px 12px; margin-bottom: 16px; font-weight: bold; }
        .actions { text-align: left; margin-bottom: 16px; }
        .actions button { font: inherit; padding: 6px 18px; cursor: pointer; }
        @media print { .actions { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
<div class="sheet">
    <div class="actions"><button type="button" onclick="window.print()">چاپ</button></div>

    <header>
        <div>
            <h1>BAIKU — سفارش <span class="ltr">{{ $order->order_number }}</span></h1>
            <div class="muted">ثبت‌شده در {{ PersianDate::long($order->placed_at) }}</div>
        </div>
        <div><strong>وضعیت:</strong> {{ $order->status->label() }}</div>
    </header>

    @if ($payment === OrderPaymentState::Awaiting)
        <div class="alert">این سفارش هنوز پرداخت نشده است؛ آماده یا ارسال نشود.</div>
    @elseif ($order->status === \App\Enums\OrderStatus::Cancelled)
        <div class="alert">این سفارش لغو شده است؛ ارسال نشود.</div>
    @endif

    <div class="grid">
        <div class="box">
            <h2>گیرنده</h2>
            <div>{{ $order->recipient_name }} — <span class="ltr">{{ $order->recipient_phone }}</span></div>
            <div>{{ $order->province }}، {{ $order->city }}</div>
            <div>{{ $order->address_line }}</div>
            <div class="muted">کد پستی: <span class="ltr">{{ $order->postal_code }}</span></div>
            @if ($order->shippingText())
                <div>روش ارسال: <strong>{{ $order->shippingText() }}</strong></div>
                @if ($order->shipping_collect)
                    <div class="muted">کرایه در این فاکتور حساب نشده است و هنگام تحویل از گیرنده گرفته می‌شود.</div>
                @endif
            @endif
        </div>
        <div class="box">
            <h2>پرداخت</h2>
            <div>{{ $order->payment_method->label() }} — <strong>{{ $payment->getLabel() }}</strong></div>
            @if ($order->paid_at)
                <div>زمان پرداخت: {{ PersianDate::long($order->paid_at) }}</div>
                @if ($order->successfulPayment)
                    <div>کد پیگیری: <span class="ltr">{{ $order->successfulPayment->ref_id ?? '—' }}</span></div>
                    <div>درگاه: {{ $order->successfulPayment->driverLabel() }}</div>
                @endif
            @endif
            @if ($order->customer_note)
                <h2 style="margin-top:8px">توضیحات مشتری</h2>
                <div style="white-space: pre-line">{{ $order->customer_note }}</div>
            @endif
        </div>
    </div>

    <table>
        <thead>
        <tr><th>#</th><th>کالا</th><th>تنوع</th><th>کد کالا</th><th>قیمت واحد</th><th>تعداد</th><th>جمع</th></tr>
        </thead>
        <tbody>
        @foreach ($order->items as $item)
            <tr>
                <td class="num">{{ Toman::number($loop->iteration) }}</td>
                <td>{{ $item->product_name }}</td>
                <td class="ltr">{{ $item->variant_label }}</td>
                <td class="ltr">{{ $item->sku }}</td>
                <td class="num">{{ Toman::format($item->unit_price) }}</td>
                <td class="num">{{ Toman::number($item->quantity) }}</td>
                <td class="num">{{ Toman::format($item->line_total) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td>جمع کالاها</td><td class="num">{{ Toman::format($order->subtotal) }}</td></tr>
        <tr><td>هزینهٔ ارسال</td><td class="num">{{ $order->shippingCostText() }}</td></tr>
        @if ($order->discount_total > 0)
            <tr><td>تخفیف</td><td class="num">{{ Toman::format($order->discount_total) }}</td></tr>
        @endif
        <tr class="grand"><td>مبلغ کل</td><td class="num">{{ Toman::format($order->grand_total) }}</td></tr>
    </table>
    <div class="muted">مبلغ‌ها بدون مالیات است.</div>
</div>
</body>
</html>
