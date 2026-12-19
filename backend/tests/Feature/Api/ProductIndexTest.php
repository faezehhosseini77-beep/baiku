<?php

namespace Tests\Feature\Api;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\ProductWriter;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * GET /api/v1/products. The "lab" tire category holds three hand-made products
 * whose variants are arranged so that two conditions can each match *some*
 * variant of a product without matching the *same* variant:
 *
 * alpha  A1  90/90-17  front tube      1,000,000  stock 0
 *        A2  100/80-17 rear  tubeless  2,000,000  stock 5
 *        A3  90/90-18  rear  tube        500,000  stock 5  INACTIVE
 * beta   B1  90/90-17  rear  tube      1,500,000  stock 3
 *        B2  90/90-17  front tube      1,200,000  stock 0
 * gamma  G1  2.75-17   front tube        800,000  stock 2   (inch size, no aspect)
 */
class ProductIndexTest extends TestCase
{
    use RefreshDatabase;

    private Category $lab;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);

        $this->lab = Category::factory()->tire()->create(['slug' => 'lab', 'sort_order' => 9]);

        $this->tire('alpha', [
            ['A1', '90/90-17', 90, 90, 17, 'front', 'tube', 1_000_000, 0],
            ['A2', '100/80-17', 100, 80, 17, 'rear', 'tubeless', 2_000_000, 5],
            ['A3', '90/90-18', 90, 90, 18, 'rear', 'tube', 500_000, 5, false],
        ], sales: 30);
        $this->tire('beta', [
            ['B1', '90/90-17', 90, 90, 17, 'rear', 'tube', 1_500_000, 3],
            ['B2', '90/90-17', 90, 90, 17, 'front', 'tube', 1_200_000, 0],
        ], sales: 20);
        $this->tire('gamma', [
            ['G1', '2.75-17', 2.75, null, 17, 'front', 'tube', 800_000, 2],
        ], sales: 10);
    }

    /* ---------- 1. variant-level conditions are checked on ONE valid variant ---------- */

    public function test_two_spec_filters_must_match_the_same_variant(): void
    {
        // alpha has a width-90 variant (A1, front) and a rear variant (A2, width 100),
        // and A3 is width 90 + rear but inactive: alpha must not match.
        $this->assertSame(['beta'], $this->slugs('category=lab&filter[width]=90&filter[position]=rear'));
    }

    public function test_spec_price_and_stock_filters_must_match_the_same_variant(): void
    {
        // alpha: A2 is width 100 and in stock but costs 2,000,000.
        $this->assertSame([], $this->slugs('category=lab&filter[width]=100&in_stock=1&price_max=1500000'));

        // rim 17 + in stock + <= 1,000,000: only G1 has all three on one row.
        $this->assertSame(['gamma'], $this->slugs('category=lab&filter[rim]=17&in_stock=1&price_max=1000000'));

        // A1 is 1,000,000 but out of stock; A2 is in stock but too expensive.
        $this->assertSame([], $this->slugs('category=lab&filter[size]=90/90-17&in_stock=true&price_min=1600000'));
    }

    public function test_inactive_variants_never_match(): void
    {
        // Only A3 (inactive) has rim 18 or costs under 600,000.
        $this->assertSame([], $this->slugs('category=lab&filter[rim]=18'));
        $this->assertSame([], $this->slugs('category=lab&price_max=600000'));
    }

    public function test_values_of_one_filter_are_or_and_different_filters_are_and(): void
    {
        $this->assertSame(['alpha', 'beta'], $this->slugs('category=lab&filter[width][]=90&filter[width][]=100&sort=popular'));
        $this->assertSame(['alpha'], $this->slugs('category=lab&filter[width][]=90&filter[width][]=100&filter[tube_type]=tubeless'));
        $this->assertSame(['alpha', 'beta', 'gamma'], $this->slugs('category=lab&filter[position][]=front&filter[position][]=rear'));
    }

    public function test_inch_sizes_and_persian_digits(): void
    {
        $this->assertSame(['gamma'], $this->slugs('category=lab&filter[width]=2.75'));
        $this->assertSame(['alpha', 'beta'], $this->slugs('category=lab&filter[aspect]=90'));
        $this->assertSame(['alpha', 'beta'], $this->slugs('category=lab&filter[size]='.urlencode('۹۰/۹۰-۱۷')));
    }

    /* ---------- 2. no product appears twice ---------- */

    public function test_products_with_several_matching_variants_appear_once(): void
    {
        $queries = [
            'category=lab',
            'category=lab&filter[width]=90',
            'category=lab&filter[rim]=17&filter[tube_type]=tube',
            'category=lab&filter[size][]=90/90-17&filter[size][]=90/90-17F&filter[size][]=100/80-17',
            'category=lab&q=tire',
            'category=lab&sort=price_asc',
            'category=lab&sort=price_desc&per_page=1',
            'q=demo',
            '',
        ];

        foreach ($queries as $query) {
            $response = $this->getJson('/api/v1/products?'.$query)->assertOk();
            $ids = array_column($response->json('data'), 'id');

            $this->assertSame(array_values(array_unique($ids)), $ids, $query);

            if ($response->json('meta.last_page') === 1) {
                $this->assertSame(count($ids), $response->json('meta.total'), $query);
            }
        }

        $this->assertSame(['alpha', 'beta', 'gamma'], $this->slugs('category=lab&filter[rim]=17&filter[tube_type]=tube&sort=popular'));
    }

    public function test_paging_through_all_results_shows_every_product_exactly_once(): void
    {
        $seen = [];

        for ($page = 1; $page <= 7; $page++) {
            $seen = [...$seen, ...array_column($this->getJson("/api/v1/products?per_page=3&page={$page}&sort=price_asc")->json('data'), 'slug')];
        }

        $this->assertCount(21, $seen);
        $this->assertSame($seen, array_values(array_unique($seen)));
    }

    /* ---------- 3. the card price is the lowest price among the matching variants ---------- */

    public function test_price_is_the_lowest_active_price_without_variant_filters(): void
    {
        // alpha's cheapest variant (A3, 500,000) is inactive.
        $this->assertSame(['alpha' => 1_000_000, 'beta' => 1_200_000, 'gamma' => 800_000], $this->prices('category=lab'));
    }

    public function test_price_is_the_lowest_price_among_matching_variants(): void
    {
        $this->assertSame(['alpha' => 2_000_000, 'beta' => 1_500_000], $this->prices('category=lab&filter[position]=rear'));
        $this->assertSame(['alpha' => 2_000_000, 'beta' => 1_500_000, 'gamma' => 800_000], $this->prices('category=lab&in_stock=1'));
        $this->assertSame(['alpha' => 2_000_000, 'beta' => 1_200_000], $this->prices('category=lab&price_min=1100000'));
        $this->assertSame(['alpha' => 1_000_000, 'beta' => 1_200_000], $this->prices('category=lab&filter[width]=90'));
    }

    public function test_primary_variant_is_the_first_matching_variant(): void
    {
        $cards = $this->cards('category=lab&filter[position]=rear');

        $this->assertSame('LAB-A2', $cards['alpha']['primary_variant']['sku']);
        $this->assertSame('100/80-17', $cards['alpha']['primary_variant']['tire']['size']);
        $this->assertSame('LAB-B1', $cards['beta']['primary_variant']['sku']);

        $cards = $this->cards('category=lab');
        $this->assertSame('LAB-A1', $cards['alpha']['primary_variant']['sku']);
    }

    public function test_price_sort_uses_the_matching_price(): void
    {
        // Without filters alpha (1,000,000) is cheaper than beta (1,200,000);
        // among rear variants alpha (2,000,000) is more expensive than beta (1,500,000).
        $this->assertSame(['gamma', 'alpha', 'beta'], $this->slugs('category=lab&sort=price_asc'));
        $this->assertSame(['beta', 'alpha'], $this->slugs('category=lab&filter[position]=rear&sort=price_asc'));
        $this->assertSame(['alpha', 'beta'], $this->slugs('category=lab&filter[position]=rear&sort=price_desc'));
    }

    /* ---------- demo data, oils, brands, categories ---------- */

    public function test_oil_filters_match_the_demo_data(): void
    {
        $oils = collect(CatalogSeeder::load('oils'));

        $expect = fn (callable $where) => $oils->filter($where)->pluck('id')->sort()->values()->all();
        $actual = fn (string $query) => collect($this->slugs('category=oils&per_page=48&'.$query))->sort()->values()->all();

        $this->assertSame($expect(fn ($o) => $o['viscosity'] === '10W-40'), $actual('filter[viscosity]=10w-40'));
        $this->assertSame($expect(fn ($o) => $o['base'] === 'synthetic'), $actual('filter[base]=synthetic'));
        $this->assertSame($expect(fn ($o) => $o['oilType'] === '2T'), $actual('filter[engine_type]=2T'));
        $this->assertSame($expect(fn ($o) => $o['volume'] === '4L'), $actual('filter[volume]=4L'));
        $this->assertSame(
            $expect(fn ($o) => $o['oilType'] === '4T' && in_array($o['jaso'], ['MA2', 'MA'], true)),
            $actual('filter[engine_type]=4T&filter[jaso][]=MA2&filter[jaso][]=MA'),
        );
        $this->assertNotEmpty($expect(fn ($o) => $o['volume'] === '4L'));
    }

    public function test_brand_filter_uses_brand_slugs(): void
    {
        $brand = Brand::query()->where('name', 'برند نمونه الف')->firstOrFail();
        $expected = collect([...CatalogSeeder::load('tires'), ...CatalogSeeder::load('oils')])
            ->where('brand', 'برند نمونه الف')->pluck('id')->sort()->values()->all();

        $this->assertSame($expected, collect($this->slugs("filter[brand]={$brand->slug}&per_page=48"))->sort()->values()->all());
        $this->assertSame([], $this->slugs('category=lab&filter[brand]='.$brand->slug));
    }

    public function test_category_lists_visible_subcategories_and_no_category_lists_everything_visible(): void
    {
        $sport = Category::factory()->childOf($this->lab)->create(['slug' => 'lab-sport']);
        $old = Category::factory()->childOf($this->lab)->inactive()->create(['slug' => 'lab-old']);
        $this->tire('delta', [['D1', '120/70-17', 120, 70, 17, 'front', 'tubeless', 3_000_000, 1]], category: $sport);
        $this->tire('epsilon', [['E1', '130/70-17', 130, 70, 17, 'rear', 'tubeless', 3_100_000, 1]], category: $old);
        Product::query()->where('slug', 'gamma')->update(['is_active' => false]);

        $this->assertSame(['alpha', 'beta', 'delta'], collect($this->slugs('category=lab'))->sort()->values()->all());
        $this->assertSame(['delta'], $this->slugs('category=lab-sport'));
        $this->getJson('/api/v1/products?category=lab-old')->assertStatus(422)->assertJsonValidationErrors(['category']);

        $all = $this->getJson('/api/v1/products?per_page=48')->assertOk();
        $this->assertSame(18 + 3, $all->json('meta.total'));
        $this->assertNotContains('epsilon', array_column($all->json('data'), 'slug'));
        $this->assertNotContains('gamma', array_column($all->json('data'), 'slug'));
    }

    public function test_tire_cards_match_the_demo_data(): void
    {
        $tires = collect(CatalogSeeder::load('tires'))->keyBy('id');
        $cards = $this->cards('category=tires&per_page=48');

        $this->assertSame($tires->keys()->sort()->values()->all(), collect($cards)->keys()->sort()->values()->all());

        foreach ($cards as $slug => $card) {
            $this->assertSame($tires[$slug]['price'], $card['price'], $slug);
            $this->assertSame($tires[$slug]['inStock'], $card['in_stock'], $slug);
            $this->assertSame($tires[$slug]['size'], $card['primary_variant']['tire']['size'], $slug);
            $this->assertSame('tire', $card['kind']);
        }
    }

    public function test_oil_cards_carry_the_product_level_oil_spec(): void
    {
        $oils = collect(CatalogSeeder::load('oils'))->keyBy('id');

        foreach (['category=oils&per_page=48', 'per_page=48'] as $query) {
            foreach ($this->cards($query) as $slug => $card) {
                if ($card['kind'] !== 'oil') {
                    $this->assertArrayNotHasKey('oil', $card, "{$query}: {$slug}");

                    continue;
                }

                $item = $oils[$slug];
                $this->assertSame([
                    'engine_type' => $item['oilType'],
                    'engine_type_label' => $item['oilType'],
                    'viscosity' => $item['viscosity'],
                    'api_grade' => $item['api'],
                    'jaso_grade' => $item['jaso'],
                    'base_type' => $item['base'],
                ], array_diff_key($card['oil'], ['base_type_label' => true]), "{$query}: {$slug}");
                $this->assertSame($item['volume'], $card['primary_variant']['oil']['volume']);
            }
        }

        foreach ($this->cards('category=tires') as $slug => $card) {
            $this->assertArrayNotHasKey('oil', $card, $slug);
        }
    }

    /* ---------- search ---------- */

    public function test_search_follows_the_frontend_rules(): void
    {
        $oils = collect(CatalogSeeder::load('oils'));
        $tenForty = $oils->where('viscosity', '10W-40')->pluck('id')->sort()->values()->all();

        $search = fn (string $q, string $extra = '') => collect($this->slugs('per_page=48&q='.urlencode($q).$extra))->sort()->values()->all();

        $this->assertSame($tenForty, $search('10w40'));
        $this->assertSame($tenForty, $search('10W-40'));
        $this->assertSame($tenForty, $search('۱۰w-۴۰'));
        $this->assertSame(['alpha'], $search('tire alpha'));
        $this->assertSame([], $search('alpha beta'));
        $this->assertSame([], $search('%'));
        $this->assertSame([], $search('_'));
        $this->assertSame(['alpha', 'beta', 'gamma'], $search('tire', '&category=lab'));
    }

    /* ---------- contract: sorting, paging, validation, no stock, no N+1 ---------- */

    public function test_popular_and_newest_sorts(): void
    {
        $this->assertSame(['alpha', 'beta', 'gamma'], $this->slugs('category=lab'));
        $this->assertSame(['alpha', 'beta', 'gamma'], $this->slugs('category=lab&sort=popular'));

        Product::query()->where('slug', 'beta')->update(['created_at' => now()->addDay()]);
        $this->assertSame('beta', $this->slugs('category=lab&sort=newest')[0]);

        $tires = collect(CatalogSeeder::load('tires'));
        $expected = $tires->sortBy([['sales', 'desc']])->pluck('id')->all();
        $this->assertSame(array_column($tires->all(), 'sales'), array_unique(array_column($tires->all(), 'sales')), 'demo sales should be distinct');
        $this->assertSame($expected, $this->slugs('category=tires&per_page=48'));
    }

    public function test_pagination_defaults_and_links_keep_the_query(): void
    {
        $response = $this->getJson('/api/v1/products')->assertOk();
        $this->assertSame(24, $response->json('meta.per_page'));
        $this->assertSame(21, $response->json('meta.total'));
        $this->assertCount(21, $response->json('data'));

        $response = $this->getJson('/api/v1/products?category=lab&per_page=2&page=2')->assertOk();
        $this->assertSame(2, $response->json('meta.current_page'));
        $this->assertSame(2, $response->json('meta.last_page'));
        $this->assertCount(1, $response->json('data'));
        $this->assertStringContainsString('category=lab', $response->json('links.first'));
        $this->assertStringContainsString('per_page=2', $response->json('links.first'));
    }

    public function test_invalid_input_is_422(): void
    {
        $cases = [
            'category=oils&filter[width]=90' => 'filter.width',
            'filter[width]=90' => 'filter.width',
            'category=tires&filter[viscosity]=10W-40' => 'filter.viscosity',
            'category=tires&filter[color]=red' => 'filter.color',
            'category=nope' => 'category',
            'sort=cheapest' => 'sort',
            'price_min=500&price_max=100' => 'price_max',
            'price_min=-1' => 'price_min',
            'in_stock=yes' => 'in_stock',
            'per_page=49' => 'per_page',
            'category=tires&filter[position]=middle' => 'filter.position.0',
            'category=tires&filter[rim]=abc' => 'filter.rim.0',
            'category=oils&filter[volume]=big' => 'filter.volume.0',
            'category=tires&filter[rim][a]=17' => 'filter.rim',
            'stock=1' => 'stock',
        ];

        foreach ($cases as $query => $field) {
            $this->getJson('/api/v1/products?'.$query)
                ->assertStatus(422)
                ->assertJsonStructure(['message', 'errors'])
                ->assertJsonValidationErrors([$field]);

            $this->app['cache']->store()->flush();
        }
    }

    public function test_exact_stock_is_never_exposed(): void
    {
        $json = $this->getJson('/api/v1/products?per_page=48')->assertOk()->getContent();

        $this->assertStringNotContainsString('stock_quantity', $json);
        $this->assertStringNotContainsString('search_', $json);
        $this->assertStringNotContainsString('sales_count', $json);
        $this->assertStringNotContainsString('"variants"', $json);
    }

    public function test_query_count_does_not_grow_with_the_page_size(): void
    {
        $small = $this->queriesFor('/api/v1/products?per_page=2');
        $large = $this->queriesFor('/api/v1/products?per_page=48');
        $tires = $this->queriesFor('/api/v1/products?category=tires&per_page=48&filter[rim]=17');

        // count, page, category, brand, matching variants, photos, oil specs, tire specs, oil variant specs
        $this->assertSame(9, $small);
        $this->assertSame($small, $large);
        // + category lookup and its children; - oil specs and oil variant specs
        $this->assertLessThanOrEqual(9, $tires);
        // + category lookup and its children; - tire specs
        $this->assertLessThanOrEqual(10, $this->queriesFor('/api/v1/products?category=oils&per_page=48'));
    }

    /* ---------- helpers ---------- */

    /**
     * @param  array<int, array<int, mixed>>  $variants  [code, size, width, aspect, rim, position, tube, price, stock, active?]
     */
    private function tire(string $slug, array $variants, int $sales = 0, ?Category $category = null): Product
    {
        return $this->app->make(ProductWriter::class)->create([
            'category_id' => ($category ?? $this->lab)->id,
            'name' => 'Lab tire '.$slug,
            'slug' => $slug,
            'sales_count' => $sales,
            'variants' => array_map(fn (array $v) => [
                'sku' => 'LAB-'.$v[0],
                'label' => $v[1],
                'price' => $v[7],
                'stock_quantity' => $v[8],
                'is_active' => $v[9] ?? true,
                'sort_order' => (int) substr($v[0], 1),
                'tire' => [
                    'size' => $v[1],
                    'width' => $v[2],
                    'aspect_ratio' => $v[3],
                    'rim_diameter' => $v[4],
                    'position' => $v[5],
                    'tube_type' => $v[6],
                ],
            ], $variants),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function slugs(string $query): array
    {
        return array_column($this->list($query)->json('data'), 'slug');
    }

    /**
     * @return array<string, int>
     */
    private function prices(string $query): array
    {
        $prices = array_column($this->list($query)->json('data'), 'price', 'slug');
        ksort($prices);

        return $prices;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function cards(string $query): array
    {
        return array_column($this->list($query)->json('data'), null, 'slug');
    }

    private function list(string $query): TestResponse
    {
        $response = $this->getJson('/api/v1/products?'.$query)->assertOk();

        // Many requests per test: keep the per-minute limiter out of the way.
        $this->app['cache']->store()->flush();

        return $response;
    }

    private function queriesFor(string $uri): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson($uri)->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
