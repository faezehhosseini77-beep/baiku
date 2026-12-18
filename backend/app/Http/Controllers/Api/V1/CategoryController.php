<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CategoryFiltersRequest;
use App\Http\Requests\Api\V1\CategoryIndexRequest;
use App\Http\Resources\Catalog\CategoryResource;
use App\Models\Category;
use App\Services\Catalog\FilterOptions;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CategoryController extends Controller
{
    /**
     * Active root categories in menu order, each with its active children.
     * Two queries whatever the number of categories.
     */
    public function index(CategoryIndexRequest $request): AnonymousResourceCollection
    {
        $categories = Category::query()
            ->whereNull('parent_id')
            ->where('is_active', true)
            ->with(['children' => fn (HasMany $children) => $children
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return CategoryResource::collection($categories);
    }

    /**
     * Filter groups, values and product counts for one visible category.
     */
    public function filters(CategoryFiltersRequest $request, FilterOptions $options, string $slug): JsonResponse
    {
        $category = Category::query()->visible()->where('slug', $slug)->first();

        abort_if($category === null, 404, 'Category not found.');

        return response()->json([
            'data' => [
                'category' => CategoryResource::make($category),
                ...$options->for($category),
            ],
        ]);
    }
}
