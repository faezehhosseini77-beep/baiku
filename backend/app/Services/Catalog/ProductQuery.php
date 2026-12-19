<?php

namespace App\Services\Catalog;

use App\Enums\CategoryKind;
use App\Enums\OilBaseType;
use App\Enums\OilEngineType;
use App\Enums\TirePosition;
use App\Enums\TubeType;
use App\Models\Category;
use App\Models\OilVariantSpec;
use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Validation\Rule;

/**
 * The product listing of GET /api/v1/products (architecture B-5-2).
 *
 * - A "valid variant" is an active variant of an active product in a visible category.
 * - Every variant-level condition (tire specs, oil volume, price range, in stock)
 *   is checked together on ONE valid variant: they all sit in a single EXISTS
 *   subquery on product_variants, with the spec tables correlated to that same row.
 * - Product-level conditions (brand, oil specs, search) are checked on the product.
 * - Several values of one filter are OR-ed, different filters are AND-ed.
 * - The product query never joins variants, so each product appears once.
 * - price = the lowest price among the matching variants; primary_variant = the
 *   first matching variant in display order.
 *
 * $criteria keys: category (?Category), filters (array<key, list>), q (?string),
 * price_min, price_max (?int), in_stock (bool), sort (string), per_page (int).
 */
class ProductQuery
{
    public const SORTS = ['popular', 'newest', 'price_asc', 'price_desc'];

    public const DEFAULT_SORT = 'popular';

    /** Tire filters checked on the variant: filter key => tire_specs column. */
    private const TIRE_VARIANT_FILTERS = [
        'width' => 'width',
        'aspect' => 'aspect_ratio',
        'rim' => 'rim_diameter',
        'size' => 'size',
        'position' => 'position',
        'tube_type' => 'tube_type',
    ];

    /** Oil filters checked on the product: filter key => oil_specs column. */
    private const OIL_PRODUCT_FILTERS = [
        'engine_type' => 'engine_type',
        'viscosity' => 'viscosity',
        'api' => 'api_grade',
        'jaso' => 'jaso_grade',
        'base' => 'base_type',
    ];

    /** Oil filters checked on the variant: filter key => oil_variant_specs column. */
    private const OIL_VARIANT_FILTERS = [
        'volume' => 'volume_ml',
    ];

    /** Shortest compacted word that may match search_compact (same rule as the frontend). */
    private const MIN_COMPACT_LENGTH = 3;

    /**
     * Filter keys allowed for a kind; without a category only brand is allowed.
     *
     * @return array<int, string>
     */
    public static function filterKeys(?CategoryKind $kind): array
    {
        return match ($kind) {
            CategoryKind::Tire => [...array_keys(self::TIRE_VARIANT_FILTERS), 'brand'],
            CategoryKind::Oil => [...array_keys(self::OIL_PRODUCT_FILTERS), ...array_keys(self::OIL_VARIANT_FILTERS), 'brand'],
            default => ['brand'],
        };
    }

    /**
     * Validation rules for each value of each allowed filter (values arrive as lists).
     *
     * @return array<string, array<int, mixed>>
     */
    public static function filterRules(?CategoryKind $kind): array
    {
        $valueRules = [
            'brand' => ['string', 'max:100'],
            'width' => ['numeric', 'min:0', 'max:999'],
            'aspect' => ['integer', 'min:0', 'max:999'],
            'rim' => ['integer', 'min:0', 'max:99'],
            'size' => ['string', 'max:32'],
            'position' => [Rule::enum(TirePosition::class)],
            'tube_type' => [Rule::enum(TubeType::class)],
            'engine_type' => [Rule::enum(OilEngineType::class)],
            'viscosity' => ['string', 'max:20'],
            'api' => ['string', 'max:20'],
            'jaso' => ['string', 'max:20'],
            'base' => [Rule::enum(OilBaseType::class)],
            'volume' => ['string', 'regex:/^\d+(\.\d+)?L$/i'],
        ];

        $rules = [];

        foreach (self::filterKeys($kind) as $key) {
            $rules["filter.{$key}"] = ['sometimes', 'array', 'list', 'min:1', 'max:20'];
            $rules["filter.{$key}.*"] = ['required', ...$valueRules[$key]];
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    public function paginate(array $criteria): LengthAwarePaginator
    {
        $category = $criteria['category'] ?? null;
        $matching = fn (Builder|Relation $variants) => $this->matchingVariants($variants, $criteria);

        $query = Product::query()
            ->where('products.is_active', true)
            ->whereHas('variants', $matching)
            ->withMin(['variants as min_price' => $matching], 'price')
            ->withInStock()
            ->with(['category', 'brand', 'activeVariants' => $matching, ...Product::photosRelation(), ...$this->specRelations($category?->kind)]);

        $this->applyCategory($query, $category);
        $this->applyProductFilters($query, $criteria['filters'] ?? []);
        $this->applySearch($query, $criteria['q'] ?? null);
        $this->applySort($query, $criteria['sort'] ?? self::DEFAULT_SORT);

        $page = $query->paginate((int) $criteria['per_page']);

        // The card shows the first matching variant; the full matching list is not sent.
        $page->getCollection()->each(function (Product $product) {
            $product->setRelation('primaryVariant', $product->activeVariants->first());
            $product->unsetRelation('activeVariants');
        });

        return $page;
    }

    /**
     * All variant-level conditions, applied to one product_variants row.
     *
     * @param  array<string, mixed>  $criteria
     */
    private function matchingVariants(Builder|Relation $variants, array $criteria): void
    {
        $filters = $criteria['filters'] ?? [];

        $variants->where('product_variants.is_active', true);

        if (isset($criteria['price_min'])) {
            $variants->where('product_variants.price', '>=', $criteria['price_min']);
        }

        if (isset($criteria['price_max'])) {
            $variants->where('product_variants.price', '<=', $criteria['price_max']);
        }

        if (! empty($criteria['in_stock'])) {
            $variants->where('product_variants.stock_quantity', '>', 0);
        }

        $tire = array_intersect_key($filters, self::TIRE_VARIANT_FILTERS);

        if ($tire !== []) {
            $variants->whereHas('tireSpec', function (Builder $spec) use ($tire) {
                foreach ($tire as $key => $values) {
                    $spec->whereIn(self::TIRE_VARIANT_FILTERS[$key], $this->tireValues($key, $values));
                }
            });
        }

        if (isset($filters['volume'])) {
            $variants->whereHas('oilVariantSpec', fn (Builder $spec) => $spec->whereIn(
                'volume_ml',
                array_map(fn (string $volume) => OilVariantSpec::parseVolume($volume), $filters['volume']),
            ));
        }
    }

    /**
     * @param  array<int, string>  $values
     * @return array<int, int|string>
     */
    private function tireValues(string $key, array $values): array
    {
        return array_map(fn (string $value) => match ($key) {
            'width' => number_format((float) $value, 2, '.', ''),
            'aspect', 'rim' => (int) $value,
            'size' => SearchTextBuilder::normalize($value),
            default => $value,
        }, $values);
    }

    /**
     * A category also lists the products of its visible subcategories.
     */
    private function applyCategory(Builder $query, ?Category $category): void
    {
        if ($category === null) {
            $query->whereHas('category', fn (Builder $visible) => $visible->visible());

            return;
        }

        $ids = $category->children()->where('is_active', true)->pluck('id')->push($category->id);

        $query->whereIn('products.category_id', $ids->all());
    }

    /**
     * @param  array<string, array<int, string>>  $filters
     */
    private function applyProductFilters(Builder $query, array $filters): void
    {
        if (isset($filters['brand'])) {
            $query->whereHas('brand', fn (Builder $brand) => $brand->whereIn('slug', $filters['brand']));
        }

        $oil = array_intersect_key($filters, self::OIL_PRODUCT_FILTERS);

        if ($oil !== []) {
            $query->whereHas('oilSpec', function (Builder $spec) use ($oil) {
                foreach ($oil as $key => $values) {
                    $spec->whereIn(self::OIL_PRODUCT_FILTERS[$key], array_map(
                        fn (string $value) => in_array($key, ['viscosity', 'api', 'jaso'], true) ? SearchTextBuilder::normalize($value) : $value,
                        $values,
                    ));
                }
            });
        }
    }

    /**
     * Same rule as the frontend: every word must appear in search_text, or, when
     * its compact form has at least 3 characters, in search_compact ("10w40" finds "10W-40").
     */
    private function applySearch(Builder $query, ?string $q): void
    {
        $q = SearchTextBuilder::normalize((string) $q);

        if ($q === '') {
            return;
        }

        foreach (array_unique(explode(' ', $q)) as $word) {
            $compact = SearchTextBuilder::compact($word);

            $query->where(function (Builder $match) use ($word, $compact) {
                $match->where('products.search_text', 'like', '%'.self::escapeLike($word).'%');

                if (mb_strlen($compact) >= self::MIN_COMPACT_LENGTH) {
                    $match->orWhere('products.search_compact', 'like', '%'.self::escapeLike($compact).'%');
                }
            });
        }
    }

    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'newest' => $query->orderByDesc('products.created_at')->orderByDesc('products.id'),
            'price_asc' => $query->orderBy('min_price')->orderBy('products.id'),
            'price_desc' => $query->orderByDesc('min_price')->orderByDesc('products.id'),
            default => $query->orderByDesc('products.sales_count')->orderByDesc('products.id'),
        };
    }

    /**
     * Spec relations for the cards: only the kind's own tables (oils also need the
     * product-level oil spec), all of them when listing every kind.
     *
     * @return array<int, string>
     */
    private function specRelations(?CategoryKind $kind): array
    {
        return match ($kind) {
            CategoryKind::Tire => ['activeVariants.tireSpec'],
            CategoryKind::Oil => ['oilSpec', 'activeVariants.oilVariantSpec'],
            CategoryKind::Part, CategoryKind::Accessory => [],
            null => ['oilSpec', 'activeVariants.tireSpec', 'activeVariants.oilVariantSpec'],
        };
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
