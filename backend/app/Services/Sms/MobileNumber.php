<?php

namespace App\Services\Sms;

use InvalidArgumentException;

/**
 * The one shape every SMS driver accepts: 09 and nine more digits (stage 9-3).
 * Turning user input (Persian digits, +98, ...) into it is the job of the stage 9-4 normalizer.
 */
final class MobileNumber
{
    public const PATTERN = '/^09\d{9}\z/';

    public static function assertValid(string $phone): void
    {
        if (preg_match(self::PATTERN, $phone) !== 1) {
            throw new InvalidArgumentException('An SMS needs a normalized mobile number (09 and nine digits).');
        }
    }
}
