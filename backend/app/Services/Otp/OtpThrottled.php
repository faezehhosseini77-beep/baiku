<?php

namespace App\Services\Otp;

use RuntimeException;

/**
 * No code was sent: too soon after the last one, or a send limit is reached (stage 9-4).
 * retryAfter is in whole seconds; the API turns this into a 429 with Retry-After (9-5).
 */
final class OtpThrottled extends RuntimeException
{
    public const COOLDOWN = 'cooldown';

    public const PHONE_HOURLY = 'phone_hourly';

    public const PHONE_DAILY = 'phone_daily';

    public const GLOBAL_DAILY = 'global_daily';

    public function __construct(public readonly string $reason, public readonly int $retryAfter)
    {
        parent::__construct("Login code not sent ({$reason}); retry after {$retryAfter}s.");
    }
}
