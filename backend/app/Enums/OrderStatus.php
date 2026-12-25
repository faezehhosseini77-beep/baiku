<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Order statuses (architecture B-4-4, stage 10). Only OrderStatusChanger moves an order
 * between them, and only along canMoveTo().
 *
 * Every order starts as awaiting_payment with its stock already reserved. A verified payment
 * moves it to pending (paid, waiting for the shop) through OrderStatusChanger::markPaid(),
 * never through a staff button: staff may only cancel an unpaid order (staffCanMoveTo()).
 */
enum OrderStatus: string implements HasColor, HasLabel
{
    case AwaitingPayment = 'awaiting_payment';
    case Pending = 'pending';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'در انتظار پرداخت',
            self::Pending => 'در انتظار تأیید',
            self::Processing => 'در حال آماده‌سازی',
            self::Shipped => 'ارسال شده',
            self::Delivered => 'تحویل شده',
            self::Cancelled => 'لغو شده',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    /** Badge colour in the panel (the panel's primary colour is red, so no status uses it). */
    public function getColor(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'violet',
            self::Pending => 'warning',
            self::Processing => 'info',
            self::Shipped => 'gray',
            self::Delivered => 'success',
            self::Cancelled => 'danger',
        };
    }

    /** The panel button that moves an order to this status. */
    public function actionLabel(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'بازگشت به انتظار پرداخت',
            self::Pending => 'ثبت پرداخت',
            self::Processing => 'شروع آماده‌سازی',
            self::Shipped => 'ثبت ارسال',
            self::Delivered => 'ثبت تحویل',
            self::Cancelled => 'لغو سفارش',
        };
    }

    /**
     * The statuses this one may move to.
     *
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::AwaitingPayment => [self::Pending, self::Cancelled],
            self::Pending => [self::Processing, self::Cancelled],
            self::Processing => [self::Shipped, self::Cancelled],
            self::Shipped => [self::Delivered],
            self::Delivered, self::Cancelled => [],
        };
    }

    public function canMoveTo(self $status): bool
    {
        return in_array($status, $this->next(), true);
    }

    /**
     * The transitions a staff member may make by hand. Payment is never one of them: an
     * unpaid order can only be cancelled.
     */
    public function staffCanMoveTo(self $status): bool
    {
        return $this->canMoveTo($status) && ! ($this === self::AwaitingPayment && $status === self::Pending);
    }

    public function isFinal(): bool
    {
        return $this->next() === [];
    }
}
