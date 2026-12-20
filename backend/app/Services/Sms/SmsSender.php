<?php

namespace App\Services\Sms;

/**
 * Sends one text message to an Iranian mobile number (stage 9-3, decision D2).
 *
 * The driver comes from config/sms.php (SMS_DRIVER). Only `log` (development) and `fake`
 * (tests) exist today; the real provider is added once it is chosen, and
 * `baiku:check-production` fails while production still uses a development driver.
 */
interface SmsSender
{
    /**
     * @param  string  $phone  normalized: 11 digits starting with 09
     *
     * @throws \InvalidArgumentException when the number is not in that form
     */
    public function send(string $phone, string $message): void;
}
