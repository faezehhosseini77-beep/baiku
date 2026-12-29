<?php

namespace App\Support\Formatting;

/**
 * An amount as someone types it: Persian and Arabic digits become ASCII, and spaces, invisible
 * marks and thousands separators go. Everything else stays, so validation can refuse it.
 */
final class Amount
{
    public static function normalize(string $input): string
    {
        $input = self::digits($input);

        return preg_replace('/[\s,\x{060C}\x{066C}\x{00A0}\x{200B}-\x{200F}\x{202A}-\x{202F}\x{2066}-\x{2069}\x{FEFF}]/u', '', $input) ?? $input;
    }

    /** Persian and Arabic digits as ASCII; nothing else changes. */
    public static function digits(string $input): string
    {
        return strtr($input, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }
}
