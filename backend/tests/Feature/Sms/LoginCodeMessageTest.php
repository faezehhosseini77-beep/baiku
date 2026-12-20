<?php

namespace Tests\Feature\Sms;

use App\Services\Sms\LoginCodeMessage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginCodeMessageTest extends TestCase
{
    public function test_the_message_is_persian_with_the_code_and_a_webotp_line_for_the_shop_host(): void
    {
        $message = LoginCodeMessage::render('048213', 'https://baiku-shop.ir');

        $this->assertSame(
            "کد ورود شما به BAIKU: 048213\n"
            ."این کد را به هیچ‌کس ندهید؛ BAIKU هرگز آن را از شما نمی‌پرسد.\n"
            ."\n"
            .'@baiku-shop.ir #048213',
            $message,
        );
    }

    public function test_the_webotp_line_uses_the_host_of_app_url_without_scheme_port_or_path(): void
    {
        config(['app.url' => 'http://127.0.0.1:8000/some/path']);

        $lines = explode("\n", LoginCodeMessage::render('123456'));

        $this->assertSame('@127.0.0.1 #123456', end($lines));
    }

    public function test_without_a_host_there_is_no_webotp_line(): void
    {
        $message = LoginCodeMessage::render('123456', '');

        $this->assertStringNotContainsString('@', $message);
        $this->assertStringContainsString('123456', $message);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badCodes(): array
    {
        return [
            'five digits' => ['12345'],
            'seven digits' => ['1234567'],
            'letters' => ['12a456'],
            'persian digits' => ['۱۲۳۴۵۶'],
            'trailing newline' => ["123456\n"],
            'empty' => [''],
        ];
    }

    #[DataProvider('badCodes')]
    public function test_only_a_six_digit_code_is_accepted(string $code): void
    {
        $this->expectException(InvalidArgumentException::class);

        LoginCodeMessage::render($code, 'https://baiku-shop.ir');
    }
}
