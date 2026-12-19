<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How an order is paid. The demo has only payment on delivery or by phone arrangement (D10);
 * online payment comes with the gateway in stage 10.
 */
enum PaymentMethod: string implements HasLabel
{
    case CashOnDelivery = 'cash_on_delivery';

    public function getLabel(): string
    {
        return $this->label();
    }

    public function label(): string
    {
        return match ($this) {
            self::CashOnDelivery => 'پرداخت در محل یا هماهنگی تلفنی',
        };
    }
}
