<?php

namespace Database\Factories;

use App\Enums\TirePosition;
use App\Enums\TubeType;
use App\Models\ProductVariant;
use App\Models\TireSpec;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TireSpec>
 */
class TireSpecFactory extends Factory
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
            'size' => '90/90-17',
            'width' => 90,
            'aspect_ratio' => 90,
            'rim_diameter' => 17,
            'position' => TirePosition::Rear,
            'tube_type' => TubeType::Tube,
            'load_index' => null,
            'speed_rating' => null,
        ];
    }
}
