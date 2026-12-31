<?php

namespace App\Services\Sms;

/**
 * Sends one text message to an Iranian mobile number (stage 9-3, decision D2).
 *
 * The driver comes from config/sms.php (SMS_DRIVER): `kavenegar` in production, `log` in
 * development and `fake` in tests. `baiku:check-production` fails while production still uses
 * a development driver.
 */
interface SmsSender
{
    /**
     * @param  string  $phone  normalized: 11 digits starting with 09
     *
     * @throws \InvalidArgumentException when the number is not in that form
     * @throws SmsFailed when the provider does not accept the message
     */
    public function send(string $phone, SmsMessage $message): void;
}
