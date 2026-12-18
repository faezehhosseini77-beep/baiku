<?php

namespace App\Services\Catalog;

use App\Enums\CategoryKind;
use App\Enums\OilBaseType;
use App\Enums\OilEngineType;
use App\Enums\TirePosition;
use App\Enums\TubeType;
use App\Models\Category;
use App\Models\OilVariantSpec;
use App\Models\TireSpec;
use BackedEnum;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/v1/categories/{slug}/filters (architecture B-5-3): for every filter
 * of the category's kind, the values that exist and how many products have
 * each value in the whole category (no cross-facet counting yet).
 *
 * Products and values are counted the same way the listing filters them: an
 * active product of the category or its active subcategories, through an
 * active variant. Every "value" is exactly what /api/v1/products accepts in
 * filter[key], so the frontend can send it back unchanged.
 */
class FilterOptions
{
    /**
     * @return array<string, mixed>
     */
    public function for(Category $category): array
    {
        $ids = $category->children()->where('is_active', true)->pluck('id')->push($category->id)->all();

        $summary = $this->base($ids)
            ->selectRaw('COUNT(DISTINCT p.id) AS total')
            ->selectRaw('COUNT(DISTINCT CASE WHEN v.stock_quantity > 0 THEN p.id END) AS in_stock')
            ->selectRaw('MIN(v.price) AS min_price, MAX(v.price) AS max_price')
            ->first();

        return [
            'total' => (int) $summary->total,
            'in_stock' => (int) $summary->in_stock,
            'price' => [
                'min' => $summary->min_price === null ? null : (int) $summary->min_price,
                'max' => $summary->max_price === null ? null : (int) $summary->max_price,
            ],
            'groups' => match ($category->kind) {
                CategoryKind::Tire => $this->tireGroups($ids),
                CategoryKind::Oil => $this->oilGroups($ids),
                default => [$this->brandGroup($ids)],
            },
        ];
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function tireGroups(array $ids): array
    {
        $tire = fn () => $this->base($ids)->join('tire_specs as t', 't.variant_id', '=', 'v.id');

        $widths = $tire()
            ->selectRaw('t.width AS value, MAX(t.aspect_ratio IS NULL) AS inch, COUNT(DISTINCT p.id) AS count')
            ->groupBy('t.width')
            ->orderBy('t.width')
            ->get()
            ->map(function (object $row) {
                $value = TireSpec::formatWidth($row->value, (bool) $row->inch);

                return ['value' => $value, 'label' => $value, 'count' => (int) $row->count];
            })
            ->all();

        return [
            $this->group('width', 'پهنا (میلی‌متر)', $widths),
            $this->group('aspect', 'فاق (نسبت ارتفاع)', $this->plainValues($tire(), 't.aspect_ratio')),
            $this->group('rim', 'قطر رینگ (اینچ)', $this->plainValues($tire(), 't.rim_diameter')),
            $this->group('size', 'سایز کامل', $this->plainValues($tire(), 't.size')),
            $this->group('position', 'جلو / عقب', $this->enumValues($tire(), 't.position', TirePosition::class)),
            $this->group('tube_type', 'تیوب‌دار / بدون تیوب', $this->enumValues($tire(), 't.tube_type', TubeType::class)),
            $this->brandGroup($ids),
        ];
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function oilGroups(array $ids): array
    {
        $oil = fn () => $this->base($ids)->join('oil_specs as o', 'o.product_id', '=', 'p.id');

        $volumes = $this->base($ids)
            ->join('oil_variant_specs as ov', 'ov.variant_id', '=', 'v.id')
            ->selectRaw('ov.volume_ml AS value, COUNT(DISTINCT p.id) AS count')
            ->groupBy('ov.volume_ml')
            ->orderBy('ov.volume_ml')
            ->get()
            ->map(function (object $row) {
                $volume = (new OilVariantSpec(['volume_ml' => (int) $row->value]))->displayVolume();

                return ['value' => $volume, 'label' => $volume, 'count' => (int) $row->count];
            })
            ->all();

        return [
            $this->group('viscosity', 'گرید ویسکوزیته', $this->plainValues($oil(), 'o.viscosity')),
            $this->group('api', 'استاندارد API', $this->plainValues($oil(), 'o.api_grade')),
            $this->group('jaso', 'استاندارد JASO', $this->plainValues($oil(), 'o.jaso_grade')),
            $this->group('base', 'نوع پایه', $this->enumValues($oil(), 'o.base_type', OilBaseType::class)),
            $this->group('volume', 'حجم', $volumes),
            $this->group('engine_type', 'نوع موتور', $this->enumValues($oil(), 'o.engine_type', OilEngineType::class)),
            $this->brandGroup($ids),
        ];
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<string, mixed>
     */
    private function brandGroup(array $ids): array
    {
        $values = $this->base($ids)
            ->join('brands as b', 'b.id', '=', 'p.brand_id')
            ->selectRaw('b.slug AS value, b.name AS label, COUNT(DISTINCT p.id) AS count')
            ->groupBy('b.id', 'b.slug', 'b.name')
            ->orderBy('b.name')
            ->get()
            ->map(fn (object $row) => ['value' => $row->value, 'label' => $row->label, 'count' => (int) $row->count])
            ->all();

        return $this->group('brand', 'برند', $values);
    }

    /**
     * Active products of the given categories, one row per active variant.
     *
     * @param  array<int, int>  $ids
     */
    private function base(array $ids): Builder
    {
        return DB::table('products as p')
            ->join('product_variants as v', function (JoinClause $join) {
                $join->on('v.product_id', '=', 'p.id')->where('v.is_active', true);
            })
            ->where('p.is_active', true)
            ->whereIn('p.category_id', $ids);
    }

    /**
     * Distinct non-null values of a column (numbers sort as numbers), with counts.
     *
     * @return array<int, array<string, mixed>>
     */
    private function plainValues(Builder $query, string $column): array
    {
        return $query
            ->selectRaw("{$column} AS value, COUNT(DISTINCT p.id) AS count")
            ->whereNotNull($column)
            ->groupBy($column)
            ->orderBy($column)
            ->get()
            ->map(fn (object $row) => ['value' => (string) $row->value, 'label' => (string) $row->value, 'count' => (int) $row->count])
            ->all();
    }

    /**
     * Enum values in the enum's own order, with the Persian label.
     *
     * @param  class-string<BackedEnum>  $enum
     * @return array<int, array<string, mixed>>
     */
    private function enumValues(Builder $query, string $column, string $enum): array
    {
        $counts = $query
            ->selectRaw("{$column} AS value, COUNT(DISTINCT p.id) AS count")
            ->groupBy($column)
            ->pluck('count', 'value');

        $values = [];

        foreach ($enum::cases() as $case) {
            if (isset($counts[$case->value])) {
                $values[] = ['value' => $case->value, 'label' => $case->label(), 'count' => (int) $counts[$case->value]];
            }
        }

        return $values;
    }

    /**
     * @param  array<int, array<string, mixed>>  $values
     * @return array<string, mixed>
     */
    private function group(string $key, string $label, array $values): array
    {
        return ['key' => $key, 'label' => $label, 'values' => $values];
    }
}
