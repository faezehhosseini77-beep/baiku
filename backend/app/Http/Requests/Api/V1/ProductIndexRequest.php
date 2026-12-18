<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\StrictQueryRequest;
use App\Models\Category;
use App\Services\Catalog\ProductQuery;
use Closure;
use Illuminate\Validation\Rule;

/**
 * GET /api/v1/products: category, filter[...], q, price_min, price_max,
 * in_stock, sort, page, per_page. Which filter keys are allowed depends on the
 * kind of the requested category (ProductQuery::filterKeys); anything else is 422.
 * A filter takes one value (filter[rim]=17) or several (filter[rim][]=17&filter[rim][]=18).
 */
class ProductIndexRequest extends StrictQueryRequest
{
    private ?Category $category = null;

    private bool $categoryResolved = false;

    protected function allowedQueryKeys(): array
    {
        return [
            'category', 'q', 'price_min', 'price_max', 'in_stock', 'sort', 'page', 'per_page',
            'filter' => ProductQuery::filterKeys($this->category()?->kind),
        ];
    }

    protected function prepareForValidation(): void
    {
        $filter = $this->query('filter');

        if (is_array($filter)) {
            $this->merge(['filter' => array_map(fn ($value) => is_array($value) ? $value : [$value], $filter)]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            'category' => ['sometimes', 'string', function (string $attribute, mixed $value, Closure $fail) {
                if ($this->category() === null) {
                    $fail('The selected category is invalid.');
                }
            }],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'price_min' => ['sometimes', 'integer', 'min:0'],
            'price_max' => ['sometimes', 'integer', 'min:0', function (string $attribute, mixed $value, Closure $fail) {
                $min = $this->query('price_min');

                if (is_numeric($min) && is_numeric($value) && (int) $value < (int) $min) {
                    $fail('The price max must be greater than or equal to price min.');
                }
            }],
            'in_stock' => ['sometimes', Rule::in(['0', '1', 'true', 'false'])],
            'sort' => ['sometimes', Rule::in(ProductQuery::SORTS)],
            'filter' => ['sometimes', 'array'],
            ...ProductQuery::filterRules($this->category()?->kind),
        ];
    }

    /**
     * The visible category named by ?category=slug, or null.
     */
    public function category(): ?Category
    {
        if (! $this->categoryResolved) {
            $slug = $this->query('category');
            $this->category = is_string($slug) && $slug !== ''
                ? Category::query()->visible()->where('slug', $slug)->first()
                : null;
            $this->categoryResolved = true;
        }

        return $this->category;
    }

    /**
     * Validated input in the shape ProductQuery::paginate() expects.
     *
     * @return array<string, mixed>
     */
    public function criteria(): array
    {
        $data = $this->validated();

        return [
            'category' => $this->category(),
            'filters' => array_map(fn (array $values) => array_values(array_unique(array_map('strval', $values))), $data['filter'] ?? []),
            'q' => $data['q'] ?? null,
            'price_min' => isset($data['price_min']) ? (int) $data['price_min'] : null,
            'price_max' => isset($data['price_max']) ? (int) $data['price_max'] : null,
            'in_stock' => in_array($data['in_stock'] ?? '0', ['1', 'true'], true),
            'sort' => $data['sort'] ?? ProductQuery::DEFAULT_SORT,
            'per_page' => $this->perPage(),
        ];
    }
}
