<?php

namespace Tests\Feature\Catalog;

use App\Enums\CategoryKind;
use App\Enums\OilBaseType;
use App\Enums\OilEngineType;
use App\Enums\TirePosition;
use App\Enums\TubeType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OilSpec;
use App\Models\OilVariantSpec;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\TireSpec;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_tire_product_relations_and_casts(): void
    {
        $brand = Brand::factory()->create();
        $product = Product::factory()->tire()->for($brand)->create();

        $product->load('category', 'brand', 'variants.tireSpec');
        $variant = $product->variants->first();

        $this->assertSame(CategoryKind::Tire, $product->category->kind);
        $this->assertSame(CategoryKind::Tire, $product->kind());
        $this->assertTrue($product->brand->is($brand));
        $this->assertCount(1, $product->variants);
        $this->assertTrue($variant->product->is($product));
        $this->assertInstanceOf(TireSpec::class, $variant->tireSpec);
        $this->assertTrue($variant->tireSpec->variant->is($variant));
        $this->assertSame(TirePosition::Rear, $variant->tireSpec->position);
        $this->assertSame(TubeType::Tube, $variant->tireSpec->tube_type);
        $this->assertNull($variant->oilVariantSpec);
        $this->assertNull($product->oilSpec);
    }

    public function test_oil_product_relations_and_casts(): void
    {
        $product = Product::factory()->oil()->create();
        $variant = $product->variants()->first();

        $this->assertSame(CategoryKind::Oil, $product->kind());
        $this->assertInstanceOf(OilSpec::class, $product->oilSpec);
        $this->assertTrue($product->oilSpec->product->is($product));
        $this->assertSame(OilEngineType::FourStroke, $product->oilSpec->engine_type);
        $this->assertSame(OilBaseType::SemiSynthetic, $product->oilSpec->base_type);
        $this->assertInstanceOf(OilVariantSpec::class, $variant->oilVariantSpec);
        $this->assertTrue($variant->oilVariantSpec->variant->is($variant));
        $this->assertNull($variant->tireSpec);
    }

    public function test_category_tree_relations(): void
    {
        $root = Category::factory()->tire()->create();
        $child = Category::factory()->childOf($root)->create();

        $this->assertTrue($root->isRoot());
        $this->assertFalse($child->isRoot());
        $this->assertTrue($child->parent->is($root));
        $this->assertSame(CategoryKind::Tire, $child->kind);
        $this->assertTrue($root->children->first()->is($child));
    }

    public function test_products_and_specs_are_cast(): void
    {
        $product = Product::factory()->create([
            'specs' => [['label' => 'جنس', 'value' => 'آلومینیوم']],
            'is_featured' => 1,
        ]);

        $product = $product->fresh();

        $this->assertSame([['label' => 'جنس', 'value' => 'آلومینیوم']], $product->specs);
        $this->assertTrue($product->is_featured);
        $this->assertFalse($product->is_demo);
    }

    public function test_visible_scope_requires_active_product_category_and_variant(): void
    {
        $visible = Product::factory()->tire()->create();

        Product::factory()->tire()->inactive()->create();

        $inactiveCategory = Category::factory()->tire()->inactive()->create();
        Product::factory()->tire()->create(['category_id' => $inactiveCategory->id]);

        $draftOnly = Product::factory()->create();
        ProductVariant::factory()->draft()->for($draftOnly)->create();

        Product::factory()->create();

        $this->assertSame([$visible->id], Product::query()->visible()->pluck('id')->all());
    }

    public function test_primary_variant_is_active_with_lowest_sort_order_then_lowest_id(): void
    {
        $product = Product::factory()->create();

        ProductVariant::factory()->draft()->for($product)->create(['sort_order' => 0]);
        $expected = ProductVariant::factory()->for($product)->create(['sort_order' => 1]);
        ProductVariant::factory()->for($product)->create(['sort_order' => 1]);
        ProductVariant::factory()->for($product)->create(['sort_order' => 2]);

        $this->assertTrue($product->primaryVariant->is($expected));

        $eager = Product::query()->with('primaryVariant')->find($product->id);
        $this->assertTrue($eager->primaryVariant->is($expected));
    }

    public function test_primary_variant_is_null_without_active_variants(): void
    {
        $product = Product::factory()->create();
        ProductVariant::factory()->draft()->for($product)->create();

        $this->assertNull($product->primaryVariant);
    }

    public function test_active_variants_are_ordered_and_exclude_drafts(): void
    {
        $product = Product::factory()->create();

        $second = ProductVariant::factory()->for($product)->create(['sort_order' => 5]);
        ProductVariant::factory()->draft()->for($product)->create(['sort_order' => 0]);
        $first = ProductVariant::factory()->for($product)->create(['sort_order' => 1]);

        $this->assertSame([$first->id, $second->id], $product->activeVariants->pluck('id')->all());
    }

    public function test_min_price_counts_active_variants_only(): void
    {
        $product = Product::factory()->create();

        ProductVariant::factory()->for($product)->create(['price' => 300_000]);
        ProductVariant::factory()->for($product)->create(['price' => 200_000]);
        ProductVariant::factory()->draft()->for($product)->create(['price' => 100_000]);

        $loaded = Product::query()->withMinActivePrice()->find($product->id);

        $this->assertEquals(200_000, $loaded->min_price);
    }

    public function test_tire_width_and_oil_volume_display(): void
    {
        $metric = TireSpec::factory()->create(['width' => 90, 'aspect_ratio' => 90]);
        $inch = TireSpec::factory()->create(['size' => '2.75-17', 'width' => 2.75, 'aspect_ratio' => null]);
        $three = TireSpec::factory()->create(['size' => '3.00-18', 'width' => 3, 'aspect_ratio' => null]);

        $this->assertFalse($metric->fresh()->isInchSize());
        $this->assertSame('90', $metric->fresh()->displayWidth());
        $this->assertTrue($inch->fresh()->isInchSize());
        $this->assertSame('2.75', $inch->fresh()->displayWidth());
        $this->assertSame('3.00', $three->fresh()->displayWidth());

        $this->assertSame('1L', (new OilVariantSpec(['volume_ml' => 1000]))->displayVolume());
        $this->assertSame('1.3L', (new OilVariantSpec(['volume_ml' => 1300]))->displayVolume());
        $this->assertSame('0.8L', (new OilVariantSpec(['volume_ml' => 800]))->displayVolume());
        $this->assertSame('4L', (new OilVariantSpec(['volume_ml' => 4000]))->displayVolume());
    }

    public function test_search_columns_are_not_mass_assignable(): void
    {
        $product = new Product(['name' => 'x', 'search_text' => 'hacked', 'search_compact' => 'hacked']);

        $this->assertNull($product->search_text);
        $this->assertNull($product->search_compact);
    }

    public function test_catalog_models_do_not_use_soft_deletes(): void
    {
        $models = [Category::class, Brand::class, Product::class, ProductVariant::class, TireSpec::class, OilSpec::class, OilVariantSpec::class];

        foreach ($models as $model) {
            $this->assertNotContains(SoftDeletes::class, class_uses_recursive($model), $model);
        }
    }
}
