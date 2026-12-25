<?php

namespace App\Services\Payments;

use InvalidArgumentException;

/** BAIKU keeps toman; most Iranian gateways take rial (1 toman = 10 rial). */
final class Rial
{
    public static function fromToman(int $toman): int
    {
        if ($toman < 0 || $toman > intdiv(PHP_INT_MAX, 10)) {
            throw new InvalidArgumentException('Toman amount out of range.');
        }

        return $toman * 10;
    }
}
