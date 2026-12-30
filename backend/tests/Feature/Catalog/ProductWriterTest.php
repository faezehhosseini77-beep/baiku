<?php

namespace Tests\Feature\Catalog;

use App\Enums\OilEngineType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductWriter;
use App\Services\Catalog\TireSize;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductWriterTest extends TestCase
{
    use RefreshDatabase;

    private ProductWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->writer = $this->app->make(ProductWriter::class);
    }

    public function test_it_creates_a_tire_product_with_variants_specs_and_search_text(): void
    {
        $brand = Brand::factory()->create(['name' => 'Kenda']);
        $category = Category::factory()->tire()->create(['name' => 'لاستیک عقب']);

        $product = $this->writer->create($this->tirePayload($category, ['brand_id' => $brand->id]));

        $this->assertSame('kenda-k270', $product->slug);
        $this->assertCount(2, $product->variants);

        $variant = $product->variants()->where('sku', 'T-90')->first();
        $this->assertSame(1_500_000, $variant->price);
        $this->assertSame('90/90-17', $variant->tireSpec->size);

        $this->assertStringContainsString('kenda', $product->search_text);
        $this->assertStringContainsString('لاستیک عقب', $product->search_text);
        $this->assertStringContainsString('90/90-17', $product->search_text);
        $this->assertStringContainsString('2.75', $product->search_text);
        $this->assertStringContainsString('909017', $product->search_compact);
        $this->assertStringContainsString('27517', $product->search_compact);
    }

    public function test_it_creates_an_oil_product_with_product_and_variant_specs(): void
    {
        $category = Category::factory()->oil()->create();

        $product = $this->writer->create($this->oilPayload($category));

        $this->assertSame(OilEngineType::FourStroke, $product->oilSpec->engine_type);
        $this->assertSame('10W-40', $product->oilSpec->viscosity);
        $this->assertSame([1000, 4000], $product->variants()->orderBy('sort_order')->get()
            ->map(fn (ProductVariant $variant) => $variant->oilVariantSpec->volume_ml)->all());
        $this->assertStringContainsString('10w-40', $product->search_text);
        $this->assertStringContainsString('api sl', $product->search_text);
        $this->assertStringContainsString('jaso ma2', $product->search_text);
        $this->assertStringContainsString('1l', $product->search_text);
        $this->assertStringContainsString('10w40', $product->search_compact);
    }

    public function test_it_creates_a_part_with_display_specs(): void
    {
        $category = Category::factory()->create();

        $product = $this->writer->create([
            'category_id' => $category->id,
            'name' => 'لنت ترمز جلو',
            'slug' => 'front-brake-pad',
            'specs' => [['label' => 'جنس', 'value' => 'سرامیکی']],
            'variants' => [['sku' => 'P-1', 'price' => 450_000, 'is_active' => true]],
        ]);

        $this->assertSame([['label' => 'جنس', 'value' => 'سرامیکی']], $product->specs);
        $this->assertNull($product->variants->first()->tireSpec);
        $this->assertStringContainsString('لنت ترمز جلو', $product->search_text);
    }

    public function test_created_at_can_be_given_for_imports(): void
    {
        $category = Category::factory()->create();

        $product = $this->writer->create([
            'category_id' => $category->id,
            'name' => 'آینه',
            'slug' => 'mirror',
            'created_at' => '2025-01-15 10:00:00',
            'variants' => [['sku' => 'M-1', 'price' => 90_000, 'is_active' => true]],
        ]);

        $this->assertSame('2025-01-15 10:00:00', $product->created_at->format('Y-m-d H:i:s'));
    }

    public function test_search_columns_cannot_be_set_through_the_payload(): void
    {
        $category = Category::factory()->create();

        $product = $this->writer->create([
            'category_id' => $category->id,
            'name' => 'زنجیر',
            'slug' => 'chain',
            'search_text' => 'hacked',
            'search_compact' => 'hacked',
            'variants' => [['sku' => 'C-1', 'price' => 90_000, 'is_active' => true]],
        ]);

        $this->assertStringNotContainsString('hacked', $product->search_text);
        $this->assertStringNotContainsString('hacked', $product->search_compact);
    }

    public function test_create_requires_at_least_one_variant(): void
    {
        $category = Category::factory()->create();

        $this->assertValidationError('variants', fn () => $this->writer->create([
            'category_id' => $category->id,
            'name' => 'x',
            'slug' => 'x',
            'variants' => [],
        ]));

        $this->assertDatabaseCount('products', 0);
    }

    public function test_active_variant_needs_a_positive_price(): void
    {
        $category = Category::factory()->create();
        $payload = $this->partPayload($category, [['sku' => 'A-1', 'price' => 0, 'is_active' => true]]);

        $this->assertValidationError('variants.0.price', fn () => $this->writer->create($payload));
        $this->assertDatabaseCount('products', 0);
    }

    public function test_draft_variant_may_have_price_zero(): void
    {
        $category = Category::factory()->create();

        $product = $this->writer->create($this->partPayload($category, [['sku' => 'A-1', 'price' => 0, 'is_active' => false]]));

        $this->assertSame(0, $product->variants->first()->price);
    }

    public function test_compare_at_price_must_be_greater_than_price(): void
    {
        $category = Category::factory()->create();
        $payload = $this->partPayload($category, [
            ['sku' => 'A-1', 'price' => 100_000, 'compare_at_price' => 100_000, 'is_active' => true],
        ]);

        $this->assertValidationError('variants.0.compare_at_price', fn () => $this->writer->create($payload));
    }

    public function test_sku_must_be_unique_within_payload_and_across_products(): void
    {
        $category = Category::factory()->create();

        $this->assertValidationError('variants.1.sku', fn () => $this->writer->create($this->partPayload($category, [
            ['sku' => 'DUP', 'price' => 1000, 'is_active' => true],
            ['sku' => 'DUP', 'price' => 2000, 'is_active' => true],
        ])));

        $this->writer->create($this->partPayload($category, [['sku' => 'TAKEN', 'price' => 1000, 'is_active' => true]]));

        $this->assertValidationError('variants.0.sku', fn () => $this->writer->create([
            ...$this->partPayload($category, [['sku' => 'TAKEN', 'price' => 1000, 'is_active' => true]]),
            'slug' => 'another-product',
        ]));
    }

    public function test_tire_variants_need_tire_specs_and_reject_oil_fields(): void
    {
        $category = Category::factory()->tire()->create();

        $this->assertValidationError('variants.0.tire', fn () => $this->writer->create(
            $this->partPayload($category, [['sku' => 'T-1', 'price' => 1000, 'is_active' => true]]),
        ));

        $payload = $this->tirePayload($category);
        $payload['variants'][0]['volume_ml'] = 1000;
        $this->assertValidationError('variants.0.volume_ml', fn () => $this->writer->create($payload));

        $payload = $this->tirePayload($category);
        $payload['variants'][0]['tire']['tube_type'] = 'middle';
        $this->assertValidationError('variants.0.tire.tube_type', fn () => $this->writer->create($payload));
    }

    public function test_the_tire_size_label_must_match_its_parts(): void
    {
        $category = Category::factory()->tire()->create();

        $cases = [
            ['size', '90/90-18', 'variants.0.tire.size'],          // label says 18, rim is 17
            ['size', '90/90-17 ', 'variants.0.tire.size'],         // stray space
            ['width', 90.5, 'variants.0.tire.width'],              // metric width is a whole number
        ];

        foreach ($cases as [$field, $value, $key]) {
            $payload = $this->tirePayload($category);
            $payload['variants'][0]['tire'][$field] = $value;
            $this->assertValidationError($key, fn () => $this->writer->create($payload));
        }

        $payload = $this->tirePayload($category);
        $payload['variants'][1]['tire'] = [...$payload['variants'][1]['tire'], 'size' => '2.75-17', 'width' => 27.5];
        $this->assertValidationError('variants.1.tire.width', fn () => $this->writer->create($payload)); // inch width too large

        $payload = $this->tirePayload($category);
        $payload['variants'][1]['tire']['size'] = '3.00-17';
        $payload['variants'][1]['tire']['width'] = 3;
        $this->assertSame('3.00-17', $this->writer->create($payload)->variants()->where('sku', 'T-275')->first()->tireSpec->size);

        $this->assertSame('90/90-17', TireSize::format('90', '90', '17'));
        $this->assertSame('2.75-17', TireSize::format(2.75, null, 17));
        $this->assertNull(TireSize::format(null, 90, 17));
        $this->assertNull(TireSize::format('90.5', '90', '17'), 'no rounding into a valid-looking size');
        $this->assertNull(TireSize::format('27.5', null, '17'));
    }

    public function test_oil_specs_and_volume_are_optional_but_checked(): void
    {
        $category = Category::factory()->oil()->create();

        $payload = $this->oilPayload($category);
        unset($payload['oil']);
        $this->assertValidationError('oil', fn () => $this->writer->create($payload));

        $payload = $this->oilPayload($category);
        $payload['variants'][0]['volume_ml'] = 0;
        $this->assertValidationError('variants.0.volume_ml', fn () => $this->writer->create($payload));

        $payload = $this->oilPayload($category);
        $payload['oil']['engine_type'] = '3T';
        $this->assertValidationError('oil.engine_type', fn () => $this->writer->create($payload));

        $payload = $this->oilPayload($category);
        $payload['oil'] = array_fill_keys(['engine_type', 'viscosity', 'api_grade', 'jaso_grade', 'base_type'], null);
        $payload['variants'][0]['volume_ml'] = null;
        $oil = $this->writer->create($payload);
        $variant = $oil->variants()->where('sku', 'O-1')->sole();
        $this->assertNull($oil->oilSpec->engine_type);
        $this->assertNull($variant->oilVariantSpec);

        // Given later, then taken away again.
        $payload['variants'][0]['volume_ml'] = 1000;
        $this->writer->update($oil, $payload);
        $this->assertSame(1000, $variant->fresh()->oilVariantSpec->volume_ml);
        $payload['variants'][0]['volume_ml'] = null;
        $this->writer->update($oil->fresh(), $payload);
        $this->assertNull($variant->fresh()->oilVariantSpec);
    }

    public function test_parts_reject_tire_and_oil_fields(): void
    {
        $category = Category::factory()->create();

        $payload = $this->partPayload($category, [['sku' => 'P-1', 'price' => 1000, 'is_active' => true, 'volume_ml' => 1000]]);
        $this->assertValidationError('variants.0.volume_ml', fn () => $this->writer->create($payload));

        $payload = [...$this->partPayload($category, [['sku' => 'P-1', 'price' => 1000, 'is_active' => true]]), 'oil' => ['engine_type' => '4T']];
        $this->assertValidationError('oil', fn () => $this->writer->create($payload));
    }

    public function test_update_changes_fields_upserts_variants_by_sku_and_rebuilds_search_text(): void
    {
        $category = Category::factory()->tire()->create();
        $product = $this->writer->create($this->tirePayload($category));
        $variantId = $product->variants()->where('sku', 'T-90')->value('id');

        $payload = $this->tirePayload($category);
        $payload['name'] = 'Kenda K761';
        $payload['variants'][0]['price'] = 1_650_000;
        $payload['variants'][0]['tire']['production_date'] = '1404/05';
        $payload['variants'][] = [
            'sku' => 'T-100',
            'price' => 1_900_000,
            'is_active' => true,
            'sort_order' => 2,
            'tire' => [
                'size' => '100/80-17',
                'width' => 100,
                'aspect_ratio' => 80,
                'rim_diameter' => 17,
                'tube_type' => 'tubeless',
            ],
        ];

        $updated = $this->writer->update($product, $payload);

        $variant = $updated->variants()->where('sku', 'T-90')->first();
        $this->assertSame($variantId, $variant->id);
        $this->assertSame(1_650_000, $variant->price);
        $this->assertSame('1404/05', $variant->tireSpec->production_date);
        $this->assertCount(3, $updated->variants);
        $this->assertStringContainsString('k761', $updated->search_text);
        $this->assertStringNotContainsString('k270', $updated->search_text);
        $this->assertStringContainsString('100/80-17', $updated->search_text);
    }

    public function test_update_never_writes_a_saved_variants_stock_but_sets_a_new_ones(): void
    {
        $category = Category::factory()->tire()->create();
        $product = $this->writer->create($this->tirePayload($category));
        $this->assertSame(5, $product->variants()->where('sku', 'T-90')->value('stock_quantity'), 'starting stock on create');

        // a sale happens after the payload was built (stock 5 -> 3)
        ProductVariant::query()->where('sku', 'T-90')->decrement('stock_quantity', 2);

        $payload = $this->tirePayload($category);
        $payload['variants'][0]['stock_quantity'] = 5; // stale value from the form
        $payload['variants'][0]['price'] = 1_650_000;
        $payload['variants'][] = [
            'sku' => 'T-100',
            'price' => 1_900_000,
            'stock_quantity' => 7,
            'is_active' => true,
            'sort_order' => 2,
            'tire' => ['size' => '100/80-17', 'width' => 100, 'aspect_ratio' => 80, 'rim_diameter' => 17, 'tube_type' => 'tubeless'],
        ];
        $this->writer->update($product, $payload);

        $saved = ProductVariant::query()->where('sku', 'T-90')->firstOrFail();
        $this->assertSame(3, $saved->stock_quantity, 'the sale stands');
        $this->assertSame(1_650_000, $saved->price, 'other fields still update');
        $this->assertSame(7, ProductVariant::query()->where('sku', 'T-100')->value('stock_quantity'), 'a new variant gets its starting stock');
    }

    public function test_partial_update_keeps_variants_and_specs(): void
    {
        $category = Category::factory()->tire()->create();
        $product = $this->writer->create($this->tirePayload($category));

        $updated = $this->writer->update($product, ['is_featured' => true]);

        $this->assertTrue($updated->is_featured);
        $this->assertCount(2, $updated->variants);
        $this->assertSame($product->search_text, $updated->search_text);
    }

    public function test_deactivated_variants_leave_the_search_text(): void
    {
        $category = Category::factory()->tire()->create();
        $product = $this->writer->create($this->tirePayload($category));

        $payload = $this->tirePayload($category);
        $payload['variants'][1]['is_active'] = false;

        $updated = $this->writer->update($product, ['variants' => [$payload['variants'][1]]]);

        $this->assertStringNotContainsString('2.75', $updated->search_text);
        $this->assertStringContainsString('90/90-17', $updated->search_text);
    }

    public function test_product_can_move_only_to_a_category_of_the_same_kind(): void
    {
        $tires = Category::factory()->tire()->create();
        $otherTires = Category::factory()->tire()->create(['name' => 'لاستیک جلو']);
        $oils = Category::factory()->oil()->create();
        $product = $this->writer->create($this->tirePayload($tires));

        $this->assertValidationError('category_id', fn () => $this->writer->update($product, ['category_id' => $oils->id]));

        $moved = $this->writer->update($product, ['category_id' => $otherTires->id]);

        $this->assertSame($otherTires->id, $moved->category_id);
        $this->assertStringContainsString('لاستیک جلو', $moved->search_text);
    }

    public function test_slug_must_be_unique_but_may_stay_the_same_on_update(): void
    {
        $category = Category::factory()->create();
        $first = $this->writer->create($this->partPayload($category, [['sku' => 'A', 'price' => 1000, 'is_active' => true]]));

        $this->assertValidationError('slug', fn () => $this->writer->create(
            $this->partPayload($category, [['sku' => 'B', 'price' => 1000, 'is_active' => true]]),
        ));

        $updated = $this->writer->update($first, ['slug' => $first->slug, 'name' => 'نام تازه']);
        $this->assertSame('نام تازه', $updated->name);
    }

    public function test_failed_update_changes_nothing(): void
    {
        $category = Category::factory()->create();
        $product = $this->writer->create($this->partPayload($category, [['sku' => 'A', 'price' => 1000, 'is_active' => true]]));

        $this->assertValidationError('variants.1.price', fn () => $this->writer->update($product, [
            'name' => 'نباید ذخیره شود',
            'variants' => [
                ['sku' => 'A', 'price' => 2000, 'is_active' => true],
                ['sku' => 'B', 'price' => 0, 'is_active' => true],
            ],
        ]));

        $fresh = $product->fresh();
        $this->assertNotSame('نباید ذخیره شود', $fresh->name);
        $this->assertSame(1000, $fresh->variants()->where('sku', 'A')->value('price'));
        $this->assertDatabaseMissing('product_variants', ['sku' => 'B']);
    }

    public function test_archive_hides_the_product_but_keeps_its_rows(): void
    {
        $category = Category::factory()->tire()->create();
        $product = $this->writer->create($this->tirePayload($category));

        $archived = $this->writer->archive($product);

        $this->assertFalse($archived->is_active);
        $this->assertDatabaseHas('products', ['id' => $product->id]);
        $this->assertSame(2, ProductVariant::query()->where('product_id', $product->id)->count());
        $this->assertSame(0, Product::query()->visible()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function tirePayload(Category $category, array $overrides = []): array
    {
        return [
            'category_id' => $category->id,
            'name' => 'Kenda K270',
            'slug' => 'kenda-k270',
            'variants' => [
                [
                    'sku' => 'T-90',
                    'label' => '90/90-17',
                    'price' => 1_500_000,
                    'stock_quantity' => 5,
                    'is_active' => true,
                    'sort_order' => 0,
                    'tire' => [
                        'size' => '90/90-17',
                        'width' => 90,
                        'aspect_ratio' => 90,
                        'rim_diameter' => 17,
                        'tube_type' => 'tube',
                    ],
                ],
                [
                    'sku' => 'T-275',
                    'price' => 1_200_000,
                    'is_active' => true,
                    'sort_order' => 1,
                    'tire' => [
                        'size' => '2.75-17',
                        'width' => 2.75,
                        'aspect_ratio' => null,
                        'rim_diameter' => 17,
                        'tube_type' => 'tube',
                    ],
                ],
            ],
            ...$overrides,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function oilPayload(Category $category): array
    {
        return [
            'category_id' => $category->id,
            'name' => 'Motul 5100',
            'slug' => 'motul-5100',
            'oil' => [
                'engine_type' => '4T',
                'viscosity' => '10W-40',
                'api_grade' => 'SL',
                'jaso_grade' => 'MA2',
                'base_type' => 'semi-synthetic',
            ],
            'variants' => [
                ['sku' => 'O-1', 'price' => 950_000, 'is_active' => true, 'sort_order' => 0, 'volume_ml' => 1000],
                ['sku' => 'O-4', 'price' => 3_400_000, 'is_active' => true, 'sort_order' => 1, 'volume_ml' => 4000],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $variants
     * @return array<string, mixed>
     */
    private function partPayload(Category $category, array $variants): array
    {
        return [
            'category_id' => $category->id,
            'name' => 'قطعه',
            'slug' => 'part-1',
            'variants' => $variants,
        ];
    }

    private function assertValidationError(string $key, callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors(), 'Errors: '.json_encode($exception->errors(), JSON_UNESCAPED_UNICODE));

            return;
        }

        $this->fail("Expected a validation error for [{$key}].");
    }
}
