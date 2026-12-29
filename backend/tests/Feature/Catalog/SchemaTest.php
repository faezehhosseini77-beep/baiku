<?php

namespace Tests\Feature\Catalog;

use App\Enums\CategoryKind;
use App\Enums\OilBaseType;
use App\Enums\OilEngineType;
use App\Enums\TirePosition;
use App\Enums\TubeType;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Verifies the catalog constraints that MySQL itself enforces
 * (foreign keys, unique indexes, NOT NULL and CHECK constraints).
 * Rows are inserted with the query builder on purpose: these tests
 * must prove the database rejects bad data even without the models.
 */
class SchemaTest extends TestCase
{
    use RefreshDatabase;

    private const CHECK_VIOLATION = 3819;

    private const DUPLICATE_ENTRY = 1062;

    private const COLUMN_CANNOT_BE_NULL = 1048;

    private const NO_DEFAULT_VALUE = 1364;

    private const ROW_IS_REFERENCED = 1451;

    private const PARENT_ROW_MISSING = 1452;

    private int $sequence = 0;

    public function test_catalog_tables_and_key_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('categories', ['id', 'parent_id', 'kind', 'slug', 'name', 'sort_order', 'is_active']));
        $this->assertTrue(Schema::hasColumns('brands', ['id', 'name', 'slug', 'is_active']));
        $this->assertTrue(Schema::hasColumns('products', ['id', 'category_id', 'brand_id', 'name', 'slug', 'description', 'specs', 'search_text', 'search_compact', 'is_active', 'is_featured', 'is_demo', 'sales_count']));
        $this->assertTrue(Schema::hasColumns('product_variants', ['id', 'product_id', 'sku', 'label', 'price', 'compare_at_price', 'cost_price', 'stock_quantity', 'is_active', 'sort_order']));
        $this->assertTrue(Schema::hasColumns('tire_specs', ['variant_id', 'size', 'width', 'aspect_ratio', 'rim_diameter', 'position', 'tube_type', 'load_index', 'speed_rating']));
        $this->assertTrue(Schema::hasColumns('oil_specs', ['product_id', 'engine_type', 'viscosity', 'api_grade', 'jaso_grade', 'base_type']));
        $this->assertTrue(Schema::hasColumns('oil_variant_specs', ['variant_id', 'volume_ml']));

        // The catalog has no soft deletes (decision T2).
        $this->assertFalse(Schema::hasColumn('products', 'deleted_at'));
        $this->assertFalse(Schema::hasColumn('product_variants', 'deleted_at'));
    }

    public function test_root_categories_may_have_any_kind(): void
    {
        foreach (CategoryKind::cases() as $kind) {
            $this->category($kind);
        }

        $this->assertSame(count(CategoryKind::cases()), DB::table('categories')->whereNull('parent_id')->count());
    }

    public function test_child_category_must_have_the_same_kind_as_its_parent(): void
    {
        $tires = $this->category(CategoryKind::Tire);

        $this->category(CategoryKind::Tire, $tires);

        $this->assertQueryFails(self::PARENT_ROW_MISSING, fn () => $this->category(CategoryKind::Oil, $tires));
    }

    public function test_child_category_kind_cannot_be_changed_on_its_own(): void
    {
        $tires = $this->category(CategoryKind::Tire);
        $child = $this->category(CategoryKind::Tire, $tires);

        $this->assertQueryFails(self::PARENT_ROW_MISSING, fn () => DB::table('categories')
            ->where('id', $child)
            ->update(['kind' => CategoryKind::Oil->value]));
    }

    public function test_parent_kind_cannot_change_while_it_has_children(): void
    {
        $tires = $this->category(CategoryKind::Tire);
        $this->category(CategoryKind::Tire, $tires);

        $this->assertQueryFails(self::ROW_IS_REFERENCED, fn () => DB::table('categories')
            ->where('id', $tires)
            ->update(['kind' => CategoryKind::Oil->value]));
    }

    public function test_category_with_children_cannot_be_deleted(): void
    {
        $tires = $this->category(CategoryKind::Tire);
        $this->category(CategoryKind::Tire, $tires);

        $this->assertQueryFails(self::ROW_IS_REFERENCED, fn () => DB::table('categories')->where('id', $tires)->delete());
    }

    public function test_variant_price_is_required(): void
    {
        $product = $this->product($this->category(CategoryKind::Tire));

        $this->assertQueryFails(self::NO_DEFAULT_VALUE, fn () => DB::table('product_variants')->insert([
            'product_id' => $product,
            'sku' => $this->nextSku(),
        ]));

        $this->assertQueryFails(self::COLUMN_CANNOT_BE_NULL, fn () => $this->variant($product, ['price' => null]));
    }

    public function test_active_variant_requires_a_positive_price(): void
    {
        $product = $this->product($this->category(CategoryKind::Tire));

        $this->assertQueryFails(self::CHECK_VIOLATION, fn () => $this->variant($product, ['price' => 0, 'is_active' => true]));

        $this->variant($product, ['price' => 1_850_000, 'is_active' => true]);

        $this->assertSame(1, DB::table('product_variants')->count());
    }

    public function test_draft_variant_may_have_zero_price_but_cannot_be_activated_with_it(): void
    {
        $product = $this->product($this->category(CategoryKind::Tire));
        $draft = $this->variant($product, ['price' => 0, 'is_active' => false]);

        $this->assertQueryFails(self::CHECK_VIOLATION, fn () => DB::table('product_variants')
            ->where('id', $draft)
            ->update(['is_active' => true]));

        DB::table('product_variants')->where('id', $draft)->update(['price' => 990_000, 'is_active' => true]);

        $this->assertTrue((bool) DB::table('product_variants')->where('id', $draft)->value('is_active'));
    }

    public function test_new_variants_are_drafts_by_default(): void
    {
        $product = $this->product($this->category(CategoryKind::Tire));

        $id = DB::table('product_variants')->insertGetId([
            'product_id' => $product,
            'sku' => $this->nextSku(),
            'price' => 0,
        ]);

        $this->assertFalse((bool) DB::table('product_variants')->where('id', $id)->value('is_active'));
    }

    public function test_compare_at_price_must_be_greater_than_price(): void
    {
        $product = $this->product($this->category(CategoryKind::Tire));

        $this->assertQueryFails(self::CHECK_VIOLATION, fn () => $this->variant($product, ['price' => 1000, 'compare_at_price' => 1000]));
        $this->assertQueryFails(self::CHECK_VIOLATION, fn () => $this->variant($product, ['price' => 1000, 'compare_at_price' => 900]));

        $this->variant($product, ['price' => 1000, 'compare_at_price' => 1200]);
        $this->variant($product, ['price' => 1000, 'compare_at_price' => null]);

        $this->assertSame(2, DB::table('product_variants')->count());
    }

    public function test_sku_and_slugs_are_unique(): void
    {
        $category = $this->category(CategoryKind::Tire, null, 'tires');
        $product = $this->product($category, null, 'tire-demo-1');
        $this->variant($product, ['sku' => 'DEMO-TIRE-1']);
        $this->brand('demo-a');

        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => $this->category(CategoryKind::Tire, null, 'tires'));
        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => $this->product($category, null, 'tire-demo-1'));
        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => $this->variant($product, ['sku' => 'DEMO-TIRE-1']));
        $this->assertQueryFails(self::DUPLICATE_ENTRY, fn () => $this->brand('demo-a'));
    }

    public function test_category_and_brand_with_products_cannot_be_deleted(): void
    {
        $category = $this->category(CategoryKind::Oil);
        $brand = $this->brand();
        $this->product($category, $brand);

        $this->assertQueryFails(self::ROW_IS_REFERENCED, fn () => DB::table('categories')->where('id', $category)->delete());
        $this->assertQueryFails(self::ROW_IS_REFERENCED, fn () => DB::table('brands')->where('id', $brand)->delete());
    }

    public function test_deleting_a_variant_deletes_its_tire_specs(): void
    {
        $product = $this->product($this->category(CategoryKind::Tire));
        $variant = $this->variant($product);

        DB::table('tire_specs')->insert([
            'variant_id' => $variant,
            'size' => '2.75-17',
            'width' => 2.75,
            'aspect_ratio' => null,
            'rim_diameter' => 17,
            'position' => TirePosition::Front->value,
            'tube_type' => TubeType::Tube->value,
        ]);

        $this->assertSame('2.75', DB::table('tire_specs')->where('variant_id', $variant)->value('width'));

        DB::table('product_variants')->where('id', $variant)->delete();

        $this->assertSame(0, DB::table('tire_specs')->count());
    }

    public function test_deleting_a_product_cascades_to_variants_and_oil_specs(): void
    {
        $product = $this->product($this->category(CategoryKind::Oil));
        $variant = $this->variant($product);

        DB::table('oil_specs')->insert([
            'product_id' => $product,
            'engine_type' => OilEngineType::FourStroke->value,
            'viscosity' => '10W-40',
            'api_grade' => 'SL',
            'jaso_grade' => 'MA2',
            'base_type' => OilBaseType::SemiSynthetic->value,
        ]);
        DB::table('oil_variant_specs')->insert(['variant_id' => $variant, 'volume_ml' => 1000]);

        DB::table('products')->where('id', $product)->delete();

        $this->assertSame(0, DB::table('product_variants')->count());
        $this->assertSame(0, DB::table('oil_specs')->count());
        $this->assertSame(0, DB::table('oil_variant_specs')->count());
    }

    private function assertQueryFails(int $expectedMysqlError, callable $query): void
    {
        try {
            $query();
        } catch (QueryException $e) {
            $this->assertSame($expectedMysqlError, $e->errorInfo[1] ?? null, $e->getMessage());

            return;
        }

        $this->fail("Expected the query to fail with MySQL error {$expectedMysqlError}.");
    }

    private function category(CategoryKind $kind, ?int $parentId = null, ?string $slug = null): int
    {
        return DB::table('categories')->insertGetId([
            'parent_id' => $parentId,
            'kind' => $kind->value,
            'slug' => $slug ?? $kind->value.'-'.(++$this->sequence),
            'name' => $kind->label(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function brand(?string $slug = null): int
    {
        return DB::table('brands')->insertGetId([
            'name' => 'Brand',
            'slug' => $slug ?? 'brand-'.(++$this->sequence),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function product(int $categoryId, ?int $brandId = null, ?string $slug = null): int
    {
        return DB::table('products')->insertGetId([
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'name' => 'Product',
            'slug' => $slug ?? 'product-'.(++$this->sequence),
            'search_text' => '',
            'search_compact' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function variant(int $productId, array $overrides = []): int
    {
        return DB::table('product_variants')->insertGetId(array_merge([
            'product_id' => $productId,
            'sku' => $this->nextSku(),
            'price' => 1_000_000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function nextSku(): string
    {
        return 'SKU-'.(++$this->sequence);
    }
}
