<?php

namespace App\Services\Shipping;

use App\Enums\ShippingMethod;

/** One way to send an order to one zone, and what it adds to the order in toman. */
final readonly class ShippingOption
{
    public function __construct(
        public ShippingMethod $method,
        public int $cost,
    ) {}
}
