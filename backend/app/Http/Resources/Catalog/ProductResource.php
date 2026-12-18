<?php

namespace App\Http\Resources\Catalog;

use App\Models\OilSpec;
use App\Models\Product;
use Illuminate\Http\Request;

/**
 * Product page: the card fields plus description, specs, product-level oil
 * specs and the active variants (load activeVariants, never variants, so
 * inactive variants are not shown).
 *
 * @mixin Product
 */
class ProductResource extends ProductListResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'description' => $this->description,
            'specs' => $this->specs,
            'oil' => $this->whenLoaded('oilSpec', fn (OilSpec $spec) => [
                'engine_type' => $spec->engine_type->value,
                'engine_type_label' => $spec->engine_type->label(),
                'viscosity' => $spec->viscosity,
                'api_grade' => $spec->api_grade,
                'jaso_grade' => $spec->jaso_grade,
                'base_type' => $spec->base_type->value,
                'base_type_label' => $spec->base_type->label(),
            ]),
            'variants' => VariantResource::collection($this->whenLoaded('activeVariants')),
        ];
    }
}
