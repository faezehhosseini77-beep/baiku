<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Development driver: writes the message to the `sms` log channel (storage/logs/sms.log)
 * instead of sending it, so a developer can read the code there. Never for production:
 * `baiku:check-production` fails while it is the driver.
 */
final class LogSmsSender implements SmsSender
{
    public function __construct(private readonly string $channel) {}

    public function send(string $phone, SmsMessage $message): void
    {
        MobileNumber::assertValid($phone);

        Log::channel($this->channel)->info('SMS (log driver, not sent)', ['to' => $phone, 'message' => $message->text]);
    }
}
