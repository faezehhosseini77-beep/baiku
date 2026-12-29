<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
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
            'variant_id' => ProductVariant::factory(),
            'product_name' => 'محصول آزمایشی',
            'variant_label' => null,
            'sku' => 'SKU-TEST',
            'specs_snapshot' => null,
            'unit_price' => 100_000,
            'quantity' => 1,
            'line_total' => 100_000,
        ];
    }

    /**
     * A line that copies the variant's current name, SKU, price and cost.
     */
    public function forVariant(ProductVariant $variant, int $quantity = 1): static
    {
        return $this->state(fn () => [
            'variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'variant_label' => $variant->label,
            'sku' => $variant->sku,
            'unit_price' => $variant->price,
            'unit_cost' => $variant->cost_price,
            'quantity' => $quantity,
            'line_total' => $variant->price * $quantity,
        ]);
    }
}
