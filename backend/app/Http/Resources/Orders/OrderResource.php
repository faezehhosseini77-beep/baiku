<?php

namespace App\Http\Resources\Orders;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Http\Request;

/**
 * One order with its address and lines, all from the snapshot: renaming, repricing or
 * archiving a variant later changes nothing here. No variant ids or stock are shown.
 * last_payment (with latestPayment loaded) is the newest attempt, for the result page; the
 * gateway's ids and the card number are not shown.
 *
 * @mixin Order
 */
class OrderResource extends OrderListResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'subtotal' => $this->subtotal,
            // null for an order from before shipping methods
            'shipping' => $this->shipping_method === null ? null : [
                'method' => $this->shipping_method,
                'label' => $this->shipping_label,
                'collect' => $this->shipping_collect,
            ],
            'shipping_total' => $this->shipping_total,
            'discount_total' => $this->discount_total,
            'recipient' => [
                'name' => $this->recipient_name,
                'phone' => $this->recipient_phone,
                'province' => $this->province,
                'city' => $this->city,
                'postal_code' => $this->postal_code,
                'address_line' => $this->address_line,
            ],
            'customer_note' => $this->customer_note,
            'last_payment' => $this->whenLoaded('latestPayment', fn () => $this->latestPayment === null ? null : [
                'status' => $this->latestPayment->status->value,
                'status_label' => $this->latestPayment->status->label(),
                'message' => $this->latestPayment->status->customerMessage(),
                'ref_id' => $this->latestPayment->ref_id,
            ]),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (OrderItem $item) => [
                'product_name' => $item->product_name,
                'variant_label' => $item->variant_label,
                'sku' => $item->sku,
                'specs' => $item->specs_snapshot,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'line_total' => $item->line_total,
            ])->all()),
        ];
    }
}
