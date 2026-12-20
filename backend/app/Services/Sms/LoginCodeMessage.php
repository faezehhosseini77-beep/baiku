<?php

namespace App\Services\Sms;

use InvalidArgumentException;

/**
 * The text of the customer login code SMS (stage 9-3).
 *
 * The code stays in Latin digits so it can be copied and auto-filled. The last line is the
 * WebOTP format ("@host #code"): browsers that support it offer the code to the login form
 * of that host only, which also makes the message useless on a look-alike site.
 */
final class LoginCodeMessage
{
    public static function render(string $code, ?string $appUrl = null): string
    {
        if (preg_match('/^\d{6}\z/', $code) !== 1) {
            throw new InvalidArgumentException('A login code is six digits.');
        }

        $lines = [
            "کد ورود شما به BAIKU: {$code}",
            'این کد را به هیچ‌کس ندهید؛ BAIKU هرگز آن را از شما نمی‌پرسد.',
        ];

        $host = parse_url((string) ($appUrl ?? config('app.url')), PHP_URL_HOST);

        if (is_string($host) && $host !== '') {
            $lines[] = '';
            $lines[] = "@{$host} #{$code}";
        }

        return implode("\n", $lines);
    }
}
