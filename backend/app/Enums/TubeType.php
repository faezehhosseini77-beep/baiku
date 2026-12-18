<?php

namespace App\Enums;

enum TubeType: string
{
    case Tube = 'tube';
    case Tubeless = 'tubeless';

    public function label(): string
    {
        return match ($this) {
            self::Tube => 'تیوب‌دار',
            self::Tubeless => 'بدون تیوب',
        };
    }
}
