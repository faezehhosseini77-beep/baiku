<?php

namespace App\Http\Resources\Cart;

use App\Http\Resources\Catalog\VariantResource;
use App\Services\Cart\CartQuote;
use App\Services\Cart\QuoteLine;
use App\Services\Shipping\ShippingOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The priced cart. Every amount is the server's; the cart and checkout pages show only this.
 * An unavailable line carries no product data; others carry what the cart needs to draw
 * itself (name, photo, label, specs) and, like the catalog, max_orderable instead of stock.
 * shipping_total is null until a method is chosen; shipping_options needs the province and city.
 *
 * @property-read CartQuote $resource
 */
class CartQuoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $quote = $this->resource;

        return [
            'items' => array_map(fn (QuoteLine $line) => $this->line($line, $request), $quote->lines),
            'subtotal' => $quote->subtotal(),
            'shipping_options' => array_map(fn (ShippingOption $option) => [
                'method' => $option->method->value,
                'label' => $option->method->label(),
                'collect' => $option->method->isCollect(),
                'cost' => $option->cost,
            ], $quote->shippingOptions),
            'shipping_method' => $quote->shipping?->method->value,
            'shipping_total' => $quote->shippingTotal(),
            'discount_total' => $quote->discountTotal(),
            'grand_total' => $quote->grandTotal(),
            'orderable' => $quote->isOrderable(),
            'has_changes' => $quote->hasChanges(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function line(QuoteLine $line, Request $request): array
    {
        $common = [
            'variant_id' => $line->variantId,
            'status' => $line->status->value,
            'status_label' => $line->status->label(),
            'requested_quantity' => $line->requestedQuantity,
            'quantity' => $line->quantity,
        ];

        if ($line->variant === null) {
            return $common;
        }

        $product = $line->variant->product;

        return [
            ...$common,
            'unit_price' => $line->unitPrice,
            'line_total' => $line->lineTotal(),
            'product' => [
                'id' => $product->id,
                'slug' => $product->slug,
                'name' => $product->name,
                'kind' => $product->category->kind->value,
                'is_demo' => $product->is_demo,
                'image' => $product->photoUrls()->first()['card'] ?? null,
            ],
            'variant' => VariantResource::make($line->variant)->toArray($request),
        ];
    }
}
