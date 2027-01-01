<?php

namespace Database\Seeders;

use App\Enums\CategoryKind;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OilVariantSpec;
use App\Models\Product;
use App\Services\Catalog\BrandService;
use App\Services\Catalog\CategoryService;
use App\Services\Catalog\ProductWriter;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Seeds the demo catalog from database/seeders/data/{tires,oils}.json,
 * which scripts/export-demo-data.mjs exports from src/data.
 *
 * - Everything goes through the catalog services (validation + search text).
 * - Brands are taken only from the brand names found in the JSON files.
 * - Product slug = the frontend id, SKU = DEMO-TIRE-n / DEMO-OIL-n.
 * - Stock follows decision D24: inStock true -> 999, false -> 0.
 * - Safe to run twice: existing rows are matched by slug and updated.
 */
class CatalogSeeder extends Seeder
{
    public const DEMO_STOCK = 999;

    /**
     * Root categories: slug => [kind, name, sort_order]. Names follow the site menu.
     */
    public const CATEGORIES = [
        'tires' => [CategoryKind::Tire, 'لاستیک', 1],
        'oils' => [CategoryKind::Oil, 'روغن‌ها', 2],
        'parts' => [CategoryKind::Part, 'قطعات یدکی موتور', 3],
        'accessories' => [CategoryKind::Accessory, 'اکسسوری', 4],
        'others' => [CategoryKind::Other, 'سایر کالاها', 5],
    ];

    /**
     * Subcategories of the oils: slug => [name, sort_order].
     */
    public const OIL_SUBCATEGORIES = [
        'engine-oils' => ['روغن موتور', 1],
        'gear-oils' => ['روغن گیربکس', 2],
    ];

    public function run(ProductWriter $products, CategoryService $categories, BrandService $brands): void
    {
        $tires = self::load('tires');
        $oils = self::load('oils');

        DB::transaction(function () use ($products, $categories, $brands, $tires, $oils) {
            $categoryIds = $this->seedCategories($categories);
            $brandIds = $this->seedBrands($brands, [...$tires, ...$oils]);

            foreach ($tires as $item) {
                $this->upsert($products, $this->tirePayload($item, $categoryIds['tires'], $brandIds));
            }

            foreach ($oils as $item) {
                $this->upsert($products, $this->oilPayload($item, $categoryIds['engine-oils'], $brandIds));
            }
        });
    }

    /**
     * Read one exported JSON file.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function load(string $name): array
    {
        $path = database_path("seeders/data/{$name}.json");

        if (! is_file($path)) {
            throw new RuntimeException("Missing {$path}. Run `node scripts/export-demo-data.mjs` from the project root first.");
        }

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Brand names in order of first appearance in the JSON files.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, string>
     */
    public static function brandNames(array $items): array
    {
        $names = [];

        foreach ($items as $item) {
            $name = $item['brand'] ?? null;

            if (is_string($name) && $name !== '' && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * DEMO-TIRE-3 for "tire-demo-3", DEMO-OIL-9 for "oil-demo-9".
     */
    public static function sku(array $item): string
    {
        if (! preg_match('/^(tire|oil)-demo-(\d+)$/', $item['id'], $match)) {
            throw new RuntimeException("Unexpected demo id: {$item['id']}");
        }

        return 'DEMO-'.strtoupper($match[1]).'-'.$match[2];
    }

    /**
     * "1L" -> 1000, "1.3L" -> 1300, "4L" -> 4000.
     */
    public static function volumeMl(string $volume): int
    {
        return OilVariantSpec::parseVolume($volume)
            ?? throw new RuntimeException("Unexpected oil volume: {$volume}");
    }

    /**
     * @return array<string, int>
     */
    private function seedCategories(CategoryService $categories): array
    {
        $ids = [];

        foreach (self::CATEGORIES as $slug => [$kind, $name, $sortOrder]) {
            $category = Category::query()->where('slug', $slug)->first()
                ?? $categories->create(['slug' => $slug, 'name' => $name, 'kind' => $kind->value, 'sort_order' => $sortOrder]);

            $ids[$slug] = $category->id;
        }

        foreach (self::OIL_SUBCATEGORIES as $slug => [$name, $sortOrder]) {
            $category = Category::query()->where('slug', $slug)->first()
                ?? $categories->create(['slug' => $slug, 'name' => $name, 'parent_id' => $ids['oils'], 'sort_order' => $sortOrder]);

            $ids[$slug] = $category->id;
        }

        return $ids;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, int>
     */
    private function seedBrands(BrandService $brands, array $items): array
    {
        $ids = [];

        foreach (self::brandNames($items) as $index => $name) {
            $brand = Brand::query()->where('name', $name)->first()
                ?? $brands->create(['name' => $name, 'slug' => 'demo-brand-'.($index + 1)]);

            $ids[$name] = $brand->id;
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function upsert(ProductWriter $products, array $payload): void
    {
        $existing = Product::query()->where('slug', $payload['slug'])->first();

        if ($existing === null) {
            $products->create($payload);

            return;
        }

        unset($payload['created_at']);
        $products->update($existing, $payload);
    }

    /**
     * Fields shared by tires and oils.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, int>  $brandIds
     * @return array<string, mixed>
     */
    private function basePayload(array $item, int $categoryId, array $brandIds): array
    {
        return [
            'category_id' => $categoryId,
            'brand_id' => isset($item['brand']) ? $brandIds[$item['brand']] : null,
            'name' => $item['name'],
            'slug' => $item['id'],
            'is_active' => true,
            'is_featured' => (bool) ($item['popular'] ?? false),
            'is_demo' => (bool) ($item['demo'] ?? true),
            'sales_count' => (int) ($item['sales'] ?? 0),
            'created_at' => $item['addedAt'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function variant(array $item, ?string $label): array
    {
        return [
            'sku' => self::sku($item),
            'label' => $label,
            'price' => (int) $item['price'],
            'stock_quantity' => $item['inStock'] ? self::DEMO_STOCK : 0,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, int>  $brandIds
     * @return array<string, mixed>
     */
    private function tirePayload(array $item, int $categoryId, array $brandIds): array
    {
        return [
            ...$this->basePayload($item, $categoryId, $brandIds),
            'variants' => [[
                ...$this->variant($item, $item['size']),
                'tire' => [
                    'size' => $item['size'],
                    'width' => $item['width'],
                    'aspect_ratio' => $item['aspect'],
                    'rim_diameter' => $item['rim'],
                    'tube_type' => $item['tubeType'],
                    'load_index' => $item['loadIndex'] ?? null,
                    'speed_rating' => $item['speedRating'] ?? null,
                ],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, int>  $brandIds
     * @return array<string, mixed>
     */
    private function oilPayload(array $item, int $categoryId, array $brandIds): array
    {
        return [
            ...$this->basePayload($item, $categoryId, $brandIds),
            'oil' => [
                'engine_type' => $item['oilType'],
                'viscosity' => $item['viscosity'],
                'api_grade' => $item['api'],
                'jaso_grade' => $item['jaso'],
                'base_type' => $item['base'],
            ],
            'variants' => [[
                ...$this->variant($item, $item['volume']),
                'volume_ml' => self::volumeMl($item['volume']),
            ]],
        ];
    }
}
