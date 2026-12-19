<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Order statuses of the demo (architecture B-4-4). Only OrderStatusChanger moves an order
 * between them, and only along canMoveTo(); pending_payment and paid come with the gateway (stage 10).
 */
enum OrderStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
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
            self::Pending => 'بازگشت به انتظار',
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

    public function isFinal(): bool
    {
        return $this->next() === [];
    }
}
