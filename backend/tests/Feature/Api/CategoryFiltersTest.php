<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductWriter;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CategoryFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
    }

    public function test_tire_groups_match_the_demo_data(): void
    {
        $tires = collect(CatalogSeeder::load('tires'));
        $data = $this->filters('tires');

        $this->assertSame('tires', $data['category']['slug']);
        $this->assertSame(['width', 'aspect', 'rim', 'size', 'position', 'tube_type', 'brand'], array_column($data['groups'], 'key'));
        $this->assertSame($tires->count(), $data['total']);
        $this->assertSame($tires->where('inStock', true)->count(), $data['in_stock']);
        $this->assertSame(['min' => $tires->min('price'), 'max' => $tires->max('price')], $data['price']);

        $groups = array_column($data['groups'], null, 'key');

        $this->assertSame($this->countsFrom($tires, 'width'), $this->counts($groups['width']));
        $this->assertSame($this->countsFrom($tires->whereNotNull('aspect'), 'aspect'), $this->counts($groups['aspect']));
        $this->assertSame($this->countsFrom($tires, 'rim'), $this->counts($groups['rim']));
        $this->assertSame($this->countsFrom($tires, 'size'), $this->counts($groups['size']));
        $this->assertSame($this->countsFrom($tires, 'tubeType'), $this->counts($groups['tube_type']));

        $tube = array_column($groups['tube_type']['values'], 'label', 'value');
        $this->assertSame('تیوب‌دار', $tube['tube'] ?? null);

        $widths = array_column($groups['width']['values'], 'value');
        $this->assertSame($widths, collect($widths)->sortBy(fn ($w) => (float) $w)->values()->all(), 'widths sort as numbers');
    }

    public function test_oil_groups_match_the_demo_data(): void
    {
        $oils = collect(CatalogSeeder::load('oils'));
        $groups = array_column($this->filters('oils')['groups'], null, 'key');

        $this->assertSame(['viscosity', 'api', 'jaso', 'base', 'volume', 'engine_type', 'brand'], array_keys($groups));
        $this->assertSame($this->countsFrom($oils->whereNotNull('viscosity'), 'viscosity'), $this->counts($groups['viscosity']));
        $this->assertSame($this->countsFrom($oils->whereNotNull('api'), 'api'), $this->counts($groups['api']));
        $this->assertSame($this->countsFrom($oils->whereNotNull('jaso'), 'jaso'), $this->counts($groups['jaso']));
        $this->assertSame($this->countsFrom($oils, 'base'), $this->counts($groups['base']));
        $this->assertSame($this->countsFrom($oils, 'volume'), $this->counts($groups['volume']));
        $this->assertSame($this->countsFrom($oils, 'oilType'), $this->counts($groups['engine_type']));

        $brands = collect($groups['brand']['values']);
        $this->assertSame($oils->pluck('brand')->unique()->sort()->values()->all(), $brands->pluck('label')->sort()->values()->all());
        $this->assertSame($oils->count(), $brands->sum('count'));
    }

    public function test_every_value_count_equals_the_listing_total_for_that_filter(): void
    {
        foreach (['tires', 'oils', 'parts'] as $slug) {
            foreach ($this->filters($slug)['groups'] as $group) {
                foreach ($group['values'] as $value) {
                    $query = http_build_query(['category' => $slug, 'filter' => [$group['key'] => $value['value']], 'per_page' => 1]);

                    $total = $this->getJson('/api/v1/products?'.$query)->assertOk()->json('meta.total');
                    $this->app['cache']->store()->flush();

                    $this->assertSame($value['count'], $total, "{$slug} {$group['key']}={$value['value']}");
                }
            }
        }
    }

    public function test_only_valid_variants_of_visible_products_are_counted(): void
    {
        $tires = Category::query()->where('slug', 'tires')->firstOrFail();
        $sport = Category::factory()->childOf($tires)->create(['slug' => 'sport']);
        $closed = Category::factory()->childOf($tires)->inactive()->create(['slug' => 'closed']);

        $this->tire('in-child', $sport, '130/70-13', true);
        $this->tire('in-closed-child', $closed, '140/70-13', true);
        $this->tire('inactive-variant', $tires, '150/70-13', false);
        $this->tire('inactive-product', $tires, '160/70-13', true);
        Product::query()->where('slug', 'inactive-product')->update(['is_active' => false]);

        $before = count(CatalogSeeder::load('tires'));
        $data = $this->filters('tires');
        $sizes = array_column(array_column($data['groups'], null, 'key')['size']['values'], 'count', 'value');

        $this->assertSame($before + 2, $data['total']); // in-child and inactive-variant (its other variant is active)
        $this->assertSame(1, $sizes['130/70-13'] ?? null);
        $this->assertArrayNotHasKey('140/70-13', $sizes);
        $this->assertArrayNotHasKey('150/70-13', $sizes);
        $this->assertArrayNotHasKey('160/70-13', $sizes);

        $this->assertSame(1, $this->filters('sport')['total']);
    }

    public function test_parts_and_accessories_only_have_brand(): void
    {
        $data = $this->filters('accessories');

        $this->assertSame(['brand'], array_column($data['groups'], 'key'));
        $this->assertSame(0, $data['total']);
        $this->assertSame(['min' => null, 'max' => null], $data['price']);
        $this->assertSame([], $data['groups'][0]['values']);
    }

    public function test_hidden_or_unknown_category_is_404_and_unknown_key_is_422(): void
    {
        Category::query()->where('slug', 'parts')->update(['is_active' => false]);

        foreach (['parts', 'nope'] as $slug) {
            $this->getJson("/api/v1/categories/{$slug}/filters")
                ->assertNotFound()
                ->assertExactJson(['message' => 'Category not found.']);
        }

        $this->getJson('/api/v1/categories/tires/filters?filter[width]=90')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['filter']);
    }

    public function test_query_count_is_fixed_per_kind(): void
    {
        // category, children, summary, 6 tire groups, brand
        $this->assertSame(10, $this->queriesFor('/api/v1/categories/tires/filters'));
        // category, children, summary, 5 oil-spec groups + volume, brand
        $this->assertSame(10, $this->queriesFor('/api/v1/categories/oils/filters'));
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(string $slug): array
    {
        $data = $this->getJson("/api/v1/categories/{$slug}/filters")->assertOk()->json('data');
        $this->app['cache']->store()->flush();

        return $data;
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, int>
     */
    private function counts(array $group): array
    {
        $counts = array_column($group['values'], 'count', 'value');
        ksort($counts);

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    private function countsFrom($items, string $field): array
    {
        $counts = $items->countBy(fn (array $item) => (string) $item[$field])->all();
        ksort($counts);

        return $counts;
    }

    private function tire(string $slug, Category $category, string $size, bool $active): void
    {
        $this->app->make(ProductWriter::class)->create([
            'category_id' => $category->id,
            'name' => 'Tire '.$slug,
            'slug' => $slug,
            'variants' => [
                ['sku' => strtoupper($slug).'-1', 'price' => 1_000_000, 'stock_quantity' => 1, 'is_active' => true, 'tire' => [
                    'size' => '80/90-17', 'width' => 80, 'aspect_ratio' => 90, 'rim_diameter' => 17, 'position' => 'rear', 'tube_type' => 'tube',
                ]],
            ],
        ]);

        // A second variant carries the size under test, active or not.
        $product = Product::query()->where('slug', $slug)->firstOrFail();
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id, 'sku' => strtoupper($slug).'-2', 'price' => 900_000, 'stock_quantity' => 1, 'is_active' => $active,
        ]);
        [$width, $rest] = explode('/', $size);
        [$aspect, $rim] = explode('-', $rest);
        $variant->tireSpec()->create([
            'size' => $size, 'width' => $width, 'aspect_ratio' => $aspect, 'rim_diameter' => $rim, 'position' => 'rear', 'tube_type' => 'tube',
        ]);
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
