<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Stock\Pages\ListStock;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * One tire sold by production date at different prices, amounts typed with separators, and
 * oils without a volume or a type.
 */
class ProductionDateAndPricesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Repeater::fake();
        $this->actingAs(User::factory()->admin()->create());
    }

    public function test_one_size_is_sold_by_production_date_from_the_panel_to_the_order(): void
    {
        $category = Category::factory()->tire()->create(['slug' => 'tires']);
        $variant = fn (string $sku, string $price, ?string $date) => [
            'sku' => $sku, 'price' => $price, 'compare_at_price' => null, 'cost_price' => '۹۰۰٬۰۰۰', 'stock_quantity' => '4', 'is_active' => true,
            'tire' => ['width' => '90', 'aspect_ratio' => '90', 'rim_diameter' => '17', 'tube_type' => 'tubeless', 'production_date' => $date],
        ];

        Livewire::test(CreateProduct::class)
            ->fillForm(['category_id' => $category->id, 'name' => 'لاستیک', 'slug' => 'dated', 'variants' => [
                $variant('D-NEW', '1,900,000', ' ۱۴۰۴/۰۵ '), $variant('D-OLD', '۱٬۵۰۰٬۰۰۰', '۱۴۰۲/۰۱'), $variant('D-NONE', '1400000', ''),
            ]])
            ->call('create')->assertHasNoFormErrors();

        [$new, $old, $none] = ProductVariant::query()->with('tireSpec')->orderBy('id')->get();
        $this->assertSame([1_900_000, 1_500_000, 1_400_000], [$new->price, $old->price, $none->price]);
        $this->assertSame(900_000, $new->cost_price);
        $this->assertSame(['۱۴۰۴/۰۵', '۱۴۰۲/۰۱', null], [$new->tireSpec->production_date, $old->tireSpec->production_date, $none->tireSpec->production_date]);
        $this->assertSame('90/90-17', $none->fullLabel());

        $this->getJson('/api/v1/products/dated')->assertOk()
            ->assertJsonPath('data.variants.0.tire.production_date', '۱۴۰۴/۰۵')
            ->assertJsonPath('data.variants.0.tire.tube_type_label', 'تیوپلس')
            ->assertJsonMissingPath('data.variants.0.tire.position');

        Livewire::test(ListStock::class)->assertSee('90/90-17 — تولید ۱۴۰۲/۰۱');

        foreach (['+98 912 345 6789', '989123456789', '۰۰۹۸۹۱۲۳۴۵۶۷۸۹'] as $phone) {
            $this->actingAs(User::factory()->create())->postJson('/api/v1/orders', [
                'items' => [['variant_id' => $old->id, 'quantity' => 1]],
                'expected_total' => 1_500_000,
                'payment_method' => 'online',
                'shipping_method' => 'tipax',
                'recipient_name' => 'گیرندهٔ آزمایشی', 'recipient_phone' => $phone, 'province' => 'فارس', 'city' => 'شیراز',
                'postal_code' => '1234567890', 'address_line' => 'خیابان آزمایشی، پلاک ۱',
            ], ['Idempotency-Key' => (string) Str::uuid(), 'Origin' => config('app.url')])
                ->assertCreated()
                ->assertJsonPath('data.recipient.phone', '09123456789')
                ->assertJsonPath('data.items.0.variant_label', '90/90-17 — تولید ۱۴۰۲/۰۱')
                ->assertJsonPath('data.items.0.specs.tire.production_date', '۱۴۰۲/۰۱');
        }
        $this->assertSame(3, Order::query()->count());
    }

    public function test_saved_prices_open_with_separators_and_saving_untouched_changes_nothing(): void
    {
        $product = Product::factory()->tire()->create();
        $variant = $product->variants()->first();
        $variant->update(['price' => 1_850_000, 'compare_at_price' => 2_000_000, 'cost_price' => null]);
        $edit = fn () => Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);

        $edit()->assertSet('data.variants.0.price', '1,850,000')
            ->assertSet('data.variants.0.compare_at_price', '2,000,000')
            ->assertSeeHtml('baikuPriceWords(')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame([1_850_000, 2_000_000, null], [$variant->fresh()->price, $variant->fresh()->compare_at_price, $variant->fresh()->cost_price]);

        foreach (['', '12.5', '1.5e6', 'abc', '-1,000', '99,999,999,999'] as $bad) {
            $edit()->set('data.variants.0.price', $bad)->call('save')->assertHasFormErrors(['variants.0.price']);
        }
        $this->assertSame(1_850_000, $variant->fresh()->price);
    }

    public function test_an_oil_without_volume_or_type_is_saved_and_given_values_become_filters(): void
    {
        $category = Category::factory()->oil()->create(['slug' => 'oils']);
        $create = fn (string $slug, array $oil, ?string $volume) => Livewire::test(CreateProduct::class)
            ->fillForm(['category_id' => $category->id, 'name' => $slug, 'slug' => $slug, 'oil' => $oil,
                'variants' => [['sku' => $slug, 'price' => '450000', 'stock_quantity' => '2', 'is_active' => true, 'volume_ml' => $volume]]])
            ->call('create')->assertHasNoFormErrors();

        $create('plain-oil', [], null);
        $this->getJson('/api/v1/products/plain-oil')->assertOk()
            ->assertJsonPath('data.oil.engine_type', null)
            ->assertJsonPath('data.oil.base_type_label', null)
            ->assertJsonMissingPath('data.variants.0.oil');
        $this->get('/api/v1/products?q=plain-oil')->assertOk()->assertJsonPath('meta.total', 1);

        $create('full-oil', ['engine_type' => '4T', 'base_type' => 'synthetic', 'viscosity' => '10W-40'], '1000');
        $groups = collect($this->getJson('/api/v1/categories/oils/filters')->assertOk()->json('data.groups'))->keyBy('key');
        foreach (['engine_type' => '4T', 'base' => 'synthetic', 'viscosity' => '10W-40', 'volume' => '1L'] as $key => $value) {
            $this->assertSame([[$value, 1]], array_map(fn (array $v) => [$v['value'], $v['count']], $groups[$key]['values']), $key);
        }
        $this->getJson('/api/v1/products?category=oils&filter[volume]=1L')->assertOk()->assertJsonPath('meta.total', 1);

        Livewire::test(EditProduct::class, ['record' => Product::query()->where('slug', 'full-oil')->sole()->getRouteKey()])
            ->fillForm(['oil' => ['engine_type' => null]])->set('data.variants.0.volume_ml', null)
            ->call('save')->assertHasNoFormErrors();
        $this->getJson('/api/v1/products?category=oils&filter[volume]=1L')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
