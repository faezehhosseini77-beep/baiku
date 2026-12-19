<?php

namespace App\Services\Cart;

use App\Enums\CartLineStatus;
use App\Models\ProductVariant;

/**
 * One priced cart line. $variant is null when the line cannot be bought (unavailable),
 * so nothing about a hidden or archived variant reaches the response.
 *
 * The same rules decide checkout in stage 7-3, there on locked rows.
 */
final readonly class QuoteLine
{
    private function __construct(
        public int $variantId,
        public int $requestedQuantity,
        public CartLineStatus $status,
        public int $quantity,
        public ?int $unitPrice,
        public ?ProductVariant $variant,
    ) {}

    /**
     * @param  ProductVariant|null  $variant  the variant if it is buyable (active, product and category visible), else null
     */
    public static function for(int $variantId, int $requestedQuantity, ?ProductVariant $variant): self
    {
        if ($variant === null) {
            return new self($variantId, $requestedQuantity, CartLineStatus::Unavailable, 0, null, null);
        }

        // Stock capped at catalog.max_order_quantity: the exact stock never shows.
        $max = $variant->maxOrderable();

        $status = match (true) {
            $max === 0 => CartLineStatus::OutOfStock,
            $requestedQuantity > $max => CartLineStatus::QuantityReduced,
            default => CartLineStatus::Ok,
        };

        return new self($variantId, $requestedQuantity, $status, min($requestedQuantity, $max), $variant->price, $variant);
    }

    public function lineTotal(): int
    {
        return $this->quantity * ($this->unitPrice ?? 0);
    }

    public function isBuyable(): bool
    {
        return $this->quantity > 0;
    }
}
