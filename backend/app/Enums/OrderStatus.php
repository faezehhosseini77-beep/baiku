<?php

namespace App\Enums;

/**
 * Order statuses of the demo (architecture B-4-4). Only OrderStatusChanger moves an order
 * between them, and only along canMoveTo(); pending_payment and paid come with the gateway (stage 10).
 */
enum OrderStatus: string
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
