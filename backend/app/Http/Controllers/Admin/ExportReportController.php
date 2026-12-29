<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderPaymentState;
use App\Filament\Pages\Reports;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\SalesReport;
use App\Support\Formatting\PersianDate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /admin/reports/export/{orders|products} — a CSV of the reports page with the same filters
 * (?from&until&status&shipping). Admin only, like the page.
 *
 * UTF-8 with a BOM, so Excel reads the Persian text. Amounts are plain numbers Excel can add up;
 * dates are Persian with ASCII digits. Rows are written as they are read, so a long history
 * does not fill the memory.
 */
class ExportReportController extends Controller
{
    public function __invoke(Request $request, string $report): StreamedResponse
    {
        abort_unless(Reports::canAccess(), 403);

        $filters = ReportFilters::fromArray($request->query());
        $sales = new SalesReport($filters);

        return $this->csv(
            'baiku-'.$report.self::range($filters).'.csv',
            $report === 'orders' ? $this->orders($sales) : $this->products($sales),
        );
    }

    /** @return Closure(): iterable<list<string|int|null>> */
    private function orders(SalesReport $report): Closure
    {
        return function () use ($report) {
            yield ['شماره سفارش', 'تاریخ ثبت', 'وضعیت', 'پرداخت', 'گیرنده', 'تلفن', 'استان', 'شهر', 'روش ارسال', 'تعداد اقلام', 'جمع کالاها (تومان)', 'هزینهٔ ارسال (تومان)', 'تخفیف (تومان)', 'مبلغ کل (تومان)'];

            /** @var Order $order */
            foreach ($report->ordersForExport() as $order) {
                yield [
                    $order->order_number,
                    PersianDate::ascii($order->placed_at),
                    $order->status->label(),
                    OrderPaymentState::of($order)->getLabel(),
                    $order->recipient_name,
                    self::phone($order->recipient_phone),
                    $order->province,
                    $order->city,
                    $order->shippingText(),
                    (int) $order->items_quantity,
                    $order->subtotal,
                    $order->shipping_total,
                    $order->discount_total,
                    $order->grand_total,
                ];
            }
        };
    }

    /** @return Closure(): iterable<list<string|int|null>> */
    private function products(SalesReport $report): Closure
    {
        return function () use ($report) {
            yield ['رتبه', 'نام محصول', 'تعداد فروش', 'جمع فروش (تومان)'];

            foreach ($report->topProducts() as $index => $product) {
                yield [$index + 1, $product['name'], $product['quantity'], $product['total']];
            }
        };
    }

    /** @param  Closure(): iterable<list<string|int|null>>  $rows */
    private function csv(string $filename, Closure $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows() as $row) {
                fputcsv($out, array_map(self::cell(...), $row), escape: '', eol: "\r\n");
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    /**
     * Customers type some of these texts: one that starts like a formula gets a quote mark in
     * front, so Excel shows it instead of running it.
     */
    private static function cell(string|int|null $value): string|int
    {
        return is_string($value) && preg_match('/^[\s\p{Cf}]*[=+\-@]/u', $value) === 1 ? "'".$value : ($value ?? '');
    }

    /** 0912 345 6789: with spaces Excel keeps it as text, so the first zero is not lost. */
    private static function phone(string $phone): string
    {
        return (string) preg_replace('/^(09\d{2})(\d{3})(\d{4})$/', '$1 $2 $3', $phone);
    }

    private static function range(ReportFilters $filters): string
    {
        $days = array_filter([$filters->from, $filters->until]);

        return implode('', array_map(fn ($day) => '-'.str_replace('/', '', PersianDate::ascii($day, false)), $days));
    }
}
