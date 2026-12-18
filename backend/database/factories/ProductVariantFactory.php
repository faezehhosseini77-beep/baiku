<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProductVariant>
 */
class ProductVariantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'sku' => 'SKU-'.Str::upper(Str::random(12)),
            'label' => null,
            'price' => fake()->numberBetween(100, 5_000) * 1_000,
            'compare_at_price' => null,
            'stock_quantity' => 10,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    /**
     * An inactive variant (a draft may have price 0).
     */
    public function draft(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
