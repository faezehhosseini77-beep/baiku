<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How an order is paid. Only online payment through the gateway (stage 10): there is no
 * payment on delivery.
 */
enum PaymentMethod: string implements HasLabel
{
    case Online = 'online';

    public function getLabel(): string
    {
        return $this->label();
    }

    public function label(): string
    {
        return match ($this) {
            self::Online => 'پرداخت اینترنتی',
        };
    }
}
