<?php

namespace App\Services\Payments;

enum PaymentOutcome: string
{
    /** The gateway confirmed the money was taken, for exactly our amount. */
    case Succeeded = 'succeeded';

    /** Not paid: refused by the bank, wrong amount, unknown payment… */
    case Failed = 'failed';

    /** The customer left the gateway's page without paying. */
    case Cancelled = 'cancelled';
}
