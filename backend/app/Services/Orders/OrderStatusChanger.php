<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

/**
 * The only way to change an order's status (architecture B-4-4).
 *
 * Runs in one transaction with the order row locked, so two staff members acting at once
 * cannot both cancel it (and return the stock twice). Cancelling returns each line's
 * quantity to its variant, archived or not, and takes it back out of the product's
 * sales_count, which checkout raised. Variants are locked in ascending id order, the
 * same order checkout uses, so the two never deadlock.
 *
 * change() is for staff and the expiry task: it never marks an order paid. Only markPaid(),
 * called by the payment service after a verified payment, moves awaiting_payment to pending.
 */
class OrderStatusChanger
{
    /**
     * @throws InvalidOrderTransition
     */
    public function change(Order $order, OrderStatus $to): Order
    {
        return DB::transaction(function () use ($order, $to) {
            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->status->staffCanMoveTo($to)) {
                throw new InvalidOrderTransition($locked->status, $to);
            }

            if ($to === OrderStatus::Cancelled) {
                $this->returnStock($locked);
            }

            Order::allowingStatusChange(function () use ($locked, $to) {
                $locked->status = $to;
                $locked->save();
            });

            $order->setRawAttributes($locked->getAttributes(), true);

            return $order;
        });
    }

    /**
     * Marks an unpaid order paid (awaiting_payment → pending) and sets paid_at. The caller
     * has verified the payment with the gateway; this only refuses an order that is not
     * awaiting payment any more (already paid, cancelled or expired), under the row lock.
     *
     * @throws InvalidOrderTransition
     */
    public function markPaid(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== OrderStatus::AwaitingPayment) {
                throw new InvalidOrderTransition($locked->status, OrderStatus::Pending);
            }

            Order::allowingStatusChange(function () use ($locked) {
                $locked->status = OrderStatus::Pending;
                $locked->paid_at = now();
                $locked->save();
            });

            $order->setRawAttributes($locked->getAttributes(), true);

            return $order;
        });
    }

    private function returnStock(Order $order): void
    {
        $lines = $order->items()->get(['variant_id', 'quantity']);
        if ($lines->isEmpty()) {
            return;
        }

        $variants = ProductVariant::query()
            ->whereKey($lines->pluck('variant_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'product_id'])
            ->keyBy('id');

        $soldPerProduct = [];

        foreach ($lines->sortBy('variant_id') as $line) {
            ProductVariant::query()->whereKey($line->variant_id)->increment('stock_quantity', $line->quantity);

            $productId = $variants[$line->variant_id]->product_id;
            $soldPerProduct[$productId] = ($soldPerProduct[$productId] ?? 0) + $line->quantity;
        }

        ksort($soldPerProduct);

        foreach ($soldPerProduct as $productId => $quantity) {
            // Never below zero, even for orders placed before sales_count was counted.
            Product::query()->whereKey($productId)->update([
                'sales_count' => DB::raw('GREATEST(CAST(sales_count AS SIGNED) - '.(int) $quantity.', 0)'),
            ]);
        }
    }
}
