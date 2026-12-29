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
