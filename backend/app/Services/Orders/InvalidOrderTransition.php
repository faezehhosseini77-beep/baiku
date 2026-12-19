<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use RuntimeException;

/**
 * Thrown when an order cannot move to the requested status. The message is Persian
 * so the admin panel (stage 7-6) can show it as is.
 */
class InvalidOrderTransition extends RuntimeException
{
    public function __construct(public readonly OrderStatus $from, public readonly OrderStatus $to)
    {
        parent::__construct("وضعیت سفارش از «{$from->label()}» به «{$to->label()}» قابل تغییر نیست.");
    }
}
