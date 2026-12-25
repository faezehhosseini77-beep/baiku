<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * One attempt to pay an order at the gateway (a row in payments). An order may have several
 * attempts while its payment hold lasts; at most one of them succeeds.
 *
 * - Pending: sent to the gateway, the customer has not come back (or it is not verified yet).
 * - Succeeded: verified server to server; the order is paid.
 * - Failed / Cancelled: the bank declined it, or the customer cancelled at the bank.
 * - Expired: the hold ran out before it was verified; it is never verified afterwards.
 */
enum PaymentStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'در انتظار بازگشت از بانک',
            self::Succeeded => 'موفق',
            self::Failed => 'ناموفق',
            self::Cancelled => 'انصراف در بانک',
            self::Expired => 'منقضی شده',
        };
    }

    /** What the customer reads on the result page after the bank (stage 10 decision 4). */
    public function customerMessage(): string
    {
        return match ($this) {
            self::Pending => 'پرداختی برای این سفارش تأیید نشده است. تا پایان مهلت می‌توانید دوباره پرداخت کنید. اگر مبلغی از حساب شما کم شده، بانک حداکثر تا ۷۲ ساعت آن را برمی‌گرداند.',
            self::Succeeded => 'پرداخت با موفقیت انجام شد و سفارش شما ثبت شد.',
            self::Failed => 'پرداخت ناموفق بود. اگر مبلغی از حساب شما کم شده، بانک حداکثر تا ۷۲ ساعت آن را برمی‌گرداند.',
            self::Cancelled => 'پرداخت در صفحهٔ بانک لغو شد. تا پایان مهلت می‌توانید دوباره پرداخت کنید.',
            self::Expired => 'مهلت پرداخت این سفارش تمام شده بود و پرداخت تأیید نشد. اگر مبلغی از حساب شما کم شده، بانک حداکثر تا ۷۲ ساعت آن را برمی‌گرداند.',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Succeeded => 'success',
            self::Failed, self::Cancelled => 'danger',
            self::Expired => 'gray',
        };
    }

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }
}
