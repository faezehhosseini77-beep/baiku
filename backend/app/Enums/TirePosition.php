<?php

namespace App\Enums;

enum TirePosition: string
{
    case Front = 'front';
    case Rear = 'rear';

    public function label(): string
    {
        return match ($this) {
            self::Front => 'جلو',
            self::Rear => 'عقب',
        };
    }
}
