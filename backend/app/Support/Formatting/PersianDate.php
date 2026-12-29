<?php

namespace App\Support\Formatting;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use IntlCalendar;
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

    /** آذر ۱۴۰۵ — a month, for reports. */
    public static function month(DateTimeInterface $date): string
    {
        return self::format($date, 'MMMM y');
    }

    /** 1405/09/28 10:00 — ASCII digits, for files other programs read. */
    public static function ascii(?DateTimeInterface $date, bool $withTime = true): string
    {
        return Amount::digits(self::short($date, $withTime));
    }

    /**
     * The start of the day someone typed as a Persian date (1405/9/28, ۱۴۰۵-۰۹-۲۸), or null when
     * it is not a real day of the calendar (month 13, 31 مهر, 30 اسفند of a common year).
     */
    public static function parse(string $input): ?Carbon
    {
        if (preg_match('~^(1[2-5]\d{2})[/\-.](\d{1,2})[/\-.](\d{1,2})$~', Amount::normalize($input), $parts) !== 1) {
            return null;
        }

        [$year, $month, $day] = [(int) $parts[1], (int) $parts[2], (int) $parts[3]];
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
            return null;
        }

        $calendar = IntlCalendar::createInstance(self::TIMEZONE, 'fa_IR@calendar=persian');
        $calendar->clear();
        // Noon, so a clock change at midnight can never move the day.
        $calendar->set($year, $month - 1, $day, 12, 0, 0);

        $date = Carbon::createFromTimestampMs($calendar->getTime(), self::TIMEZONE)->startOfDay();

        // An impossible day rolls over to the next month; then it does not read back the same.
        return self::ascii($date, false) === sprintf('%04d/%02d/%02d', $year, $month, $day) ? $date : null;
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
