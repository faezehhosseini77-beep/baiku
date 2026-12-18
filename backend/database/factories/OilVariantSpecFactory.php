<?php

namespace Database\Factories;

use App\Models\OilVariantSpec;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OilVariantSpec>
 */
class OilVariantSpecFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'variant_id' => ProductVariant::factory(),
            'volume_ml' => 1000,
        ];
    }
}
