<?php

namespace App\Services\Cart;

use App\Enums\CartLineStatus;
use App\Services\Shipping\ShippingOption;

/**
 * A priced cart: the lines in the order they were sent, and totals computed only from
 * server prices (architecture B-6-1). Shipping is charged only when something can be bought.
 * Until a shipping method is chosen its cost is unknown (null) and not part of the total.
 */
final readonly class CartQuote
{
    /**
     * @param  list<QuoteLine>  $lines
     * @param  list<ShippingOption>  $shippingOptions  what the address allows; empty without an address
     * @param  ShippingOption|null  $shipping  the chosen one
     */
    public function __construct(
        public array $lines,
        public array $shippingOptions = [],
        public ?ShippingOption $shipping = null,
    ) {}

    public function subtotal(): int
    {
        return array_sum(array_map(fn (QuoteLine $line) => $line->lineTotal(), $this->lines));
    }

    public function shippingTotal(): ?int
    {
        return $this->subtotal() > 0 ? $this->shipping?->cost : 0;
    }

    /** No discounts in the demo (codes come in stage 9). */
    public function discountTotal(): int
    {
        return 0;
    }

    public function grandTotal(): int
    {
        return $this->subtotal() + ($this->shippingTotal() ?? 0) - $this->discountTotal();
    }

    /** At least one line can be bought. */
    public function isOrderable(): bool
    {
        return $this->subtotal() > 0;
    }

    /** Some line is not exactly as the customer asked: the cart should show what changed. */
    public function hasChanges(): bool
    {
        foreach ($this->lines as $line) {
            if ($line->status !== CartLineStatus::Ok) {
                return true;
            }
        }

        return false;
    }
}
