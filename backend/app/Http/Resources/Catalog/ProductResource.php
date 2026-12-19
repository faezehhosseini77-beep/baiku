<?php

namespace App\Http\Resources\Catalog;

use App\Models\Product;
use Illuminate\Http\Request;

/**
 * Product page: the card fields plus description, specs, product-level oil
 * specs, the ordered photos and the active variants (load activeVariants, never variants, so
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
            // Every photo in display order (the first is the main one), at card and large size.
            'images' => $this->whenLoaded('media', fn () => $this->photoUrls()->all()),
            'variants' => VariantResource::collection($this->whenLoaded('activeVariants')),
        ];
    }
}
