<?php

namespace App\Services\Orders;

use App\Models\Order;

/**
 * The result of checkout: the order, and whether this call created it (false when the
 * same Idempotency-Key had already created it).
 */
final readonly class PlacedOrder
{
    public function __construct(
        public Order $order,
        public bool $created,
    ) {}
}
