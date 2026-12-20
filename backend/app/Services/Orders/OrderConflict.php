<?php

namespace App\Services\Orders;

use RuntimeException;

/**
 * Checkout stopped because the cart is no longer what the customer saw (architecture B-6-3):
 * - price_changed: everything is still available, but the server total differs from the
 *   total the customer confirmed;
 * - cart_changed: a line became unavailable, ran out or has less stock than asked.
 * Nothing was written. The API answers 409 with a fresh quote.
 */
class OrderConflict extends RuntimeException
{
    public const PRICE_CHANGED = 'price_changed';

    public const CART_CHANGED = 'cart_changed';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::PRICE_CHANGED => 'مبلغ سفارش تغییر کرده است. لطفاً مبلغ جدید را بررسی و دوباره تأیید کنید.',
            default => 'موجودی یا وضعیت بعضی از کالاهای سبد تغییر کرده است. لطفاً سبد را بررسی کنید.',
        });
    }
}
