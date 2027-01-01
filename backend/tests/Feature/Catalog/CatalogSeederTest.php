<?php

namespace Tests\Feature\Catalog;

use App\Enums\CategoryKind;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class CatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<string, mixed>> */
    private array $tires;

    /** @var array<int, array<string, mixed>> */
    private array $oils;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tires = CatalogSeeder::load('tires');
        $this->oils = CatalogSeeder::load('oils');
    }

    public function test_exported_json_files_are_usable(): void
    {
        $this->assertNotEmpty($this->tires);
        $this->assertNotEmpty($this->oils);

        foreach ([...$this->tires, ...$this->oils] as $item) {
            $this->assertArrayNotHasKey('image', $item, $item['id']);
            $this->assertTrue($item['demo'], $item['id']);
        }

        $ids = array_column([...$this->tires, ...$this->oils], 'id');
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    public function test_it_seeds_categories_and_exactly_the_brands_found_in_the_json(): void
    {
        $this->seed(CatalogSeeder::class);

        $expectedBrands = array_values(array_unique(array_column([...$this->tires, ...$this->oils], 'brand')));
        sort($expectedBrands);

        $brands = Brand::query()->pluck('name')->all();
        sort($brands);

        $this->assertSame($expectedBrands, $brands);
        $this->assertSame(['tires', 'oils', 'parts', 'accessories', 'others'], Category::query()->whereNull('parent_id')->orderBy('sort_order')->pluck('slug')->all());
        $this->assertSame(
            [CategoryKind::Tire, CategoryKind::Oil, CategoryKind::Part, CategoryKind::Accessory, CategoryKind::Other],
            Category::query()->whereNull('parent_id')->orderBy('sort_order')->get()->pluck('kind')->all(),
        );
        $this->assertSame(['روغن موتور', 'روغن گیربکس'], Category::query()->whereHas('parent', fn ($oils) => $oils->where('slug', 'oils'))->orderBy('sort_order')->pluck('name')->all());
    }

    public function test_every_tire_is_seeded_with_its_specs(): void
    {
        $this->seed(CatalogSeeder::class);

        foreach ($this->tires as $item) {
            $product = Product::query()->with('category', 'brand', 'variants.tireSpec')->where('slug', $item['id'])->firstOrFail();
            $variant = $product->variants->sole();
            $spec = $variant->tireSpec;

            $this->assertSame(CategoryKind::Tire, $product->kind());
            $this->assertSame($item['name'], $product->name);
            $this->assertSame($item['brand'], $product->brand->name);
            $this->assertTrue($product->is_demo);
            $this->assertSame($item['popular'], $product->is_featured);
            $this->assertSame($item['sales'], $product->sales_count);
            $this->assertSame($item['addedAt'], $product->created_at->toDateString());

            $this->assertSame(CatalogSeeder::sku($item), $variant->sku);
            $this->assertMatchesRegularExpression('/^DEMO-TIRE-\d+$/', $variant->sku);
            $this->assertSame($item['price'], $variant->price);
            $this->assertSame($item['inStock'] ? 999 : 0, $variant->stock_quantity);
            $this->assertTrue($variant->is_active);

            $this->assertSame($item['size'], $spec->size);
            $this->assertSame($item['width'], $spec->displayWidth(), $item['id']);
            $this->assertSame($item['aspect'], $spec->aspect_ratio);
            $this->assertSame($item['rim'], $spec->rim_diameter);
            $this->assertSame($item['tubeType'], $spec->tube_type->value);
            $this->assertNull($spec->load_index);
            $this->assertNull($spec->speed_rating);
        }
    }

    public function test_every_oil_is_seeded_with_its_specs(): void
    {
        $this->seed(CatalogSeeder::class);

        foreach ($this->oils as $item) {
            $product = Product::query()->with('brand', 'oilSpec', 'variants.oilVariantSpec')->where('slug', $item['id'])->firstOrFail();
            $variant = $product->variants->sole();

            $this->assertSame(CategoryKind::Oil, $product->kind());
            $this->assertSame($item['brand'], $product->brand->name);
            $this->assertSame($item['addedAt'], $product->created_at->toDateString());

            $this->assertSame($item['oilType'], $product->oilSpec->engine_type->value);
            $this->assertSame($item['viscosity'], $product->oilSpec->viscosity);
            $this->assertSame($item['api'], $product->oilSpec->api_grade);
            $this->assertSame($item['jaso'], $product->oilSpec->jaso_grade);
            $this->assertSame($item['base'], $product->oilSpec->base_type->value);

            $this->assertMatchesRegularExpression('/^DEMO-OIL-\d+$/', $variant->sku);
            $this->assertSame($item['price'], $variant->price);
            $this->assertSame($item['inStock'] ? 999 : 0, $variant->stock_quantity);
            $this->assertSame($item['volume'], $variant->oilVariantSpec->displayVolume());
        }
    }

    public function test_all_seeded_products_are_visible_and_searchable(): void
    {
        $this->seed(CatalogSeeder::class);

        $total = count($this->tires) + count($this->oils);

        $this->assertSame($total, Product::query()->count());
        $this->assertSame($total, Product::query()->visible()->count());

        $this->artisan('baiku:rebuild-search', ['--check' => true])->assertSuccessful();

        $inch = collect($this->tires)->first(fn (array $item) => $item['aspect'] === null);

        if ($inch !== null) {
            $compact = preg_replace('/[\s\-\/.]/', '', $inch['size']);
            $this->assertTrue(Product::query()->where('slug', $inch['id'])->where('search_compact', 'like', "%{$compact}%")->exists());
        }
    }

    public function test_running_the_seeder_twice_changes_nothing(): void
    {
        $this->seed(CatalogSeeder::class);

        $before = $this->snapshot();

        $this->seed(CatalogSeeder::class);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_volume_and_sku_helpers(): void
    {
        $this->assertSame(1000, CatalogSeeder::volumeMl('1L'));
        $this->assertSame(1300, CatalogSeeder::volumeMl('1.3L'));
        $this->assertSame(4000, CatalogSeeder::volumeMl('4L'));
        $this->assertSame('DEMO-TIRE-12', CatalogSeeder::sku(['id' => 'tire-demo-12']));
        $this->assertSame('DEMO-OIL-3', CatalogSeeder::sku(['id' => 'oil-demo-3']));

        $this->expectException(RuntimeException::class);
        CatalogSeeder::volumeMl('1 لیتر');
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'categories' => Category::query()->orderBy('id')->get(['id', 'slug', 'name', 'kind'])->toArray(),
            'brands' => Brand::query()->orderBy('id')->get(['id', 'slug', 'name'])->toArray(),
            'products' => Product::query()->orderBy('id')->get(['id', 'slug', 'brand_id', 'search_text', 'search_compact'])->toArray(),
            'variants' => ProductVariant::query()->orderBy('id')->get(['id', 'product_id', 'sku', 'price', 'stock_quantity'])->toArray(),
        ];
    }
}
