<?php

namespace App\Services\Orders;

use App\Models\ProductVariant;

/**
 * What an order line keeps about its variant's specs. Labels are copied too, so an old
 * order reads the same even if a label or the catalog changes later.
 *
 * Needs product.category, product.brand, product.oilSpec, tireSpec and oilVariantSpec loaded.
 */
final class OrderSnapshot
{
    /**
     * @return array<string, mixed>
     */
    public static function specs(ProductVariant $variant): array
    {
        $product = $variant->product;
        $tire = $variant->tireSpec;
        $oil = $product->oilSpec;
        $volume = $variant->oilVariantSpec;

        return array_filter([
            'kind' => $product->category->kind->value,
            'brand' => $product->brand?->name,
            'tire' => $tire === null ? null : [
                'size' => $tire->size,
                'width' => $tire->displayWidth(),
                'aspect_ratio' => $tire->aspect_ratio,
                'rim_diameter' => $tire->rim_diameter,
                'position' => $tire->position->value,
                'position_label' => $tire->position->label(),
                'tube_type' => $tire->tube_type->value,
                'tube_type_label' => $tire->tube_type->label(),
                'load_index' => $tire->load_index,
                'speed_rating' => $tire->speed_rating,
            ],
            'oil' => $oil === null && $volume === null ? null : array_filter([
                'volume_ml' => $volume?->volume_ml,
                'volume' => $volume?->displayVolume(),
                'viscosity' => $oil?->viscosity,
                'engine_type' => $oil?->engine_type->value,
                'engine_type_label' => $oil?->engine_type->label(),
                'api_grade' => $oil?->api_grade,
                'jaso_grade' => $oil?->jaso_grade,
                'base_type' => $oil?->base_type->value,
                'base_type_label' => $oil?->base_type->label(),
            ], fn ($value) => $value !== null),
        ], fn ($value) => $value !== null);
    }
}
