<?php

namespace Database\Factories;

use App\Enums\OilBaseType;
use App\Enums\OilEngineType;
use App\Models\OilSpec;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OilSpec>
 */
class OilSpecFactory extends Factory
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
            'engine_type' => OilEngineType::FourStroke,
            'viscosity' => '10W-40',
            'api_grade' => 'SL',
            'jaso_grade' => 'MA2',
            'base_type' => OilBaseType::SemiSynthetic,
        ];
    }
}
