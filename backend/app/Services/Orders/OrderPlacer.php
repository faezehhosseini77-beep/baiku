<?php

namespace App\Services\Orders;

use App\Enums\CartLineStatus;
use App\Enums\PaymentMethod;
use App\Enums\ShippingMethod;
use App\Enums\ShippingZone;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Cart\CartQuote;
use App\Services\Cart\QuoteLine;
use App\Services\Shipping\ShippingRates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Checkout (architecture B-6-3), in one transaction:
 *
 * 1. The same user and Idempotency-Key return the order they already created.
 * 2. The requested variants are locked with lockForUpdate in ascending id order
 *    (the order OrderStatusChanger uses too, so the two never deadlock).
 * 3. Availability, stock and prices are checked again on the locked rows with the same
 *    rules as the cart quote: any line that is not "ok" stops checkout (cart_changed).
 * 4. The server total is compared with the total the customer confirmed (price_changed).
 *    The shipping method is priced again too, for the zone of the address.
 * 5. Stock is taken only "where stock_quantity >= quantity", so it can never go below
 *    zero even if the lock were missing; sales_count goes up; the order and its
 *    snapshot lines are written.
 *
 * Any conflict throws OrderConflict and nothing is written. Payment is online only (stage 10):
 * the stock is reserved at once and the order starts as awaiting_payment, held for
 * payment.hold_minutes (payment_expires_at); an unpaid order is cancelled and its stock returned
 * when the hold runs out. No notification is sent (D22).
 */
class OrderPlacer
{
    public function __construct(private readonly ShippingRates $rates) {}

    /**
     * @param  list<array{variant_id: int, quantity: int}>  $lines
     * @param  array{recipient_name: string, recipient_phone: string, province: string, city: string, postal_code: string, address_line: string, customer_note: ?string}  $address
     *
     * @throws OrderConflict
     */
    public function place(
        User $user,
        string $idempotencyKey,
        array $lines,
        int $expectedTotal,
        array $address,
        PaymentMethod $paymentMethod,
        ShippingMethod $shippingMethod,
    ): PlacedOrder {
        if ($existing = $this->existing($user, $idempotencyKey)) {
            return new PlacedOrder($existing, false);
        }

        try {
            $order = DB::transaction(fn () => $this->create($user, $idempotencyKey, $lines, $expectedTotal, $address, $paymentMethod, $shippingMethod));
        } catch (UniqueConstraintViolationException $e) {
            // The same key arrived twice at once and the other request won.
            $existing = $this->existing($user, $idempotencyKey);
            if ($existing === null) {
                throw $e;
            }

            return new PlacedOrder($existing, false);
        }

        return new PlacedOrder($order, true);
    }

    /**
     * Called right after the variants are locked. Does nothing; the concurrency test
     * overrides it to hold the lock and prove a second checkout waits.
     */
    protected function afterLocking(): void {}

    private function existing(User $user, string $idempotencyKey): ?Order
    {
        return $user->orders()->where('idempotency_key', $idempotencyKey)->first();
    }

    /**
     * @param  list<array{variant_id: int, quantity: int}>  $lines
     * @param  array<string, ?string>  $address
     */
    private function create(User $user, string $idempotencyKey, array $lines, int $expectedTotal, array $address, PaymentMethod $paymentMethod, ShippingMethod $shippingMethod): Order
    {
        $ids = array_map(fn (array $line) => $line['variant_id'], $lines);
        sort($ids);

        $locked = ProductVariant::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $this->afterLocking();

        $buyableIds = ProductVariant::query()
            ->whereKey($ids)
            ->where('is_active', true)
            ->whereHas('product', fn (Builder $product) => $product->visible())
            ->pluck('id')
            ->all();

        $locked->load(['product.category', 'product.brand', 'product.oilSpec', 'tireSpec', 'oilVariantSpec']);

        $options = $this->rates->options(ShippingZone::of($address['province'], $address['city']));
        $shipping = ShippingRates::pick($options, $shippingMethod)
            ?? throw new InvalidArgumentException('This shipping method is not offered for the address.');

        $quote = new CartQuote(
            array_map(fn (array $line) => QuoteLine::for(
                $line['variant_id'],
                $line['quantity'],
                in_array($line['variant_id'], $buyableIds, true) ? $locked->get($line['variant_id']) : null,
            ), $lines),
            $options,
            $shipping,
        );

        foreach ($quote->lines as $line) {
            if ($line->status !== CartLineStatus::Ok) {
                throw new OrderConflict(OrderConflict::CART_CHANGED);
            }
        }

        if ($quote->grandTotal() !== $expectedTotal) {
            throw new OrderConflict(OrderConflict::PRICE_CHANGED);
        }

        $this->takeStock($quote);

        $order = Order::query()->create([
            ...$address,
            'user_id' => $user->id,
            'payment_method' => $paymentMethod,
            'shipping_method' => $shippingMethod->value,
            'shipping_label' => $shippingMethod->label(),
            'shipping_collect' => $shippingMethod->isCollect(),
            'subtotal' => $quote->subtotal(),
            'shipping_total' => $quote->shippingTotal(),
            'discount_total' => $quote->discountTotal(),
            'grand_total' => $quote->grandTotal(),
            'idempotency_key' => $idempotencyKey,
            'payment_expires_at' => now()->addMinutes((int) config('payment.hold_minutes')),
        ]);

        $order->items()->createMany(array_map(fn (QuoteLine $line) => [
            'variant_id' => $line->variantId,
            'product_name' => $line->variant->product->name,
            'variant_label' => $line->variant->fullLabel() === null ? null : mb_substr($line->variant->fullLabel(), 0, 255),
            'sku' => $line->variant->sku,
            'specs_snapshot' => OrderSnapshot::specs($line->variant),
            'unit_price' => $line->unitPrice,
            'unit_cost' => $line->variant->cost_price, // null = not known
            'quantity' => $line->quantity,
            'line_total' => $line->lineTotal(),
        ], $quote->lines));

        return $order;
    }

    private function takeStock(CartQuote $quote): void
    {
        $lines = $quote->lines;
        usort($lines, fn (QuoteLine $a, QuoteLine $b) => $a->variantId <=> $b->variantId);

        $soldPerProduct = [];

        foreach ($lines as $line) {
            $taken = ProductVariant::query()
                ->whereKey($line->variantId)
                ->where('stock_quantity', '>=', $line->quantity)
                ->decrement('stock_quantity', $line->quantity);

            if ($taken !== 1) {
                throw new OrderConflict(OrderConflict::CART_CHANGED);
            }

            $productId = $line->variant->product_id;
            $soldPerProduct[$productId] = ($soldPerProduct[$productId] ?? 0) + $line->quantity;
        }

        ksort($soldPerProduct);

        foreach ($soldPerProduct as $productId => $quantity) {
            Product::query()->whereKey($productId)->increment('sales_count', $quantity);
        }
    }
}
