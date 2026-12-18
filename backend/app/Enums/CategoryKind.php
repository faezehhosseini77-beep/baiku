<?php

namespace App\Enums;

enum CategoryKind: string
{
    case Tire = 'tire';
    case Oil = 'oil';
    case Part = 'part';
    case Accessory = 'accessory';

    public function label(): string
    {
        return match ($this) {
            self::Tire => 'لاستیک',
            self::Oil => 'روغن',
            self::Part => 'قطعات یدکی',
            self::Accessory => 'لوازم جانبی',
        };
    }
}
