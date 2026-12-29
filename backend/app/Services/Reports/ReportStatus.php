<?php

namespace App\Services\Reports;

use App\Enums\OrderPaymentState;
use App\Enums\OrderStatus;
use App\Models\Order;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Builder;

/**
 * The status filter of the reports page. Paid is every order whose money the shop keeps (paid
 * and not cancelled), whatever stage it is at; the others are one OrderStatus each.
 */
enum ReportStatus: string implements HasLabel
{
    case Paid = 'paid';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Paid => 'پرداخت‌شده (همهٔ سفارش‌های موفق)',
            self::Processing => 'در حال پردازش',
            self::Shipped => 'ارسال‌شده',
            self::Delivered => 'تحویل‌شده',
            self::Cancelled => 'لغو / مرجوعی',
        };
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function apply(Builder $query): Builder
    {
        return match ($this) {
            self::Paid => OrderPaymentState::Paid->apply($query),
            self::Processing => $query->where('status', OrderStatus::Processing),
            self::Shipped => $query->where('status', OrderStatus::Shipped),
            self::Delivered => $query->where('status', OrderStatus::Delivered),
            self::Cancelled => $query->where('status', OrderStatus::Cancelled),
        };
    }
}
