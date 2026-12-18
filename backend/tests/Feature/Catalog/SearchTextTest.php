<?php

namespace Tests\Feature\Catalog;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\BrandService;
use App\Services\Catalog\CategoryService;
use App\Services\Catalog\ProductWriter;
use App\Services\Catalog\SearchTextBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SearchTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalize_matches_the_frontend_rules(): void
    {
        $this->assertSame('123', SearchTextBuilder::normalize('۱۲۳'));
        $this->assertSame('123', SearchTextBuilder::normalize('١٢٣'));
        $this->assertSame('کیف یدکی', SearchTextBuilder::normalize('كيف يدكي'));
        $this->assertSame('90/90-17', SearchTextBuilder::normalize('۹۰/۹۰–۱۷'));
        $this->assertSame('a-b-c-d', SearchTextBuilder::normalize("a\u{2010}b\u{2014}c\u{2212}d"));
        $this->assertSame('motul 5100 10w-40', SearchTextBuilder::normalize("  MOTUL\t5100 \n 10W-40  "));
    }

    public function test_compact_removes_spaces_dashes_slashes_and_dots(): void
    {
        $this->assertSame('909017', SearchTextBuilder::compact('90/90-17'));
        $this->assertSame('27517', SearchTextBuilder::compact('2.75-17'));
        $this->assertSame('10w40api', SearchTextBuilder::compact('10w-40 api'));
    }

    public function test_brand_rename_rebuilds_search_text_and_search_compact(): void
    {
        $brand = Brand::factory()->create(['name' => 'Old Brand', 'slug' => 'old-brand']);
        $other = Brand::factory()->create(['name' => 'Other', 'slug' => 'other']);
        $product = $this->makeProduct(['brand_id' => $brand->id, 'slug' => 'p-1']);
        $untouched = $this->makeProduct(['brand_id' => $other->id, 'slug' => 'p-2']);
        $untouchedBefore = $this->searchState($untouched);

        $this->assertSame([$product->id], $this->search('old brand'));
        $this->assertSame([$product->id], $this->searchCompact('oldbrand'));

        $this->app->make(BrandService::class)->update($brand, ['name' => 'New-Name Moto']);

        $this->assertSame([], $this->search('old brand'));
        $this->assertSame([], $this->searchCompact('oldbrand'));
        $this->assertSame([$product->id], $this->search('new-name moto'));
        $this->assertSame([$product->id], $this->searchCompact('newnamemoto'));
        $this->assertSame($untouchedBefore, $this->searchState($untouched->fresh()));
    }

    public function test_category_rename_rebuilds_search_text_and_search_compact(): void
    {
        $category = Category::factory()->create(['name' => 'Old Group']);
        $otherCategory = Category::factory()->create(['name' => 'Other Group']);
        $product = $this->makeProduct(['category_id' => $category->id, 'slug' => 'p-1']);
        $untouched = $this->makeProduct(['category_id' => $otherCategory->id, 'slug' => 'p-2']);
        $untouchedBefore = $untouched->only('search_text', 'search_compact');

        $this->assertSame([$product->id], $this->search('old group'));

        $this->app->make(CategoryService::class)->update($category, ['name' => 'Fresh Group/X']);

        $this->assertSame([], $this->search('old group'));
        $this->assertSame([], $this->searchCompact('oldgroup'));
        $this->assertSame([$product->id], $this->search('fresh group/x'));
        $this->assertSame([$product->id], $this->searchCompact('freshgroupx'));
        $this->assertSame($untouchedBefore, $untouched->fresh()->only('search_text', 'search_compact'));
    }

    public function test_search_text_includes_only_active_variants(): void
    {
        $category = Category::factory()->create();
        $product = $this->app->make(ProductWriter::class)->create([
            'category_id' => $category->id,
            'name' => 'Grip',
            'slug' => 'grip',
            'variants' => [
                ['sku' => 'G-1', 'label' => 'Red Edition', 'price' => 1000, 'is_active' => true],
                ['sku' => 'G-2', 'label' => 'Secret Edition', 'price' => 0, 'is_active' => false],
            ],
        ]);

        $this->assertStringContainsString('red edition', $product->search_text);
        $this->assertStringNotContainsString('secret', $product->search_text);
    }

    public function test_check_reports_stale_rows_and_rebuild_fixes_them(): void
    {
        $product = $this->makeProduct(['slug' => 'broken-product']);
        $this->makeProduct(['slug' => 'healthy-product']);

        $this->artisan('baiku:rebuild-search', ['--check' => true])
            ->expectsOutputToContain('up to date')
            ->assertSuccessful();

        DB::table('products')->where('id', $product->id)->update(['search_text' => 'corrupted', 'search_compact' => 'corrupted']);

        $this->artisan('baiku:rebuild-search', ['--check' => true])
            ->expectsOutputToContain('broken-product')
            ->doesntExpectOutputToContain('healthy-product')
            ->assertFailed();

        $this->assertSame('corrupted', $product->fresh()->search_text);

        $this->artisan('baiku:rebuild-search')
            ->expectsOutputToContain('2 product(s)')
            ->assertSuccessful();

        $this->assertNotSame('corrupted', $product->fresh()->search_text);
        $this->assertFalse($this->app->make(SearchTextBuilder::class)->isStale($product->fresh()));

        $this->artisan('baiku:rebuild-search', ['--check' => true])->assertSuccessful();
    }

    public function test_factory_products_are_stale_until_rebuilt(): void
    {
        $product = Product::factory()->tire()->create();
        $builder = $this->app->make(SearchTextBuilder::class);

        $this->assertTrue($builder->isStale($product));

        $builder->rebuild($product);

        $this->assertFalse($builder->isStale($product->fresh()));
        $this->assertStringContainsString('لاستیک', $product->fresh()->search_text);
        $this->assertStringContainsString('909017', $product->fresh()->search_compact);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeProduct(array $attributes): Product
    {
        return $this->app->make(ProductWriter::class)->create([
            'category_id' => $attributes['category_id'] ?? Category::factory()->create(['name' => 'Accessories'])->id,
            'name' => 'Helmet',
            'variants' => [['sku' => 'SKU-'.$attributes['slug'], 'price' => 1000, 'is_active' => true]],
            ...$attributes,
        ]);
    }

    /**
     * Search columns plus updated_at as a string, so two Carbon instances compare by value.
     *
     * @return array<string, string|null>
     */
    private function searchState(Product $product): array
    {
        return [
            ...$product->only('search_text', 'search_compact'),
            'updated_at' => $product->updated_at?->toISOString(),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function search(string $term): array
    {
        $term = SearchTextBuilder::normalize($term);

        return Product::query()->where('search_text', 'like', '%'.$term.'%')->orderBy('id')->pluck('id')->all();
    }

    /**
     * @return array<int, int>
     */
    private function searchCompact(string $term): array
    {
        $term = SearchTextBuilder::compact(SearchTextBuilder::normalize($term));

        return Product::query()->where('search_compact', 'like', '%'.$term.'%')->orderBy('id')->pluck('id')->all();
    }
}
