<?php

namespace App\Services\Payments;

use RuntimeException;

/**
 * Thrown when an order cannot be paid (any more). The message is Persian, for the site.
 */
class PaymentNotAllowed extends RuntimeException
{
    public const NOT_AWAITING_PAYMENT = 'not_awaiting_payment';

    public const PAYMENT_EXPIRED = 'payment_expired';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::PAYMENT_EXPIRED => 'مهلت پرداخت این سفارش تمام شده است و سفارش لغو می‌شود. لطفاً دوباره سفارش دهید.',
            default => 'این سفارش در انتظار پرداخت نیست.',
        });
    }
}
