<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\OilSpec;
use App\Models\OilVariantSpec;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\TireSpec;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Factory products leave search_text empty; tests that need it
 * use App\Services\Catalog\ProductWriter instead.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'brand_id' => null,
            'name' => fake()->words(3, true),
            'slug' => fake()->unique()->slug(3),
            'description' => null,
            'specs' => null,
            'search_text' => '',
            'search_compact' => '',
            'is_active' => true,
            'is_featured' => false,
            'is_demo' => false,
            'sales_count' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    /**
     * A tire product with one active variant and its tire specs.
     */
    public function tire(): static
    {
        return $this->state(fn (array $attributes) => [
            'category_id' => Category::factory()->tire(),
        ])->afterCreating(function (Product $product) {
            $variant = ProductVariant::factory()->for($product)->create();
            TireSpec::factory()->for($variant, 'variant')->create();
        });
    }

    /**
     * An oil product with its oil specs and one active 1L variant.
     */
    public function oil(): static
    {
        return $this->state(fn (array $attributes) => [
            'category_id' => Category::factory()->oil(),
        ])->afterCreating(function (Product $product) {
            OilSpec::factory()->for($product)->create();
            $variant = ProductVariant::factory()->for($product)->create();
            OilVariantSpec::factory()->for($variant, 'variant')->create();
        });
    }
}
