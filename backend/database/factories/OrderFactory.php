<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\ShippingMethod;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\OrderStatusChanger;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Orders made by the factory are awaiting payment with a hold of payment.hold_minutes, like
 * every new order; paid() marks them paid, and other statuses are reached only through
 * OrderStatusChanger.
 *
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'payment_method' => PaymentMethod::Online,
            'subtotal' => 0,
            'shipping_total' => 0,
            'discount_total' => 0,
            'grand_total' => 0,
            'recipient_name' => 'گیرنده آزمایشی',
            'recipient_phone' => '0912'.fake()->numerify('#######'),
            'province' => 'تهران',
            'city' => 'تهران',
            'postal_code' => fake()->numerify('##########'),
            'address_line' => 'خیابان نمونه، پلاک ۱',
            'customer_note' => null,
            'idempotency_key' => (string) Str::uuid(),
            'payment_expires_at' => fn () => now()->addMinutes((int) config('payment.hold_minutes')),
        ];
    }

    /** With a chosen shipping method; without this an order is like one from before methods. */
    public function shippedBy(ShippingMethod $method): static
    {
        return $this->state(fn () => [
            'shipping_method' => $method->value,
            'shipping_label' => $method->label(),
            'shipping_collect' => $method->isCollect(),
        ]);
    }

    /** Paid (pending, waiting for the shop), as after a verified payment. */
    public function paid(): static
    {
        return $this->afterCreating(fn (Order $order) => app(OrderStatusChanger::class)->markPaid($order));
    }

    /** Unpaid, and its payment hold has already run out. */
    public function expired(): static
    {
        return $this->state(fn () => ['payment_expires_at' => now()->subMinute()]);
    }

    /**
     * Adds one line per [variant, quantity] with a snapshot of the variant, and sets the totals.
     *
     * @param  list<array{0: ProductVariant, 1: int}>  $lines
     */
    public function withLines(array $lines, int $shipping = 0): static
    {
        $subtotal = array_sum(array_map(fn (array $line) => $line[0]->price * $line[1], $lines));

        return $this
            ->state(fn () => [
                'subtotal' => $subtotal,
                'shipping_total' => $shipping,
                'grand_total' => $subtotal + $shipping,
            ])
            ->afterCreating(function (Order $order) use ($lines) {
                foreach ($lines as [$variant, $quantity]) {
                    OrderItem::factory()->for($order)->forVariant($variant, $quantity)->create();
                }
            });
    }
}
