<?php

namespace App\Enums;

use App\Models\Order;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether an order is paid, for the panel (stage 10-5). Not stored: it follows from the order's
 * status and paid_at. of() and apply() must agree, so the badge and the filter always match.
 *
 * RefundDue is a paid order that was cancelled: its money does not go back by itself (only an
 * unverified payment does), so staff must be able to find these orders.
 */
enum OrderPaymentState: string implements HasColor, HasLabel
{
    case Paid = 'paid';
    case Awaiting = 'awaiting';
    case RefundDue = 'refund_due';
    case Unpaid = 'unpaid';

    public static function of(Order $order): self
    {
        $cancelled = $order->status === OrderStatus::Cancelled;

        return match (true) {
            $order->paid_at !== null => $cancelled ? self::RefundDue : self::Paid,
            $cancelled => self::Unpaid,
            default => self::Awaiting,
        };
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function apply(Builder $query): Builder
    {
        $paid = in_array($this, [self::Paid, self::RefundDue], true);
        $cancelled = in_array($this, [self::RefundDue, self::Unpaid], true);

        return $query
            ->whereNull('paid_at', not: $paid)
            ->where('status', $cancelled ? '=' : '!=', OrderStatus::Cancelled);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Paid => 'پرداخت‌شده',
            self::Awaiting => 'در انتظار پرداخت',
            self::RefundDue => 'لغوشده پس از پرداخت',
            self::Unpaid => 'پرداخت‌نشده',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Paid => 'success',
            self::Awaiting => 'violet',
            self::RefundDue => 'danger',
            self::Unpaid => 'gray',
        };
    }
}
