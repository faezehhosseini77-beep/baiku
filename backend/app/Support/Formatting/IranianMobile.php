<?php

namespace App\Support\Formatting;

use App\Services\Sms\MobileNumber;

/**
 * Turns what a customer types into the one stored form of an Iranian mobile number,
 * 09 and nine digits (stage 9-4), or null when it is not one.
 *
 * Accepts Persian and Arabic digits, spaces, dashes, dots and brackets, the invisible
 * direction and joiner marks a phone keyboard or a paste can add, and the prefixes +98,
 * 0098 (also followed by the national 0), 98 and a missing leading 0. Anything else (letters, a landline, a foreign number,
 * too few or too many digits) is refused rather than guessed.
 */
final class IranianMobile
{
    /** Longer input is not a phone number, however it is written. */
    private const MAX_INPUT = 32;

    private const DIGITS = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    public static function normalize(mixed $input): ?string
    {
        if (! is_string($input) || mb_strlen($input) > self::MAX_INPUT) {
            return null;
        }

        $value = strtr($input, self::DIGITS);

        // Separators people type, and invisible marks (ZWNJ, ZWJ, LRM/RLM, bidi embeddings
        // and isolates, BOM, no-break and narrow spaces).
        $value = preg_replace('/[\s\-.()\x{00A0}\x{200B}-\x{200F}\x{202A}-\x{202F}\x{2066}-\x{2069}\x{FEFF}]/u', '', $value);

        if (! is_string($value)) {
            return null; // invalid UTF-8
        }

        $value = match (true) {
            // "+98 0912…": the national 0 is often kept after the country code.
            str_starts_with($value, '+98') => '0'.self::withoutLeadingZero(substr($value, 3)),
            str_starts_with($value, '0098') => '0'.self::withoutLeadingZero(substr($value, 4)),
            str_starts_with($value, '98') && strlen($value) === 12 => '0'.substr($value, 2),
            str_starts_with($value, '9') => '0'.$value,
            default => $value,
        };

        // The one gate: whatever the steps above did, only 09 + nine digits gets through.
        return preg_match(MobileNumber::PATTERN, $value) === 1 ? $value : null;
    }

    private static function withoutLeadingZero(string $digits): string
    {
        return str_starts_with($digits, '0') ? substr($digits, 1) : $digits;
    }
}
