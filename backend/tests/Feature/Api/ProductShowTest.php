<?php

namespace Tests\Feature\Api;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductWriter;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductShowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
    }

    public function test_tire_page_matches_the_demo_data(): void
    {
        $item = collect(CatalogSeeder::load('tires'))->firstWhere('id', 'tire-demo-1');

        $response = $this->getJson('/api/v1/products/tire-demo-1')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('data.slug', 'tire-demo-1')
            ->assertJsonPath('data.kind', 'tire')
            ->assertJsonPath('data.name', $item['name'])
            ->assertJsonPath('data.brand.name', $item['brand'])
            ->assertJsonPath('data.price', $item['price'])
            ->assertJsonPath('data.in_stock', $item['inStock'])
            ->assertJsonPath('data.variants.0.sku', 'DEMO-TIRE-1')
            ->assertJsonPath('data.variants.0.tire.size', $item['size'])
            ->assertJsonPath('data.variants.0.max_orderable', 10);

        $data = $response->json('data');
        $this->assertArrayNotHasKey('oil', $data);
        $this->assertArrayNotHasKey('oil', $data['variants'][0]);
        $this->assertStringNotContainsString('stock_quantity', $response->getContent());
    }

    public function test_oil_page_has_product_and_variant_specs(): void
    {
        $item = collect(CatalogSeeder::load('oils'))->firstWhere('id', 'oil-demo-1');

        $this->getJson('/api/v1/products/oil-demo-1')
            ->assertOk()
            ->assertJsonPath('data.kind', 'oil')
            ->assertJsonPath('data.oil.viscosity', $item['viscosity'])
            ->assertJsonPath('data.oil.base_type', $item['base'])
            ->assertJsonPath('data.variants.0.oil.volume', $item['volume'])
            ->assertJsonMissingPath('data.variants.0.tire');
    }

    public function test_every_seeded_product_is_reachable(): void
    {
        foreach ([...CatalogSeeder::load('tires'), ...CatalogSeeder::load('oils')] as $item) {
            $this->getJson('/api/v1/products/'.$item['id'])
                ->assertOk()
                ->assertJsonPath('data.slug', $item['id']);

            // The rate limiter is per test; keep this loop independent of it.
            $this->app['cache']->store()->flush();
        }
    }

    public function test_only_active_variants_are_listed_and_price_is_their_minimum(): void
    {
        $this->makeTire('multi-size', 6);
        ProductVariant::query()->where('sku', 'MULTI-SIZE-1')->update(['is_active' => false, 'price' => 1]);

        $data = $this->getJson('/api/v1/products/multi-size')->assertOk()->json('data');

        $this->assertSame(['MULTI-SIZE-2', 'MULTI-SIZE-3', 'MULTI-SIZE-4', 'MULTI-SIZE-5', 'MULTI-SIZE-6'], array_column($data['variants'], 'sku'));
        $this->assertSame(1_000_200, $data['price']);
    }

    public function test_hidden_products_are_404(): void
    {
        $this->makeTire('inactive-product', 1);
        Product::query()->where('slug', 'inactive-product')->update(['is_active' => false]);

        $this->makeTire('no-active-variant', 2);
        ProductVariant::query()->where('sku', 'like', 'NO-ACTIVE-VARIANT-%')->update(['is_active' => false]);

        $hiddenCategory = Category::factory()->tire()->inactive()->create(['slug' => 'hidden']);
        $this->makeTire('in-hidden-category', 1, $hiddenCategory);

        $closedParent = Category::factory()->tire()->create(['slug' => 'closed-parent']);
        $openChild = Category::factory()->childOf($closedParent)->create(['slug' => 'open-child']);
        $this->makeTire('under-hidden-parent', 1, $openChild);
        $closedParent->update(['is_active' => false]);

        foreach (['does-not-exist', 'inactive-product', 'no-active-variant', 'in-hidden-category', 'under-hidden-parent'] as $slug) {
            $this->getJson('/api/v1/products/'.$slug)
                ->assertNotFound()
                ->assertHeader('Content-Type', 'application/json')
                ->assertExactJson(['message' => 'Product not found.']);
        }

        $this->getJson('/api/v1/products/tire-demo-1')->assertOk();
    }

    public function test_query_count_does_not_grow_with_the_number_of_variants(): void
    {
        $this->makeTire('one-size', 1);
        $this->makeTire('many-sizes', 8);

        $one = $this->queriesFor('/api/v1/products/one-size');
        $many = $this->queriesFor('/api/v1/products/many-sizes');

        // product (+ min price / in stock subqueries), category, brand, active variants, photos, tire specs
        $this->assertSame(6, $one);
        $this->assertSame($one, $many);

        // oils add the product-level spec; accessories have no spec tables
        $this->assertSame(7, $this->queriesFor('/api/v1/products/oil-demo-1'));
    }

    public function test_unknown_query_key_is_422(): void
    {
        $this->getJson('/api/v1/products/tire-demo-1?include=stock')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['include']);
    }

    private function makeTire(string $slug, int $variants, ?Category $category = null): Product
    {
        $category ??= Category::query()->where('slug', 'tires')->firstOrFail();
        $sku = strtoupper($slug);

        return $this->app->make(ProductWriter::class)->create([
            'category_id' => $category->id,
            'brand_id' => Brand::query()->orderBy('id')->value('id'),
            'name' => 'Tire '.$slug,
            'slug' => $slug,
            'variants' => array_map(fn (int $i) => [
                'sku' => "{$sku}-{$i}",
                'label' => "{$i}0/90-17",
                'price' => 1_000_000 + $i * 100,
                'stock_quantity' => 5,
                'is_active' => true,
                'sort_order' => $i,
                'tire' => [
                    'size' => "{$i}0/90-17",
                    'width' => $i * 10,
                    'aspect_ratio' => 90,
                    'rim_diameter' => 17,
                    'position' => 'rear',
                    'tube_type' => 'tube',
                ],
            ], range(1, $variants)),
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
