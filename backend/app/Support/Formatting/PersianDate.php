<?php

namespace App\Support\Formatting;

use DateTimeInterface;
use IntlDateFormatter;

/**
 * Persian (Solar Hijri) dates for the panel and print pages, in Tehran time, through the
 * intl extension (no date package). Digits are Persian: ۱۴۰۵/۰۹/۲۸ ۱۰:۰۰.
 */
final class PersianDate
{
    public const TIMEZONE = 'Asia/Tehran';

    /** ۱۴۰۵/۰۹/۲۸ ۱۰:۰۰ — compact, for tables. */
    public static function short(?DateTimeInterface $date, bool $withTime = true): string
    {
        return self::format($date, $withTime ? 'yyyy/MM/dd HH:mm' : 'yyyy/MM/dd');
    }

    /** ۲۸ آذر ۱۴۰۵، ساعت ۱۰:۰۰ — for detail and print pages. */
    public static function long(?DateTimeInterface $date, bool $withTime = true): string
    {
        return self::format($date, $withTime ? "d MMMM y، 'ساعت' HH:mm" : 'd MMMM y');
    }

    private static function format(?DateTimeInterface $date, string $pattern): string
    {
        if ($date === null) {
            return '';
        }

        $formatter = new IntlDateFormatter(
            'fa_IR@calendar=persian',
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            self::TIMEZONE,
            IntlDateFormatter::TRADITIONAL,
            $pattern,
        );

        return (string) $formatter->format($date);
    }
}
