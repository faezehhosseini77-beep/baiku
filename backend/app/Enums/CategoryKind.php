<?php

namespace App\Enums;

enum CategoryKind: string
{
    case Tire = 'tire';
    case Oil = 'oil';
    case Part = 'part';
    case Accessory = 'accessory';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Tire => 'لاستیک',
            self::Oil => 'روغن',
            self::Part => 'قطعات یدکی',
            self::Accessory => 'لوازم جانبی',
            self::Other => 'سایر کالاها',
        };
    }
}
