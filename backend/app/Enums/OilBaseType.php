<?php

namespace App\Enums;

enum OilBaseType: string
{
    case Mineral = 'mineral';
    case SemiSynthetic = 'semi-synthetic';
    case Synthetic = 'synthetic';

    public function label(): string
    {
        return match ($this) {
            self::Mineral => 'معدنی',
            self::SemiSynthetic => 'نیمه‌سنتتیک',
            self::Synthetic => 'تمام‌سنتتیک',
        };
    }
}
