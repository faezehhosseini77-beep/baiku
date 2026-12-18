<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CategoryKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ProductShowRequest;
use App\Http\Resources\Catalog\ProductResource;
use App\Models\Product;

class ProductController extends Controller
{
    /**
     * One visible product with its active variants. Anything the customer may
     * not see (inactive product, hidden category, no active variant) is a 404.
     * The number of queries does not depend on the number of variants.
     */
    public function show(ProductShowRequest $request, string $slug): ProductResource
    {
        $product = Product::query()
            ->visible()
            ->withMinActivePrice()
            ->withInStock()
            ->with(['category', 'brand', 'activeVariants'])
            ->where('slug', $slug)
            ->first();

        abort_if($product === null, 404, 'Product not found.');

        // Only the spec tables of this product's kind are queried; loadMissing keeps
        // the already loaded activeVariants instead of fetching them again.
        $product->loadMissing(match ($product->category->kind) {
            CategoryKind::Tire => ['activeVariants.tireSpec'],
            CategoryKind::Oil => ['oilSpec', 'activeVariants.oilVariantSpec'],
            default => [],
        });

        return ProductResource::make($product);
    }
}
