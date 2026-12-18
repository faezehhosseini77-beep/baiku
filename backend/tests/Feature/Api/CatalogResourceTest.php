<?php

namespace Tests\Feature\Api;

use App\Enums\CategoryKind;
use App\Http\Resources\Catalog\BrandResource;
use App\Http\Resources\Catalog\CategoryResource;
use App\Http\Resources\Catalog\ProductListResource;
use App\Http\Resources\Catalog\ProductResource;
use App\Http\Resources\Catalog\VariantResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductWriter;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Resources\Json\JsonResource;
use Tests\TestCase;

class CatalogResourceTest extends TestCase
{
    use RefreshDatabase;

    private const LIST_KEYS = [
        'id', 'slug', 'name', 'kind', 'category', 'brand', 'price', 'in_stock',
        'is_featured', 'is_demo', 'added_at', 'primary_variant',
    ];

    private const VARIANT_KEYS = ['id', 'sku', 'label', 'price', 'compare_at_price', 'in_stock', 'max_orderable'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
    }

    public function test_category_and_brand_resources(): void
    {
        $category = Category::query()->where('slug', 'tires')->firstOrFail();

        $this->assertSame([
            'id' => $category->id,
            'slug' => 'tires',
            'name' => 'لاستیک',
            'kind' => 'tire',
            'kind_label' => CategoryKind::Tire->label(),
            'sort_order' => 1,
        ], $this->payload(CategoryResource::make($category)));

        $brand = Product::query()->where('slug', 'tire-demo-1')->firstOrFail()->brand;

        $this->assertSame(['id' => $brand->id, 'slug' => $brand->slug, 'name' => 'برند نمونه الف'], $this->payload(BrandResource::make($brand)));
    }

    public function test_tire_list_item_matches_the_exported_demo_data(): void
    {
        $item = collect(CatalogSeeder::load('tires'))->firstWhere('id', 'tire-demo-1');
        $data = $this->payload(ProductListResource::make($this->listProduct('tire-demo-1')));

        $this->assertSame(self::LIST_KEYS, array_keys($data));
        $this->assertSame('tire-demo-1', $data['slug']);
        $this->assertSame($item['name'], $data['name']);
        $this->assertSame('tire', $data['kind']);
        $this->assertSame('tires', $data['category']['slug']);
        $this->assertSame($item['brand'], $data['brand']['name']);
        $this->assertSame($item['price'], $data['price']);
        $this->assertSame($item['inStock'], $data['in_stock']);
        $this->assertSame($item['popular'], $data['is_featured']);
        $this->assertTrue($data['is_demo']);
        $this->assertSame($item['addedAt'], $data['added_at']);

        $variant = $data['primary_variant'];
        $this->assertSame([...self::VARIANT_KEYS, 'tire'], array_keys($variant));
        $this->assertSame('DEMO-TIRE-1', $variant['sku']);
        $this->assertSame([
            'size' => $item['size'],
            'width' => $item['width'],
            'aspect_ratio' => $item['aspect'],
            'rim_diameter' => $item['rim'],
            'position' => $item['position'],
            'position_label' => 'عقب',
            'tube_type' => $item['tubeType'],
            'tube_type_label' => 'تیوب‌دار',
            'load_index' => null,
            'speed_rating' => null,
        ], $variant['tire']);
    }

    public function test_oil_product_page_has_product_and_variant_specs(): void
    {
        $item = collect(CatalogSeeder::load('oils'))->firstWhere('id', 'oil-demo-1');
        $product = Product::query()
            ->withMinActivePrice()
            ->withInStock()
            ->with(['category', 'brand', 'oilSpec', 'activeVariants.oilVariantSpec'])
            ->where('slug', 'oil-demo-1')
            ->firstOrFail();

        $data = $this->payload(ProductResource::make($product));

        $this->assertSame([...array_diff(self::LIST_KEYS, ['primary_variant']), 'description', 'specs', 'oil', 'variants'], array_keys($data));
        $this->assertSame('oil', $data['kind']);
        $this->assertSame([
            'engine_type' => '4T',
            'engine_type_label' => '4T',
            'viscosity' => '10W-40',
            'api_grade' => 'SL',
            'jaso_grade' => 'MA2',
            'base_type' => 'semi-synthetic',
            'base_type_label' => 'نیمه‌سنتتیک',
        ], $data['oil']);
        $this->assertCount(1, $data['variants']);
        $this->assertSame([...self::VARIANT_KEYS, 'oil'], array_keys($data['variants'][0]));
        $this->assertSame(['volume_ml' => 1000, 'volume' => $item['volume']], $data['variants'][0]['oil']);
        $this->assertSame($item['price'], $data['variants'][0]['price']);
    }

    public function test_exact_stock_is_never_exposed(): void
    {
        $products = Product::query()
            ->withMinActivePrice()
            ->withInStock()
            ->with(['category', 'brand', 'oilSpec', 'activeVariants.tireSpec', 'activeVariants.oilVariantSpec', 'primaryVariant.tireSpec'])
            ->get();

        $json = ProductResource::collection($products)->response()->getContent();

        $this->assertStringNotContainsString('stock_quantity', $json);
        $this->assertStringNotContainsString(':'.CatalogSeeder::DEMO_STOCK.',', str_replace(' ', '', $json));
        $this->assertStringNotContainsString('search_', $json);
        $this->assertStringNotContainsString('sales_count', $json);
    }

    public function test_max_orderable_is_capped_and_zero_when_unavailable(): void
    {
        $variant = ProductVariant::query()->where('sku', 'DEMO-TIRE-1')->firstOrFail();
        $cap = config('catalog.max_order_quantity');

        $this->assertSame(10, $cap);

        $cases = [
            [CatalogSeeder::DEMO_STOCK, true, true, $cap],
            [3, true, true, 3],
            [0, true, false, 0],
            [5, false, false, 0],
        ];

        foreach ($cases as [$stock, $active, $inStock, $max]) {
            $variant->forceFill(['stock_quantity' => $stock, 'is_active' => $active]);
            $data = $this->payload(VariantResource::make($variant));

            $this->assertSame($inStock, $data['in_stock'], "stock {$stock}");
            $this->assertSame($max, $data['max_orderable'], "stock {$stock}");
        }
    }

    public function test_out_of_stock_demo_products_report_in_stock_false(): void
    {
        $item = collect(CatalogSeeder::load('tires'))->firstWhere('inStock', false);
        $this->assertNotNull($item, 'the demo data should contain an out-of-stock tire');

        $data = $this->payload(ProductListResource::make($this->listProduct($item['id'])));

        $this->assertFalse($data['in_stock']);
        $this->assertSame(0, $data['primary_variant']['max_orderable']);
    }

    public function test_fields_that_need_a_query_are_left_out_when_not_provided(): void
    {
        $product = Product::query()->where('slug', 'tire-demo-1')->firstOrFail();

        $data = $this->payload(ProductListResource::make($product));

        $this->assertSame(['id', 'slug', 'name', 'is_featured', 'is_demo', 'added_at'], array_keys($data));
        $this->assertFalse($product->relationLoaded('category'));
        $this->assertFalse($product->relationLoaded('brand'));
    }

    public function test_product_page_lists_only_active_variants_and_lowest_active_price(): void
    {
        $category = Category::query()->where('slug', 'accessories')->firstOrFail();
        $this->app->make(ProductWriter::class)->create([
            'category_id' => $category->id,
            'name' => 'Gloves',
            'slug' => 'gloves',
            'variants' => [
                ['sku' => 'GL-L', 'label' => 'L', 'price' => 500000, 'stock_quantity' => 2, 'is_active' => true, 'sort_order' => 2],
                ['sku' => 'GL-M', 'label' => 'M', 'price' => 450000, 'compare_at_price' => 520000, 'stock_quantity' => 0, 'is_active' => true, 'sort_order' => 1],
                ['sku' => 'GL-S', 'label' => 'S', 'price' => 100, 'stock_quantity' => 50, 'is_active' => false, 'sort_order' => 0],
            ],
        ]);

        $product = Product::query()
            ->withMinActivePrice()
            ->withInStock()
            ->with(['category', 'brand', 'activeVariants.tireSpec', 'activeVariants.oilVariantSpec', 'primaryVariant'])
            ->where('slug', 'gloves')
            ->firstOrFail();

        $data = $this->payload(ProductResource::make($product));

        $this->assertNull($data['brand']);
        $this->assertSame('accessory', $data['kind']);
        $this->assertSame(450000, $data['price']);
        $this->assertTrue($data['in_stock']);
        $this->assertSame(['GL-M', 'GL-L'], array_column($data['variants'], 'sku'));
        $this->assertSame(self::VARIANT_KEYS, array_keys($data['variants'][0]));
        $this->assertSame(520000, $data['variants'][0]['compare_at_price']);
        $this->assertSame(2, $data['variants'][1]['max_orderable']);
        $this->assertSame('GL-M', $data['primary_variant']['sku']);
        $this->assertArrayNotHasKey('oil', $data);
    }

    private function listProduct(string $slug): Product
    {
        return Product::query()
            ->withMinActivePrice()
            ->withInStock()
            ->with(['category', 'brand', 'primaryVariant.tireSpec', 'primaryVariant.oilVariantSpec'])
            ->where('slug', $slug)
            ->firstOrFail();
    }

    /**
     * The resource exactly as it is sent to the client, without the "data" wrapper.
     *
     * @return array<string, mixed>
     */
    private function payload(JsonResource $resource): array
    {
        return $resource->response()->getData(true)['data'];
    }
}
