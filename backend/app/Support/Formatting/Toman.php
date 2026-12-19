<?php

namespace App\Support\Formatting;

use NumberFormatter;

/**
 * Amounts in toman with Persian digits and separators: ۳٬۸۰۰٬۰۰۰ تومان (intl).
 */
final class Toman
{
    public static function format(?int $amount): string
    {
        return self::number($amount ?? 0).' تومان';
    }

    public static function number(int $value): string
    {
        return (string) (new NumberFormatter('fa_IR', NumberFormatter::DECIMAL))->format($value);
    }
}
