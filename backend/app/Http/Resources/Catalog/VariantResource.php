<?php

namespace App\Http\Resources\Catalog;

use App\Models\OilVariantSpec;
use App\Models\ProductVariant;
use App\Models\TireSpec;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A purchasable variant. stock_quantity is never exposed: customers see
 * in_stock and max_orderable (stock capped at catalog.max_order_quantity).
 * A type spec appears only when the caller eager-loaded it and the variant
 * has one, so a tire variant never carries an empty "oil" key (and vice versa).
 *
 * @mixin ProductVariant
 */
class VariantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'label' => $this->label,
            'price' => $this->price,
            'compare_at_price' => $this->compare_at_price,
            'in_stock' => $this->isInStock(),
            'max_orderable' => $this->maxOrderable(),
            'tire' => $this->whenSpec('tireSpec', fn (TireSpec $spec) => [
                'size' => $spec->size,
                'width' => $spec->displayWidth(),
                'aspect_ratio' => $spec->aspect_ratio,
                'rim_diameter' => $spec->rim_diameter,
                'position' => $spec->position->value,
                'position_label' => $spec->position->label(),
                'tube_type' => $spec->tube_type->value,
                'tube_type_label' => $spec->tube_type->label(),
                'load_index' => $spec->load_index,
                'speed_rating' => $spec->speed_rating,
            ]),
            'oil' => $this->whenSpec('oilVariantSpec', fn (OilVariantSpec $spec) => [
                'volume_ml' => $spec->volume_ml,
                'volume' => $spec->displayVolume(),
            ]),
        ];
    }

    /**
     * The spec when its relation is loaded and present; otherwise the key is left out.
     */
    private function whenSpec(string $relation, callable $format): mixed
    {
        return $this->when(
            $this->relationLoaded($relation) && $this->getRelation($relation) !== null,
            fn () => $format($this->getRelation($relation)),
        );
    }
}
