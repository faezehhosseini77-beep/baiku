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
            'primary_variant' => VariantResource::make($this->whenLoaded('primaryVariant')),
        ];
    }
}
