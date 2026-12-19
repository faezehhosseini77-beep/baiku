<?php

namespace App\Enums;

/**
 * How an order is paid. The demo has only payment on delivery or by phone arrangement (D10);
 * online payment comes with the gateway in stage 10.
 */
enum PaymentMethod: string
{
    case CashOnDelivery = 'cash_on_delivery';

    public function label(): string
    {
        return match ($this) {
            self::CashOnDelivery => 'پرداخت در محل یا هماهنگی تلفنی',
        };
    }
}
