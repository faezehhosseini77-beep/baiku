<?php

namespace Tests\Unit;

use App\Support\Formatting\IranianMobile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IranianMobileTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function sameNumber(): array
    {
        return [
            'plain' => ['09121234567'],
            'persian digits' => ['۰۹۱۲۱۲۳۴۵۶۷'],
            'arabic digits' => ['٠٩١٢١٢٣٤٥٦٧'],
            'mixed digits' => ['۰۹12١٢۳4567'],
            'spaces' => ['0912 123 4567'],
            'dashes' => ['0912-123-4567'],
            'dots and brackets' => ['(0912) 123.4567'],
            'surrounding spaces' => ["  09121234567\t"],
            'no-break and narrow spaces' => ["0912\u{00A0}123\u{202F}4567"],
            'rtl and ltr marks' => ["\u{200F}09121234567\u{200E}"],
            'zwnj and bom' => ["\u{FEFF}0912\u{200C}1234567"],
            'bidi isolates' => ["\u{2066}09121234567\u{2069}"],
            '+98' => ['+989121234567'],
            '+98 with spaces' => ['+98 912 123 4567'],
            '+98 keeping the national 0' => ['+98 0912 123 4567'],
            '0098' => ['00989121234567'],
            '0098 keeping the national 0' => ['009809121234567'],
            '98' => ['989121234567'],
            'no leading 0' => ['9121234567'],
            'persian +98' => ['+۹۸۹۱۲۱۲۳۴۵۶۷'],
        ];
    }

    #[DataProvider('sameNumber')]
    public function test_every_common_way_of_writing_the_number_gives_one_form(string $input): void
    {
        $this->assertSame('09121234567', IranianMobile::normalize($input));
    }

    public function test_other_operators_keep_their_own_digits(): void
    {
        $this->assertSame('09351234567', IranianMobile::normalize('+98 935 123 4567'));
        $this->assertSame('09901234567', IranianMobile::normalize('۰۹۹۰۱۲۳۴۵۶۷'));
        // 98 is a country code only in front of ten more digits; here it is the number itself.
        $this->assertSame('09891234567', IranianMobile::normalize('9891234567'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function notAMobile(): array
    {
        return [
            'empty' => [''],
            'only spaces' => ['   '],
            'landline' => ['02112345678'],
            'too short' => ['0912123456'],
            'too long' => ['091212345678'],
            'letters' => ['0912123456a'],
            'letter o for zero' => ['O9121234567'],
            'foreign' => ['+1 202 555 0123'],
            'turkish' => ['+905321234567'],
            '98 too short' => ['98912123456'],
            'plus alone' => ['+'],
            'plus in the middle' => ['0912+1234567'],
            'two numbers' => ['09121234567 09121234567'],
            'slash' => ['0912/1234567'],
            'emoji digit' => ['0912123456７'],
            'very long input' => [str_repeat(' ', 30).'09121234567'],
            'invalid utf-8' => ["\xFF09121234567"],
            'null' => [null],
            'integer' => [9121234567],
            'array' => [['09121234567']],
            'trailing newline counts as space' => ["09121234567\n0"],
        ];
    }

    #[DataProvider('notAMobile')]
    public function test_anything_else_is_refused_not_guessed(mixed $input): void
    {
        $this->assertNull(IranianMobile::normalize($input));
    }
}
