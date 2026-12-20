<?php

namespace App\Services\Otp;

/** The outcome of checking a login code (stage 9-4). */
enum OtpCheck: string
{
    /** Right code: the number is proven (and the code used up, unless checked without consuming). */
    case Verified = 'verified';

    /** Wrong code; tries are left. */
    case WrongCode = 'wrong_code';

    /** No usable code: never sent, expired, replaced by a newer one or already used. */
    case Expired = 'expired';

    /** Too many wrong tries: this code is dead, a new one must be asked for. */
    case Locked = 'locked';
}
