<?php

namespace Database\Factories;

use App\Enums\CategoryKind;
use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'parent_id' => null,
            'kind' => CategoryKind::Part,
            'slug' => fake()->unique()->slug(3),
            'name' => fake()->words(2, true),
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    public function tire(): static
    {
        return $this->state(fn (array $attributes) => ['kind' => CategoryKind::Tire]);
    }

    public function oil(): static
    {
        return $this->state(fn (array $attributes) => ['kind' => CategoryKind::Oil]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    /**
     * A subcategory: it always takes its parent's kind.
     */
    public function childOf(Category $parent): static
    {
        return $this->state(fn (array $attributes) => [
            'parent_id' => $parent->id,
            'kind' => $parent->kind,
        ]);
    }
}
