<?php

namespace App\Http\Resources\Catalog;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Product card in listings. Fields that need a query appear only when the
 * caller provided them, so nothing is lazy-loaded here (no N+1):
 * - price: min_price (Product::withMinActivePrice or the filtered minimum)
 * - in_stock: Product::withInStock
 * - kind, category, brand, primary_variant: eager-loaded relations
 * - oil: product-level oil spec, when oilSpec is loaded and the product has one
 *
 * @mixin Product
 */
class ProductListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'kind' => $this->whenLoaded('category', fn (Category $category) => $category->kind->value),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'brand' => BrandResource::make($this->whenLoaded('brand')),
            'price' => $this->whenHas('min_price', fn ($price) => $price === null ? null : (int) $price),
            'in_stock' => $this->whenHas('in_stock', fn ($inStock) => (bool) $inStock),
            'is_featured' => $this->is_featured,
            'is_demo' => $this->is_demo,
            'added_at' => $this->created_at?->toDateString(),
            // The main photo (the first one) at card size; null when the product has none yet.
            'image' => $this->whenLoaded('media', fn () => $this->photoUrls()->first()['card'] ?? null),
            'primary_variant' => VariantResource::make($this->whenLoaded('primaryVariant')),
            'oil' => $this->oilSpecArray(),
        ];
    }

    /**
     * The product-level oil spec; left out when not loaded or when the product has none
     * (a tire in a mixed listing never carries "oil": null).
     */
    protected function oilSpecArray(): mixed
    {
        return $this->when(
            $this->relationLoaded('oilSpec') && $this->oilSpec !== null,
            fn () => [
                'engine_type' => $this->oilSpec->engine_type?->value,
                'engine_type_label' => $this->oilSpec->engine_type?->label(),
                'viscosity' => $this->oilSpec->viscosity,
                'api_grade' => $this->oilSpec->api_grade,
                'jaso_grade' => $this->oilSpec->jaso_grade,
                'base_type' => $this->oilSpec->base_type?->value,
                'base_type_label' => $this->oilSpec->base_type?->label(),
            ],
        );
    }
}
