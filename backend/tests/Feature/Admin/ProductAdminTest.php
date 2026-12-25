<?php

namespace Tests\Feature\Admin;

use App\Enums\CategoryKind;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductFormData;
use App\Http\Controllers\Site\PageController;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The product form (B-9): details, specs by kind, variants; saved only through ProductWriter.
 * Acceptance (B-7-5): a tire without size specs is not saved; products are archived, not deleted.
 */
class ProductAdminTest extends TestCase
{
    use RefreshDatabase;

    private Category $tires;

    private ?\Closure $undoRepeaterFake = null;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        ProductFormData::flushKinds();
        $this->undoRepeaterFake = Repeater::fake(); // item keys 0, 1, … instead of UUIDs
        $this->actingAs(User::factory()->staff()->create()); // staff manage products (B-7-5)
        $this->tires = Category::factory()->tire()->create(['name' => 'لاستیک']);
    }

    protected function tearDown(): void
    {
        ($this->undoRepeaterFake)();
        parent::tearDown();
    }

    public function test_staff_create_a_tire_with_two_sizes(): void
    {
        $brand = Brand::factory()->create();

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'category_id' => $this->tires->id,
                'brand_id' => $brand->id,
                'name' => 'لاستیک آزمایشی',
                'slug' => 'test-tire',
                'specs' => [['label' => 'کشور سازنده', 'value' => 'ایران']],
                'variants' => [
                    $this->tireVariant('T-90', 1_500_000, ['width' => '90', 'aspect_ratio' => '90', 'rim_diameter' => '17']),
                    $this->tireVariant('T-100', 1_900_000, ['width' => '100', 'aspect_ratio' => '80', 'rim_diameter' => '17', 'position' => 'rear', 'tube_type' => 'tubeless']),
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::query()->where('slug', 'test-tire')->firstOrFail();
        $variants = $product->variants()->with('tireSpec')->orderBy('sort_order')->get();

        $this->assertTrue($product->is_active);
        $this->assertSame([['label' => 'کشور سازنده', 'value' => 'ایران']], $product->specs);
        $this->assertSame(['T-90', 'T-100'], $variants->pluck('sku')->all());
        $this->assertSame([0, 1], $variants->pluck('sort_order')->all(), 'list order is display order');
        $this->assertSame(['90/90-17', '100/80-17'], $variants->pluck('tireSpec.size')->all(), 'size built from its parts');
        $this->assertSame(['90/90-17', '100/80-17'], $variants->pluck('label')->all(), 'empty label = size');
        $this->assertSame([1_500_000, 1_900_000], $variants->pluck('price')->all());
        $this->assertStringContainsString('100/80-17', $product->search_text, 'saved through ProductWriter');
    }

    public function test_an_inch_size_has_no_aspect_ratio(): void
    {
        $this->createTire([$this->tireVariant('T-INCH', 900_000, ['width' => '2.75', 'aspect_ratio' => null, 'rim_diameter' => '17'])])
            ->assertHasNoFormErrors();

        $this->assertSame('2.75-17', ProductVariant::query()->where('sku', 'T-INCH')->firstOrFail()->tireSpec->size);
    }

    public function test_a_tire_without_size_specs_is_not_saved(): void
    {
        $this->createTire([$this->tireVariant('T-1', 1_000_000, ['width' => null, 'rim_diameter' => null, 'position' => null, 'tube_type' => null])])
            ->assertHasFormErrors([
                'variants.0.tire.width' => 'required',
                'variants.0.tire.rim_diameter' => 'required',
                'variants.0.tire.position' => 'required',
                'variants.0.tire.tube_type' => 'required',
            ]);

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
    }

    public function test_tire_size_parts_must_make_a_real_size(): void
    {
        // ProductWriter's own check, shown under the width field of the right variant.
        $this->createTire([
            $this->tireVariant('T-OK', 1_000_000, ['width' => '90', 'aspect_ratio' => '90', 'rim_diameter' => '17']),
            $this->tireVariant('T-BAD', 1_000_000, ['width' => '90.5', 'aspect_ratio' => '90', 'rim_diameter' => '17']),
        ])->assertHasFormErrors(['variants.1.tire.width'])
            ->assertHasNoFormErrors(['variants.0.tire.width']);

        $this->createTire([$this->tireVariant('T-WIDE', 1_000_000, ['width' => '90', 'aspect_ratio' => null, 'rim_diameter' => '17'])])
            ->assertHasFormErrors(['variants.0.tire.width']);

        $this->createTire([$this->tireVariant('T-RIM', 1_000_000, ['width' => '90', 'aspect_ratio' => '90', 'rim_diameter' => '45'])])
            ->assertHasFormErrors(['variants.0.tire.rim_diameter']);

        $this->assertDatabaseCount('products', 0);
    }

    public function test_writer_errors_land_on_the_right_variant(): void
    {
        Product::factory()->tire()->create()->variants()->first()->update(['sku' => 'TAKEN']);

        $this->createTire([
            $this->tireVariant('FREE-1', 1_000_000),
            $this->tireVariant('TAKEN', 1_000_000),
        ], slug: 'second')
            ->assertHasFormErrors(['variants.1.sku'])
            ->assertHasNoFormErrors(['variants.0.sku']);

        $this->createTire([$this->tireVariant('X-1', 1_000_000, [], ['compare_at_price' => '900000'])], slug: 'third')
            ->assertHasFormErrors(['variants.0.compare_at_price']);

        $this->assertDatabaseMissing('products', ['slug' => 'second']);
    }

    public function test_writer_errors_find_their_field_with_real_repeater_keys(): void
    {
        // In the browser repeater items are keyed by UUID, not 0, 1, …: the writer's
        // "variants.1…" must land on the second item's UUID (this was caught in the browser check).
        ($this->undoRepeaterFake)();
        $this->undoRepeaterFake = fn () => null;

        $page = Livewire::test(CreateProduct::class)
            ->fillForm(['category_id' => $this->tires->id, 'name' => 'لاستیک', 'slug' => 'uuid-keys']);

        $variants = array_values($page->get('data.variants')); // the default item
        $first = [...$variants[0], ...$this->tireVariant('U-1', 1_000_000)];
        $second = [...$first, ...$this->tireVariant('U-2', 1_000_000, ['width' => '90.5'])];

        $page->set('data.variants', [(string) Str::uuid() => $first, (string) Str::uuid() => $second]);
        $keys = array_keys($page->get('data.variants'));
        $this->assertFalse(is_numeric($keys[1]));

        $page->call('create');

        $errors = $page->errors()->toArray();
        $this->assertSame(
            ['در سایز میلی‌متری (مثل 90/90-17) پهنا عدد صحیح است.'],
            $errors["data.variants.{$keys[1]}.tire.width"] ?? null,
            'one clear message, under the second item: '.json_encode($errors, JSON_UNESCAPED_UNICODE),
        );
        $this->assertArrayNotHasKey("data.variants.{$keys[0]}.tire.width", $errors);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_variant_rules(): void
    {
        $this->createTire([])->assertHasFormErrors(['variants']);

        $this->createTire([
            $this->tireVariant('DUP', 1_000_000),
            $this->tireVariant('DUP', 1_000_000),
        ])->assertHasFormErrors(['variants.0.sku', 'variants.1.sku']);

        $this->createTire([$this->tireVariant('bad sku', 1_000_000)])->assertHasFormErrors(['variants.0.sku' => 'regex']);
        $this->createTire([$this->tireVariant('NEG', -5)])->assertHasFormErrors(['variants.0.price' => 'min']);
        $this->createTire([$this->tireVariant('ZERO', 0)])->assertHasFormErrors(['variants.0.price']); // active needs a price

        $this->assertDatabaseCount('products', 0);
    }

    public function test_the_form_asks_only_for_the_specs_of_the_category_kind(): void
    {
        $oils = Category::factory()->oil()->create();
        $parts = Category::factory()->create(['kind' => CategoryKind::Part]);

        Livewire::test(CreateProduct::class)
            ->assertFormFieldIsHidden('variants')
            ->fillForm(['category_id' => $this->tires->id])
            ->assertFormFieldIsVisible('variants.0.tire.width')
            ->assertFormFieldIsHidden('variants.0.volume_ml')
            ->assertFormFieldIsHidden('oil.engine_type')
            ->fillForm(['category_id' => $oils->id])
            ->assertFormFieldIsVisible('oil.engine_type')
            ->assertFormFieldIsVisible('variants.0.volume_ml')
            ->assertFormFieldIsHidden('variants.0.tire.width')
            ->fillForm(['category_id' => $parts->id])
            ->assertFormFieldIsHidden('oil.engine_type')
            ->assertFormFieldIsHidden('variants.0.volume_ml')
            ->assertFormFieldIsHidden('variants.0.tire.width')
            ->assertFormFieldIsVisible('specs');
    }

    public function test_staff_create_an_oil_and_a_part(): void
    {
        $oils = Category::factory()->oil()->create();
        $parts = Category::factory()->create(['kind' => CategoryKind::Part]);

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'category_id' => $oils->id,
                'name' => 'روغن آزمایشی',
                'slug' => 'test-oil',
                'oil' => ['engine_type' => null, 'base_type' => null],
                'variants' => [['sku' => 'OIL-1', 'price' => '450000', 'is_active' => true, 'volume_ml' => null]],
            ])
            ->call('create')
            ->assertHasFormErrors(['oil.engine_type' => 'required', 'oil.base_type' => 'required', 'variants.0.volume_ml' => 'required'])
            ->fillForm([
                'oil' => ['engine_type' => '4T', 'base_type' => 'synthetic', 'viscosity' => '10W-40'],
                'variants' => [['sku' => 'OIL-1', 'price' => '450000', 'is_active' => true, 'volume_ml' => '1000']],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $oil = Product::query()->where('slug', 'test-oil')->firstOrFail();
        $this->assertSame('10W-40', $oil->oilSpec->viscosity);
        $this->assertSame(1000, $oil->variants()->first()->oilVariantSpec->volume_ml);

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'category_id' => $parts->id,
                'name' => 'لنت آزمایشی',
                'slug' => 'test-part',
                'variants' => [['sku' => 'PART-1', 'price' => '120000', 'stock_quantity' => '4', 'is_active' => true]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $part = Product::query()->where('slug', 'test-part')->firstOrFail();
        $this->assertSame(4, $part->variants()->first()->stock_quantity);
        $this->assertNull($part->variants()->first()->tireSpec);
    }

    public function test_edit_loads_the_product_and_saves_changes_through_the_writer(): void
    {
        $product = $this->savedTire();
        $first = $product->variants()->orderBy('sort_order')->first();

        $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertFormSet([
                'name' => 'لاستیک ذخیره‌شده',
                'variants.0.sku' => 'S-90',
                'variants.0.tire.width' => '90',
                'variants.0.tire.aspect_ratio' => 90,
                'variants.1.tire.width' => '2.75',
            ])
            ->assertFormFieldIsDisabled('variants.0.sku');

        $variants = $page->get('data.variants');
        $variants[0]['price'] = '1700000';
        $variants[1]['is_active'] = false; // archive one size
        $variants[] = $this->tireVariant('S-110', 2_100_000, ['width' => '110', 'aspect_ratio' => '70', 'rim_diameter' => '17']);

        $page->fillForm(['name' => 'نام تازه', 'variants' => $variants])
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertSame('نام تازه', $product->name);
        $this->assertSame(1_700_000, $first->fresh()->price);
        $this->assertFalse(ProductVariant::query()->where('sku', 'S-275')->value('is_active'));
        $this->assertSame('110/70-17', ProductVariant::query()->where('sku', 'S-110')->firstOrFail()->tireSpec->size);
        $this->assertSame(3, $product->variants()->count());
        $this->assertStringContainsString('نام تازه', $product->search_text);
    }

    public function test_the_product_form_never_overwrites_a_saved_variants_stock(): void
    {
        $product = $this->savedTire();
        $variant = ProductVariant::query()->where('sku', 'S-90')->firstOrFail();
        $this->assertSame(3, $variant->stock_quantity);

        $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertFormFieldIsDisabled('variants.0.stock_quantity');

        // an order takes a unit while the form is open
        ProductVariant::query()->whereKey($variant->id)->decrement('stock_quantity');

        // even a tampered request that sends a stock value is ignored for a saved variant
        $variants = $page->get('data.variants');
        $variants[0]['stock_quantity'] = '50';
        $variants[0]['price'] = '1600000';
        $page->set('data.variants', $variants)->call('save')->assertHasNoFormErrors();

        $variant->refresh();
        $this->assertSame(2, $variant->stock_quantity, 'the sale stands; stock changes only on the stock page');
        $this->assertSame(1_600_000, $variant->price);
    }

    public function test_a_saved_variant_keeps_its_sku_and_is_never_deleted(): void
    {
        $product = $this->savedTire();
        $other = Product::factory()->tire()->create();
        $othersVariant = $other->variants()->first();

        $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
        $variants = $page->get('data.variants');

        // A tampered request: a new SKU on a saved variant and one saved variant dropped.
        $variants[0]['sku'] = 'CHANGED';
        unset($variants[1]);

        $page->set('data.variants', $variants)->call('save')->assertHasNoFormErrors();

        $this->assertSame(['S-275', 'S-90'], $product->variants()->orderBy('sku')->pluck('sku')->all(), 'SKU kept, dropped variant kept');
        $this->assertTrue(ProductVariant::query()->where('sku', 'S-275')->value('is_active'), 'a dropped variant is left as it was');
        $this->assertDatabaseMissing('product_variants', ['sku' => 'CHANGED']);

        // An id from another product is not taken over: the item counts as new, needs its own
        // SKU (the field is locked for it), and the save is refused.
        $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
        $variants = $page->get('data.variants');
        $variants[] = [...$this->tireVariant('NEW-1', 1_000_000), 'id' => $othersVariant->id];

        $page->set('data.variants', $variants)->call('save')->assertHasFormErrors(['variants.2.sku']);

        $this->assertSame($other->id, $othersVariant->fresh()->product_id, 'other product untouched');
        $this->assertSame(2, $product->variants()->count());
        $this->assertDatabaseMissing('product_variants', ['sku' => 'NEW-1']);
    }

    public function test_a_product_moves_only_to_a_category_of_the_same_kind(): void
    {
        $product = $this->savedTire();
        $sport = Category::factory()->tire()->create(['name' => 'اسپرت']);
        $oils = Category::factory()->oil()->create(['name' => 'روغن‌ها']);

        $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
        $options = $page->instance()->form->getComponent('category_id')->getOptions();

        $this->assertArrayHasKey($sport->id, $options);
        $this->assertArrayNotHasKey($oils->id, $options);

        $page->fillForm(['category_id' => $oils->id])->call('save')->assertHasFormErrors(['category_id']);
        $this->assertSame($this->tires->id, $product->fresh()->category_id);

        $page->fillForm(['category_id' => $sport->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame($sport->id, $product->fresh()->category_id);
    }

    public function test_products_are_archived_not_deleted(): void
    {
        $product = $this->savedTire();

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertActionDoesNotExist('delete')
            ->assertActionVisible('archive');

        Livewire::test(ListProducts::class)
            ->assertCanSeeTableRecords([$product])
            ->callTableAction('archive', $product)
            ->assertHasNoTableActionErrors();

        $product->refresh();
        $this->assertFalse($product->is_active);
        $this->assertSame(2, $product->variants()->count(), 'rows kept for order history');
        $this->assertFalse(Product::query()->visible()->whereKey($product->id)->exists(), 'gone from the store');

        Livewire::test(ListProducts::class)->assertTableActionHidden('archive', $product);

        $staff = auth()->user();
        $admin = User::factory()->admin()->create();
        foreach ([$staff, $admin] as $user) {
            $this->assertFalse($user->can('delete', $product));
            $this->assertFalse($user->can('forceDelete', $product));
            $this->assertFalse($user->can('deleteAny', Product::class));
        }

        // Back in the store by turning "نمایش در فروشگاه" on again.
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['is_active' => true])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($product->fresh()->is_active);
    }

    public function test_the_list_shows_kind_filter_prices_and_archived_state(): void
    {
        $tire = $this->savedTire();
        $oil = Product::factory()->oil()->create(['name' => 'روغن فهرست']);
        $archived = Product::factory()->tire()->inactive()->create();

        Livewire::test(ListProducts::class)
            ->assertCanSeeTableRecords([$tire, $oil, $archived])
            ->assertTableColumnStateSet('variants_count', 2, $tire)
            ->filterTable('kind', 'oil')
            ->assertCanSeeTableRecords([$oil])
            ->assertCanNotSeeTableRecords([$tire])
            ->resetTableFilters()
            ->filterTable('is_active', false)
            ->assertCanSeeTableRecords([$archived])
            ->assertCanNotSeeTableRecords([$tire, $oil]);
    }

    public function test_the_form_accepts_only_slugs_the_product_page_can_open(): void
    {
        app()->setLocale('fa'); // what UsePanelLocale does on every panel request
        $page = '/^'.PageController::SLUG_PATTERN.'$/';
        foreach (['لاستیک-جلو', 'pirelli-۹۰', 'café', 'با فاصله', 'a/b'] as $slug) {
            $this->assertDoesNotMatchRegularExpression($page, $slug);
            $errors = $this->createTire([$this->tireVariant('SLUG-1', 1_000_000)], slug: $slug)->assertHasFormErrors(['slug'])->errors();
            $this->assertSame(['نامک (slug) فقط می‌تواند حروف انگلیسی، عدد، خط تیره و زیرخط داشته باشد.'], $errors->get('data.slug'));
        }
        $this->assertDatabaseMissing('product_variants', ['sku' => 'SLUG-1']);

        foreach (['pirelli-diablo-90-90-17', 'Tire_2'] as $i => $slug) {
            $this->assertMatchesRegularExpression($page, $slug);
            $this->createTire([$this->tireVariant("SLUG-OK-{$i}", 1_000_000)], slug: $slug)->assertHasNoFormErrors();
        }
    }

    /* ---------- helpers ---------- */

    /**
     * @param  array<int, array<string, mixed>>  $variants
     */
    private function createTire(array $variants, string $slug = 'tire'): Testable
    {
        return Livewire::test(CreateProduct::class)
            ->fillForm([
                'category_id' => $this->tires->id,
                'name' => 'لاستیک',
                'slug' => $slug,
                'variants' => $variants,
            ])
            ->call('create');
    }

    /**
     * @param  array<string, mixed>  $tire
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function tireVariant(string $sku, int $price, array $tire = [], array $extra = []): array
    {
        return [
            'sku' => $sku,
            'label' => null,
            'price' => (string) $price,
            'compare_at_price' => null,
            'stock_quantity' => '3',
            'is_active' => true,
            'tire' => [
                'width' => '90',
                'aspect_ratio' => '90',
                'rim_diameter' => '17',
                'position' => 'front',
                'tube_type' => 'tube',
                ...$tire,
            ],
            ...$extra,
        ];
    }

    private function savedTire(): Product
    {
        $this->createTire([
            $this->tireVariant('S-90', 1_500_000),
            $this->tireVariant('S-275', 900_000, ['width' => '2.75', 'aspect_ratio' => null, 'rim_diameter' => '17']),
        ], slug: 'saved-tire');

        $product = Product::query()->where('slug', 'saved-tire')->firstOrFail();
        $product->update(['name' => 'لاستیک ذخیره‌شده']);

        return $product;
    }
}
