<?php

namespace App\Services\Otp;

use Illuminate\Support\Carbon;

/** A code went out: when it stops working, and when the next one may be asked for. */
final readonly class OtpSent
{
    public function __construct(public Carbon $expiresAt, public Carbon $resendAt) {}
}
