<?php

namespace Tests\Performance;

use App\Models\Category;
use App\Services\Catalog\SearchTextBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Builds a large, deterministic test catalog with bulk inserts (only ever on
 * baiku_test, through the test case's safety checks). Search text is then
 * built by the real SearchTextBuilder, so it is exactly what production stores.
 *
 * Mix: 50% tires, 30% oils, 10% parts, 10% accessories; 1-3 variants each;
 * about 5% inactive products, 10% inactive variants, 30% variants out of stock.
 */
class LargeCatalog
{
    private const WIDTHS = [70, 80, 90, 100, 110, 120, 130, 140, 150];

    private const ASPECTS = [60, 70, 80, 90, 100];

    private const RIMS = [10, 12, 13, 14, 16, 17, 18];

    private const INCH_WIDTHS = ['2.50', '2.75', '3.00', '3.25'];

    private const VISCOSITIES = ['10W-30', '10W-40', '10W-50', '15W-40', '15W-50', '20W-50'];

    private const APIS = ['SG', 'SJ', 'SL', 'SM', 'SN'];

    private const JASOS = ['MA', 'MA2', 'MB'];

    private const BASES = ['mineral', 'semi-synthetic', 'synthetic'];

    private const VOLUMES = [800, 1000, 1300, 4000];

    /**
     * @return array{products: int, variants: int, seconds_insert: float, seconds_search_text: float}
     */
    public static function build(int $products = 10_000): array
    {
        mt_srand(20261218);

        $start = microtime(true);
        $now = now()->toDateTimeString();

        $categories = Category::query()->pluck('id', 'slug');
        $tireChildren = collect(['street', 'offroad', 'scooter'])->map(fn (string $slug, int $i) => DB::table('categories')->insertGetId([
            'parent_id' => $categories['tires'], 'kind' => 'tire', 'slug' => "tires-{$slug}", 'name' => "لاستیک {$slug}",
            'sort_order' => $i + 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]))->all();

        $brandIds = [];
        foreach (range(1, 20) as $i) {
            $brandIds[] = DB::table('brands')->insertGetId([
                'name' => sprintf('Perf Brand %02d', $i), 'slug' => sprintf('perf-brand-%02d', $i),
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $productId = (int) DB::table('products')->max('id');
        $variantId = (int) DB::table('product_variants')->max('id');

        $rows = ['products' => [], 'product_variants' => [], 'tire_specs' => [], 'oil_specs' => [], 'oil_variant_specs' => []];
        $variantCount = 0;

        for ($n = 1; $n <= $products; $n++) {
            $productId++;
            $roll = $n % 10;
            [$kind, $categoryId] = match (true) {
                $roll < 5 => ['tire', mt_rand(0, 3) === 0 ? $categories['tires'] : $tireChildren[mt_rand(0, 2)]],
                $roll < 8 => ['oil', $categories['oils']],
                $roll < 9 => ['part', $categories['parts']],
                default => ['accessory', $categories['accessories']],
            };

            $rows['products'][] = [
                'id' => $productId,
                'category_id' => $categoryId,
                'brand_id' => mt_rand(0, 9) === 0 ? null : $brandIds[mt_rand(0, 19)],
                'name' => match ($kind) {
                    'tire' => "لاستیک مدل {$n}",
                    'oil' => "روغن موتور مدل {$n}",
                    'part' => "قطعه مدل {$n}",
                    default => "اکسسوری مدل {$n}",
                },
                'slug' => "perf-{$kind}-{$n}",
                'search_text' => '',
                'search_compact' => '',
                'is_active' => mt_rand(1, 100) > 5,
                'is_featured' => mt_rand(1, 10) === 1,
                'is_demo' => false,
                'sales_count' => mt_rand(0, 5000),
                'created_at' => now()->subMinutes(mt_rand(0, 525_600))->toDateTimeString(),
                'updated_at' => $now,
            ];

            if ($kind === 'oil') {
                $rows['oil_specs'][] = [
                    'product_id' => $productId,
                    'engine_type' => mt_rand(0, 4) === 0 ? '2T' : '4T',
                    'viscosity' => self::VISCOSITIES[mt_rand(0, 5)],
                    'api_grade' => self::APIS[mt_rand(0, 4)],
                    'jaso_grade' => self::JASOS[mt_rand(0, 2)],
                    'base_type' => self::BASES[mt_rand(0, 2)],
                ];
            }

            $variants = mt_rand(1, 3);
            $volumes = self::VOLUMES;

            for ($v = 0; $v < $variants; $v++) {
                $variantId++;
                $variantCount++;
                $label = null;

                if ($kind === 'tire') {
                    $inch = mt_rand(0, 9) === 0;
                    $width = $inch ? self::INCH_WIDTHS[mt_rand(0, 3)] : self::WIDTHS[mt_rand(0, 8)];
                    $aspect = $inch ? null : self::ASPECTS[mt_rand(0, 4)];
                    $rim = self::RIMS[mt_rand(0, 6)];
                    $label = $inch ? "{$width}-{$rim}" : "{$width}/{$aspect}-{$rim}";
                    $rows['tire_specs'][] = [
                        'variant_id' => $variantId, 'size' => $label, 'width' => $width, 'aspect_ratio' => $aspect,
                        'rim_diameter' => $rim, 'position' => mt_rand(0, 1) ? 'front' : 'rear',
                        'tube_type' => mt_rand(0, 1) ? 'tube' : 'tubeless', 'load_index' => null, 'speed_rating' => null,
                    ];
                } elseif ($kind === 'oil') {
                    $volume = $volumes[$v];
                    $label = rtrim(rtrim(number_format($volume / 1000, 3, '.', ''), '0'), '.').'L';
                    $rows['oil_variant_specs'][] = ['variant_id' => $variantId, 'volume_ml' => $volume];
                } else {
                    $label = ['S', 'M', 'L'][$v];
                }

                $rows['product_variants'][] = [
                    'id' => $variantId,
                    'product_id' => $productId,
                    'sku' => "PERF-{$n}-{$v}",
                    'label' => $label,
                    'price' => mt_rand(20, 800) * 10_000,
                    'compare_at_price' => null,
                    'stock_quantity' => mt_rand(1, 10) <= 3 ? 0 : mt_rand(1, 200),
                    'is_active' => $v === 0 || mt_rand(1, 10) > 1,
                    'sort_order' => $v,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($n % 1000 === 0) {
                self::flush($rows);
            }
        }

        self::flush($rows);
        $inserted = microtime(true);

        app(SearchTextBuilder::class)->rebuildAll();

        return [
            'products' => $products,
            'variants' => $variantCount,
            'seconds_insert' => round($inserted - $start, 2),
            'seconds_search_text' => round(microtime(true) - $inserted, 2),
        ];
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     */
    private static function flush(array &$rows): void
    {
        foreach ($rows as $table => $batch) {
            foreach (array_chunk($batch, 500) as $chunk) {
                DB::table($table)->insert($chunk);
            }
            $rows[$table] = [];
        }
    }
}
