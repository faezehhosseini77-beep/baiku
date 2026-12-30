<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ShippingMethod;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Widgets\Reports\SalesStats;
use App\Filament\Widgets\Reports\TopProducts;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\OrderPlacer;
use App\Services\Orders\OrderStatusChanger;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\SalesReport;
use App\Support\Profit;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Purchase costs and profit: admin only, saved with each order line, and an unknown cost is
 * never counted as profit.
 */
class CostAndProfitTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $tire;

    private ProductVariant $oil;

    private Closure $undoRepeaterFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->undoRepeaterFake = Repeater::fake(); // item keys 0, 1, 2 instead of UUIDs
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->tire = $this->variant(Product::factory()->tire()->create(['name' => 'لاستیک الف']), 1_000_000, 777_123);
        $this->oil = $this->variant(Product::factory()->oil()->create(['name' => 'روغن ب']), 300_000, null);
    }

    protected function tearDown(): void
    {
        ($this->undoRepeaterFake)();
        parent::tearDown();
    }

    private function variant(Product $product, int $price, ?int $cost): ProductVariant
    {
        $variant = $product->variants()->firstOrFail();
        $variant->update(['price' => $price, 'cost_price' => $cost, 'stock_quantity' => 50]);

        return $variant;
    }

    /** @param  list<array{0: ProductVariant, 1: int}>  $lines */
    private function order(array $lines, int $shipping = 0, bool $paid = true): Order
    {
        return Order::factory()->withLines($lines, $shipping)->when($paid, fn ($factory) => $factory->paid())->create();
    }

    private function asAdmin(): void
    {
        $this->actingAs(User::factory()->admin()->create());
    }

    private function asStaff(): void
    {
        $this->actingAs(User::factory()->staff()->create());
    }

    /* ---------- the product form ---------- */

    public function test_an_admin_sets_changes_and_clears_the_cost(): void
    {
        $this->asAdmin();
        $edit = fn (?string $cost) => Livewire::test(EditProduct::class, ['record' => $this->tire->product->getRouteKey()])
            ->set('data.variants.0.cost_price', $cost)->call('save');

        $edit('800000')->assertHasNoFormErrors();
        $this->assertSame(800_000, $this->tire->fresh()->cost_price);
        $edit('0')->assertHasFormErrors(['variants.0.cost_price']);
        $edit('-5')->assertHasFormErrors(['variants.0.cost_price']);
        $edit('')->assertHasNoFormErrors();
        $this->assertNull($this->tire->fresh()->cost_price, 'empty is unknown, not zero');
    }

    public function test_staff_never_see_the_cost_and_saving_keeps_it(): void
    {
        $this->asStaff();
        $page = Livewire::test(EditProduct::class, ['record' => $this->tire->product->getRouteKey()])
            ->assertDontSee('قیمت خرید')
            ->assertDontSee('777123'); // the html holds the Livewire state too
        $this->assertNull($page->get('data.variants.0.cost_price'), 'the browser gets no value');

        // even a request made by hand cannot set it
        $page->set('data.variants.0.cost_price', '5')->set('data.variants.0.price', '1100000')->call('save')->assertHasNoFormErrors();
        $this->assertSame([1_100_000, 777_123], [$this->tire->fresh()->price, $this->tire->fresh()->cost_price]);

        // the whole amount in every form: a short '777' also turns up by chance in Livewire's checksums
        $products = $this->get('/admin/products')->assertOk();
        foreach (['777123', '777,123', '777٬123', '۷۷۷٬۱۲۳', '۷۷۷,۱۲۳', '۷۷۷۱۲۳'] as $cost) {
            $products->assertDontSee($cost);
        }
        $this->get('/admin/stock')->assertOk()->assertDontSee('777123');
    }

    public function test_a_product_made_by_staff_has_an_unknown_cost_and_by_an_admin_the_typed_one(): void
    {
        $create = fn (string $slug) => Livewire::test(CreateProduct::class)->fillForm([
            'category_id' => Category::factory()->tire()->create()->id,
            'name' => 'لاستیک', 'slug' => $slug,
            'variants' => [[
                'sku' => $slug, 'price' => '1000', 'cost_price' => '600', 'stock_quantity' => '1', 'is_active' => true,
                'tire' => ['width' => '90', 'aspect_ratio' => '90', 'rim_diameter' => '17', 'tube_type' => 'tube'],
            ]],
        ])->call('create')->assertHasNoFormErrors();

        $this->asStaff();
        $create('by-staff');
        $this->asAdmin();
        $create('by-admin');

        $cost = fn (string $sku) => ProductVariant::query()->where('sku', $sku)->sole()->cost_price;
        $this->assertNull($cost('by-staff'));
        $this->assertSame(600, $cost('by-admin'));
    }

    public function test_the_database_refuses_a_cost_of_zero(): void
    {
        $this->expectException(QueryException::class);
        $this->tire->update(['cost_price' => 0]);
    }

    /* ---------- the snapshot, and what customers see ---------- */

    public function test_an_order_keeps_the_cost_of_its_moment_and_customers_never_see_it(): void
    {
        $customer = User::factory()->create();
        $order = app(OrderPlacer::class)->place($customer, 'key-1', [
            ['variant_id' => $this->tire->id, 'quantity' => 2],
            ['variant_id' => $this->oil->id, 'quantity' => 1],
        ], 2_300_000, [
            'recipient_name' => 'سارا', 'recipient_phone' => '09123456789', 'province' => 'تهران', 'city' => 'تهران',
            'postal_code' => '1234567890', 'address_line' => 'خیابان آزادی', 'customer_note' => null,
        ], PaymentMethod::Online, ShippingMethod::Tipax)->order;

        $this->tire->update(['cost_price' => 900_000]);
        $this->oil->update(['cost_price' => 100_000]);
        $this->assertSame([777_123, null], $order->items()->pluck('unit_cost')->all());

        $order = $order->fresh()->load('items.variant');
        $this->assertStringNotContainsString('cost', $order->toJson());

        $slug = $this->tire->product->slug;
        $json = $this->getJson("/api/v1/products/{$slug}")->assertOk()->getContent();
        $json .= $this->actingAs($customer, 'sanctum')->getJson("/api/v1/orders/{$order->order_number}")->assertOk()->getContent();
        $json .= $this->postJson('/api/v1/cart/quote', ['items' => [['variant_id' => $this->tire->id, 'quantity' => 1]]])->assertOk()->getContent();
        foreach (['cost_price', 'unit_cost', '777123', '900000'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    /* ---------- profit ---------- */

    public function test_the_margin_is_a_share_of_the_sale(): void
    {
        $text = fn (int $sales, ?int $cost) => [(new Profit($sales, $cost))->amount(), (new Profit($sales, $cost))->margin(), (new Profit($sales, $cost))->marginText()];

        $this->assertSame([250, 25.0, '۲۵٪'], $text(1000, 750));
        $this->assertSame([1, 33.3, '۳۳٫۳٪'], $text(3, 2));
        $this->assertSame(-500, $text(1000, 1500)[0]);
        $this->assertSame(-50.0, $text(1000, 1500)[1]);
        $this->assertSame([null, null, 'نامشخص'], $text(1000, null));
        $this->assertSame([0, null, 'نامشخص'], $text(0, 0));
    }

    public function test_an_order_shows_its_profit_to_an_admin_only(): void
    {
        $this->tire->update(['cost_price' => 750_000]);
        $order = $this->order([[$this->tire, 2]], shipping: 85_000);
        $this->tire->update(['cost_price' => 990_000]);

        $this->asAdmin();
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('سود این سفارش')
            ->assertDontSee('Line profit') // the labels of the phone layout are Persian too
            ->assertSee('۱٬۵۰۰٬۰۰۰ تومان') // cost
            ->assertSee('۵۰۰٬۰۰۰ تومان')   // profit without the shipping
            ->assertSee('۲۵٪')
            ->assertDontSee('هنگام ثبت سفارش وارد نشده بود')
            ->assertDontSee('فروش قطعی نیست');
        $this->get(route('filament.admin.orders.print', $order))->assertOk()->assertDontSee('قیمت خرید');
    }

    public function test_staff_see_an_order_without_cost_or_profit(): void
    {
        $order = $this->order([[$this->tire, 2]]);

        $this->asStaff();
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertOk()->assertSee('مبلغ‌ها')
            ->assertDontSee('سود')->assertDontSee('قیمت خرید')->assertDontSee('۷۷۷٬۱۲۳')->assertDontSee('777123');
    }

    public function test_one_line_without_a_cost_makes_the_order_s_profit_unknown(): void
    {
        $order = $this->order([[$this->tire, 1], [$this->oil, 1]], paid: false);
        $this->assertNull($order->profit()->amount());
        $this->assertSame(222_877, $order->items[0]->profit()->amount());

        $this->asAdmin();
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('نامشخص')->assertSee('۲۲۲٬۸۷۷ تومان')
            ->assertSee('قیمت خرید ۱ قلم هنگام ثبت سفارش وارد نشده بود')
            ->assertSee('فروش قطعی نیست');
    }

    private function orders(): void
    {
        $this->tire->update(['cost_price' => 750_000]);
        $this->order([[$this->tire, 2]], shipping: 85_000);      // 2,000,000 − 1,500,000
        $this->tire->update(['cost_price' => 1_100_000]);
        $this->order([[$this->tire, 1]]);                        // sold under its cost: −100,000
        $this->order([[$this->tire, 1], [$this->oil, 2]]);       // the oil's cost is unknown
        $this->order([[$this->tire, 5]], paid: false);           // not a sale
        app(OrderStatusChanger::class)->change($this->order([[$this->tire, 7]]), OrderStatus::Cancelled);
    }

    public function test_the_report_counts_only_sales_with_known_costs(): void
    {
        $this->orders();
        $report = (new SalesReport(ReportFilters::fromArray([])))->profit();

        $this->assertSame([3_000_000, 2_600_000, 400_000, 13.3], [$report['profit']->sales, $report['profit']->cost, $report['profit']->amount(), $report['profit']->margin()]);
        $this->assertSame([2, 1], [$report['orders'], $report['unknown']]);

        $this->asAdmin();
        Livewire::test(SalesStats::class)
            ->assertSee('۴۰۰٬۰۰۰ تومان')->assertSee('۱۳٫۳٪')
            ->assertSee('فقط برای ۲ سفارش با قیمت خرید؛ ۱ سفارش بدون قیمت خرید حساب نشده.');
        Livewire::test(SalesStats::class, ['pageFilters' => ['until' => '2020-01-01']])
            ->assertSee('نامشخص')->assertSee('سفارش پرداخت‌شده‌ای در این بازه نیست.');
        Livewire::test(TopProducts::class)
            ->assertSee('جمع خرید')->assertSee('۳۰۰٬۰۰۰ تومان');
    }

    public function test_old_orders_never_look_like_pure_profit(): void
    {
        $this->order([[$this->tire, 1]]);
        OrderItem::query()->update(['unit_cost' => null]); // as after the migration
        $report = (new SalesReport(ReportFilters::fromArray([])))->profit();

        $this->assertNull($report['profit']->amount());
        $this->assertSame([0, 1], [$report['orders'], $report['unknown']]);
        $this->asAdmin();
        Livewire::test(SalesStats::class)->assertSee('قیمت خرید هیچ سفارشی در این بازه ثبت نشده است.');
    }

    public function test_the_csv_files_have_cost_sale_profit_and_margin(): void
    {
        $this->orders();
        $this->asAdmin();
        $rows = fn (string $report) => array_map(
            fn (string $line) => str_getcsv($line, escape: ''),
            explode("\r\n", rtrim(substr($this->get("/admin/reports/export/{$report}")->assertOk()->streamedContent(), 3))),
        );

        $orders = array_map(fn (array $row) => array_slice($row, 14), $rows('orders'));
        $this->assertSame([
            ['جمع خرید (تومان)', 'جمع فروش کالاها (تومان)', 'سود (تومان)', 'درصد سود', 'توضیح سود'],
            ['7700000', '7000000', '', '', 'فروش قطعی نیست'],
            ['5500000', '5000000', '', '', 'فروش قطعی نیست'],
            ['', '1600000', '', '', 'قیمت خرید نامشخص'],
            ['1100000', '1000000', '-100000', '-10', ''],
            ['1500000', '2000000', '500000', '25', ''],
        ], $orders);

        $this->assertSame([
            ['لاستیک الف', '4', '4000000', '4', '4000000', '3700000', '300000', '7.5'],
            ['روغن ب', '2', '600000', '0', '0', '', '', ''],
        ], array_map(fn (array $row) => array_slice($row, 1), array_slice($rows('products'), 1)));
    }
}
