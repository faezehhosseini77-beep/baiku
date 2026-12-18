<?php

namespace App\Enums;

enum OilEngineType: string
{
    case TwoStroke = '2T';
    case FourStroke = '4T';

    public function label(): string
    {
        return $this->value;
    }
}
