<?php

namespace App\Filament\Widgets\Reports;

use App\Support\Formatting\Toman;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SalesStats extends StatsOverviewWidget
{
    use ReadsReport;

    protected static bool $isDiscovered = false; // only on the reports page, not the dashboard

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    /** @var int|array<string, ?int>|null */
    protected int|array|null $columns = ['default' => 1, 'lg' => 6];

    protected function getStats(): array
    {
        $summary = $this->report()->summary();
        $number = Toman::number(...);
        ['profit' => $profit, 'orders' => $known, 'unknown' => $unknown] = $this->report()->profit();

        // Amounts are long, so they get the wider row.
        return [
            Stat::make('جمع کل فروش', Toman::format($summary['sales']))
                ->description($summary['shipping'] > 0 ? 'شامل '.Toman::format($summary['shipping']).' هزینهٔ ارسال' : 'فقط سفارش‌های پرداخت‌شده')
                ->color('success')
                ->columnSpan(['lg' => 2]),
            Stat::make('میانگین مبلغ هر سفارش', Toman::format($summary['average']))
                ->description('سفارش‌های پرداخت‌شده')
                ->columnSpan(['lg' => 2]),
            Stat::make('اقلام فروخته‌شده', $number($summary['items']))
                ->description('در سفارش‌های پرداخت‌شده')
                ->columnSpan(['lg' => 2]),
            Stat::make('سود خالص کالاها', $profit->amountText())
                ->description(match (true) {
                    $known === 0 && $unknown === 0 => 'سفارش پرداخت‌شده‌ای در این بازه نیست.',
                    $known === 0 => 'قیمت خرید هیچ سفارشی در این بازه ثبت نشده است.',
                    $unknown > 0 => 'فقط برای '.$number($known).' سفارش با قیمت خرید؛ '.$number($unknown).' سفارش بدون قیمت خرید حساب نشده.',
                    default => 'فروش کالاها منهای قیمت خرید، بدون هزینهٔ ارسال',
                })
                ->color($unknown > 0 ? 'warning' : $profit->color())
                ->columnSpan(['lg' => 3]),
            Stat::make('درصد سود کل', $profit->marginText())
                ->description($unknown > 0 && $known > 0 ? 'از فروش همان '.$number($known).' سفارش' : 'سهم سود از مبلغ فروش کالاها')
                ->color($profit->color())
                ->columnSpan(['lg' => 3]),
            Stat::make('تعداد کل سفارش‌ها', $number($summary['orders']))
                ->description($number($summary['paid']).' سفارش پرداخت‌شده')
                ->columnSpan(['lg' => 3]),
            Stat::make('سفارش‌های لغوشده', $number($summary['cancelled']))
                ->description($summary['refund_due'] > 0 ? $number($summary['refund_due']).' مورد پس از پرداخت' : 'هیچ‌کدام پس از پرداخت نبوده')
                ->color($summary['refund_due'] > 0 ? 'danger' : 'gray')
                ->columnSpan(['lg' => 3]),
        ];
    }
}
