<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A pending attempt for an unpaid order, for the amount of the order.
 *
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'driver' => 'fake',
            'amount' => fn (array $attributes) => max(1, Order::query()->find($attributes['order_id'])?->grand_total ?? 1),
            'authority' => 'FAKE'.Str::upper(Str::random(20)),
        ];
    }
}
