<?php

namespace App\Http\Resources\Orders;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of "my orders". Amounts and names come from the order's snapshot.
 * items_count needs withCount('items'). can_pay: still awaiting payment and within its hold, so the
 * site shows a "pay" button. payment_seconds_left is counted by the server, because the
 * customer's clock may be wrong.
 *
 * @mixin Order
 */
class OrderListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'order_number' => $this->order_number,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'payment_method' => $this->payment_method->value,
            'payment_method_label' => $this->payment_method->label(),
            'grand_total' => $this->grand_total,
            'items_count' => $this->whenCounted('items'),
            'placed_at' => $this->placed_at->toIso8601String(),
            'can_pay' => $this->isAwaitingPayment(),
            'payment_expires_at' => $this->isAwaitingPayment() ? $this->payment_expires_at->toIso8601String() : null,
            'payment_seconds_left' => $this->isAwaitingPayment() ? (int) now()->diffInSeconds($this->payment_expires_at) : null,
            'paid_at' => $this->paid_at?->toIso8601String(),
        ];
    }
}
