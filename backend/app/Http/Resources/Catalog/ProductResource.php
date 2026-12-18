<?php

namespace App\Http\Resources\Catalog;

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
        // Same fields as the card, but description, specs and oil come before the variants.
        $card = parent::toArray($request);
        unset($card['oil']);

        return [
            ...$card,
            'description' => $this->description,
            'specs' => $this->specs,
            'oil' => $this->oilSpecArray(),
            'variants' => VariantResource::collection($this->whenLoaded('activeVariants')),
        ];
    }
}
