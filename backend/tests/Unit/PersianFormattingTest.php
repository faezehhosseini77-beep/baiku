<?php

namespace Tests\Unit;

use App\Support\Formatting\PersianDate;
use App\Support\Formatting\Toman;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

class PersianFormattingTest extends TestCase
{
    public function test_dates_are_solar_hijri_in_tehran_time(): void
    {
        $date = new DateTimeImmutable('2026-12-19 10:00:00', new DateTimeZone('Asia/Tehran'));

        $this->assertSame('۱۴۰۵/۰۹/۲۸ ۱۰:۰۰', PersianDate::short($date));
        $this->assertSame('۱۴۰۵/۰۹/۲۸', PersianDate::short($date, false));
        $this->assertSame('۲۸ آذر ۱۴۰۵، ساعت ۱۰:۰۰', PersianDate::long($date));
        $this->assertSame('۱ فروردین ۱۴۰۶', PersianDate::long(new DateTimeImmutable('2027-03-21 12:00', new DateTimeZone('Asia/Tehran')), false), 'Nowruz');
        $this->assertSame('۱۴۰۵/۰۹/۲۹ ۰۰:۳۰', PersianDate::short(new DateTimeImmutable('2026-12-19 21:00:00', new DateTimeZone('UTC'))), 'other zones are shown in Tehran time');
        $this->assertSame('', PersianDate::short(null));
    }

    public function test_amounts_use_persian_digits_and_separators(): void
    {
        $this->assertSame('۳٬۸۰۰٬۰۰۰ تومان', Toman::format(3_800_000));
        $this->assertSame('۰ تومان', Toman::format(0));
        $this->assertSame('۰ تومان', Toman::format(null));
        $this->assertSame('۱۲', Toman::number(12));
    }
}
