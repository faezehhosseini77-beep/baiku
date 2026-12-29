<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Enums\ShippingMethod;
use App\Filament\Pages\Reports;
use App\Filament\Widgets\Reports\LowStock;
use App\Filament\Widgets\Reports\SalesStats;
use App\Filament\Widgets\Reports\SalesTrend;
use App\Filament\Widgets\Reports\ShippingBreakdown;
use App\Filament\Widgets\Reports\TopProducts;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\OrderStatusChanger;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\SalesReport;
use App\Support\Formatting\PersianDate;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reports page: Persian date filters, numbers that count only paid orders, and the CSV files.
 */
class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private const WIDGETS = [SalesStats::class, SalesTrend::class, TopProducts::class, LowStock::class, ShippingBreakdown::class];

    private ProductVariant $tire;

    private ProductVariant $oil;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        // ۱۴۰۵/۱۰/۰۸، ظهر
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 12, 0, 0, 'Asia/Tehran'));

        $this->tire = $this->variant(Product::factory()->tire()->create(['name' => 'لاستیک الف']), 1_000_000);
        $this->oil = $this->variant(Product::factory()->oil()->create(['name' => 'روغن ب']), 300_000);
    }

    private function variant(Product $product, int $price): ProductVariant
    {
        $variant = $product->variants()->firstOrFail();
        $variant->update(['price' => $price, 'stock_quantity' => 50]);

        return $variant;
    }

    /** @param  list<array{0: ProductVariant, 1: int}>  $lines */
    private function order(string $placedAt, array $lines, ShippingMethod $method = ShippingMethod::Post, int $shipping = 0, bool $paid = true, array $attributes = [], OrderStatus ...$path): Order
    {
        $order = Order::factory()->withLines($lines, $shipping)->shippedBy($method)
            ->when($paid, fn ($factory) => $factory->paid())
            ->create(['placed_at' => Carbon::parse($placedAt, 'Asia/Tehran'), ...$attributes]);

        foreach ($path as $status) {
            $order = app(OrderStatusChanger::class)->change($order, $status);
        }

        return $order;
    }

    /** Six orders: four paid, one unpaid and cancelled, one cancelled after payment. */
    private function orders(): void
    {
        $shiraz = ['province' => 'فارس', 'city' => 'شیراز'];
        $this->order('2026-12-29 09:00', [[$this->tire, 1], [$this->oil, 2]], ShippingMethod::Post, 340_000);
        $this->order('2026-12-29 10:00', [[$this->oil, 3]], ShippingMethod::Pickup, 0, true, [], OrderStatus::Processing);
        $this->order('2026-12-20 23:59:59', [[$this->tire, 2]], ShippingMethod::Tipax, 0, true, $shiraz, OrderStatus::Processing, OrderStatus::Shipped);
        $this->order('2026-10-01 00:00', [[$this->tire, 1]], ShippingMethod::Post, 390_000, true, $shiraz, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered);
        $this->order('2026-12-28 10:00', [[$this->tire, 5]], ShippingMethod::Courier, 0, false, [], OrderStatus::Cancelled);
        $this->order('2026-12-28 11:00', [[$this->tire, 4]], ShippingMethod::Courier, 0, true, [], OrderStatus::Cancelled);
    }

    private function report(array $filters = []): SalesReport
    {
        return new SalesReport(ReportFilters::fromArray($filters));
    }

    public function test_sales_count_only_paid_orders_that_were_not_cancelled(): void
    {
        $this->orders();

        // 1,940,000 + 900,000 + 2,000,000 + 1,390,000
        $this->assertSame([
            'sales' => 6_230_000, 'shipping' => 730_000, 'paid' => 4, 'orders' => 6,
            'cancelled' => 2, 'refund_due' => 1, 'average' => 1_557_500, 'items' => 9,
        ], $this->report()->summary());
    }

    public function test_no_orders_is_zero_not_an_error(): void
    {
        $this->assertSame(0, array_sum($this->report()->summary()));
        $this->assertSame([], $this->report()->trend()['labels']);
        $this->assertSame([], $this->report()->topProducts());
        $this->assertSame([], $this->report()->shipping());
    }

    public function test_the_filters_cover_whole_days_status_and_shipping(): void
    {
        $this->orders();
        $count = fn (array $filters) => ReportFilters::fromArray($filters)->orders()->count();

        $this->assertSame(1, $count(['from' => '2026-12-20', 'until' => '2026-12-20']), 'the last second of the day');
        $this->assertSame(1, $count(['until' => '2026-10-01']), 'the first second of the day');
        $this->assertSame(0, $count(['from' => '2026-12-21', 'until' => '2026-12-27']));
        $this->assertSame(1, $count(['from' => '2026-12-27', 'until' => '2026-12-20']), 'swapped dates');

        $this->assertSame(4, $count(['status' => 'paid']));
        $this->assertSame(1, $count(['status' => 'processing']));
        $this->assertSame(1, $count(['status' => 'shipped']));
        $this->assertSame(1, $count(['status' => 'delivered']));
        $this->assertSame(2, $count(['status' => 'cancelled']));

        $this->assertSame(2, $count(['shipping' => 'post']));
        $this->assertSame(1, $count(['shipping' => 'post', 'status' => 'delivered']));
        $this->assertSame(6, $count(['shipping' => 'x', 'status' => ['paid'], 'from' => '2026-13-45', 'until' => 'x']), 'unknown values are ignored');
    }

    public function test_the_trend_is_by_persian_day_or_month_with_zeros_between(): void
    {
        $this->orders();

        $days = $this->report(['from' => '2026-12-19', 'until' => '2026-12-29'])->trend();
        $this->assertSame('day', $days['unit']);
        $this->assertCount(11, $days['labels']);
        $this->assertSame(['۱۴۰۵/۰۹/۲۸', '۱۴۰۵/۱۰/۰۸'], [$days['labels'][0], $days['labels'][10]]);
        $this->assertSame([0, 2_000_000, 0, 0, 0, 0, 0, 0, 0, 0, 2_840_000], $days['sales']);

        // مهر (1 October is the 9th), آبان, آذر and دی
        $months = $this->report(['from' => '2026-09-23'])->trend();
        $this->assertSame('month', $months['unit']);
        $this->assertSame(['مهر ۱۴۰۵', 'آبان ۱۴۰۵', 'آذر ۱۴۰۵', 'دی ۱۴۰۵'], $months['labels']);
        $this->assertSame([1_390_000, 0, 2_000_000, 2_840_000], $months['sales']);
        $this->assertSame([1, 0, 1, 2], $months['orders']);

        $this->assertSame('day', $this->report()->trend('day')['unit']);
    }

    public function test_a_range_of_centuries_is_cut_to_the_days_with_sales(): void
    {
        $this->orders();

        $this->assertCount(90, $this->report(['from' => '1900-01-01', 'until' => '2100-01-01'])->trend('day')['labels']);
    }

    public function test_top_products_join_the_variants_and_leave_out_cancelled_orders(): void
    {
        $second = ProductVariant::factory()->for($this->oil->product)->create(['price' => 500_000, 'stock_quantity' => 9]);
        $this->orders();
        $this->order('2026-12-29 11:00', [[$second, 1]]);

        $products = array_map(fn (array $row) => array_diff_key($row, ['costed' => 0, 'profit' => 0]), $this->report()->topProducts());
        $this->assertSame([
            ['id' => $this->oil->product_id, 'name' => 'روغن ب', 'quantity' => 6, 'total' => 2_000_000],
            ['id' => $this->tire->product_id, 'name' => 'لاستیک الف', 'quantity' => 4, 'total' => 4_000_000],
        ], $products);
        $this->assertCount(1, $this->report()->topProducts(1));
    }

    public function test_shipping_is_grouped_by_tehran_and_other_cities(): void
    {
        $this->orders();
        $this->order('2026-12-29 11:00', [[$this->oil, 1]], ShippingMethod::Post, 0, true, ['province' => 'تهران', 'city' => 'شهریار']);
        Order::factory()->withLines([[$this->oil, 1]])->create(['city' => 'شهر تهران']); // before shipping methods, unpaid

        $rows = array_map(fn (array $row) => [$row['method'], $row['orders'], $row['paid'], $row['sales']], $this->report()->shipping());
        $this->assertSame([
            ['پیک فوری (پس‌کرایه)', 2, 0, 0],
            ['پست پیشتاز', 1, 1, 1_940_000],
            ['تحویل حضوری', 1, 1, 900_000],
            ['ثبت نشده (سفارش قدیمی)', 1, 0, 0],
            ['جمع شهر تهران', 5, 2, 2_840_000],
            ['پست پیشتاز', 2, 2, 1_690_000],
            ['تیپاکس (پس‌کرایه)', 1, 1, 2_000_000],
            ['جمع شهرهای دیگر', 3, 3, 3_690_000],
        ], $rows);
    }

    public function test_low_stock_lists_only_variants_on_sale(): void
    {
        $this->tire->update(['stock_quantity' => 0]);
        $this->oil->update(['stock_quantity' => 3]);
        $hidden = $this->variant(Product::factory()->tire()->create(['is_active' => false]), 1);
        $hidden->update(['stock_quantity' => 0]);
        $enough = $this->variant(Product::factory()->tire()->create(), 1);
        $enough->update(['stock_quantity' => 4]);

        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(LowStock::class)
            ->assertCanSeeTableRecords([$this->tire, $this->oil], inOrder: true)
            ->assertCanNotSeeTableRecords([$hidden, $enough]);
    }

    public function test_the_page_starts_with_thirty_days_and_the_quick_ranges_fill_the_dates(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Reports::class)
            ->assertSet('filters', ['from' => '2026-11-30', 'until' => '2026-12-29'])
            ->set('data.preset', 'today')
            ->assertSet('data.from', '۱۴۰۵/۱۰/۰۸')
            ->assertSet('filters', ['from' => '2026-12-29', 'until' => '2026-12-29'])
            ->set('data.preset', 'week')
            ->assertSet('filters', ['from' => '2026-12-23', 'until' => '2026-12-29'])
            ->set('data.preset', 'all')
            ->assertSet('filters', [])
            ->set('data.status', 'cancelled')
            ->set('data.shipping', 'tipax')
            ->assertSet('filters', ['status' => 'cancelled', 'shipping' => 'tipax']);
    }

    public function test_a_typed_persian_date_is_applied_and_a_wrong_one_changes_nothing(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Reports::class)
            ->set('data.preset', 'all')
            ->set('data.from', '1405/9/1')
            ->assertHasNoErrors()
            ->assertSet('data.preset', null)
            ->assertSet('filters', ['from' => '2026-11-22'])
            ->set('data.until', '۱۴۰۵/۱۳/۰۱')
            ->assertHasErrors('data.until')
            ->assertSet('filters', ['from' => '2026-11-22'])
            ->set('data.until', '۱۴۰۵/۰۸/۰۱')
            ->assertHasErrors('data.until')
            ->assertSet('filters', ['from' => '2026-11-22'])
            ->set('data.until', '۱۴۰۵/۰۹/۰۲')
            ->assertHasNoErrors()
            ->assertSet('filters', ['from' => '2026-11-22', 'until' => '2026-11-23']);
    }

    /** @return array<string, array{string, ?string}> */
    public static function dates(): array
    {
        return [
            'persian digits' => ['۱۴۰۵/۱۰/۰۸', '2026-12-29'],
            'arabic digits and dashes' => ['١٤٠٥-١٠-٠٨', '2026-12-29'],
            'one digit' => [' 1405/1/1 ', '2026-03-21'],
            'leap day' => ['1403/12/30', '2025-03-20'],
            'no leap day' => ['1404/12/30', null],
            '31 of a 30-day month' => ['1405/07/31', null],
            'month 13' => ['1405/13/01', null],
            'zero' => ['1405/00/10', null],
            'gregorian' => ['2026/12/29', null],
            'text' => ['دیروز', null],
        ];
    }

    #[DataProvider('dates')]
    public function test_persian_dates_are_read_strictly(string $typed, ?string $day): void
    {
        $this->assertSame($day, PersianDate::parse($typed)?->format('Y-m-d'));
    }

    public function test_the_widgets_show_the_filtered_numbers(): void
    {
        $this->orders();
        $this->actingAs(User::factory()->admin()->create());
        $today = ['pageFilters' => ['from' => '2026-12-29', 'until' => '2026-12-29']];

        Livewire::test(SalesStats::class, $today)->assertSee('۲٬۸۴۰٬۰۰۰ تومان')->assertSee('۱٬۴۲۰٬۰۰۰ تومان');
        Livewire::test(TopProducts::class, $today)->assertSeeInOrder(['روغن ب', '۵', 'لاستیک الف', '۱']);
        Livewire::test(ShippingBreakdown::class, $today)->assertSee('جمع شهر تهران')->assertDontSee('جمع شهرهای دیگر');
        Livewire::test(SalesTrend::class, $today)->assertOk()->set('filter', 'month')->assertOk();
        Livewire::test(SalesTrend::class, ['pageFilters' => ['until' => '2020-01-01']])->assertSee('در این بازه فروشی ثبت نشده است.');
    }

    public function test_the_orders_csv_has_a_bom_persian_text_and_the_same_filters(): void
    {
        $this->orders();
        $newest = $this->order('2026-12-29 11:30', [[$this->oil, 1]], ShippingMethod::Tipax, 0, true, [
            'recipient_name' => '=HYPERLINK("http://x")', 'recipient_phone' => '09121234567', 'city' => 'تهران، "مرکز"',
        ]);
        $this->actingAs(User::factory()->admin()->create());

        $response = $this->get('/admin/reports/export/orders?from=2026-12-29&until=2026-12-29')->assertOk();
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('baiku-orders-14051008-14051008.csv', (string) $response->headers->get('Content-Disposition'));

        $rows = $this->rows($response->streamedContent());
        $this->assertCount(4, $rows);
        $this->assertSame('شماره سفارش', $rows[0][0]);
        $this->assertSame([
            $newest->order_number, '1405/10/08 11:30', 'در انتظار تأیید', 'پرداخت‌شده', '\'=HYPERLINK("http://x")', '0912 123 4567',
            'تهران', 'تهران، "مرکز"', 'تیپاکس (پس‌کرایه)', '1', '300000', '0', '0', '300000', '', '300000', '', '', 'قیمت خرید نامشخص',
        ], $rows[1]);

        $this->assertCount(3, $this->rows($this->get('/admin/reports/export/orders?status=cancelled')->streamedContent()));
    }

    public function test_the_products_csv_has_every_sold_product(): void
    {
        $this->orders();
        $this->actingAs(User::factory()->admin()->create());

        $this->assertSame([
            ['رتبه', 'نام محصول', 'تعداد فروش', 'جمع فروش (تومان)'],
            ['1', 'روغن ب', '5', '1500000'],
            ['2', 'لاستیک الف', '4', '4000000'],
        ], array_map(fn (array $row) => array_slice($row, 0, 4), $this->rows($this->get('/admin/reports/export/products')->streamedContent())));
        $this->get('/admin/reports/export/customers')->assertNotFound();
    }

    /** @return list<list<string>> */
    private function rows(string $csv): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);

        return array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\r\n", rtrim(substr($csv, 3))));
    }

    public function test_an_admin_opens_the_page_and_the_widgets_stay_off_the_dashboard(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/reports')->assertOk()->assertSee('گزارش‌ها')->assertSee('/admin/reports/export/orders?from=2026-11-30&amp;until=2026-12-29', false);
        // The numbers come with the page, so a quick filter change can never miss a widget.
        $this->get('/admin/reports')->assertSee('جمع کل فروش')->assertSee('روش ارسال و شهر');
        $this->get('/admin')->assertOk()->assertDontSee('جمع کل فروش');
    }

    public function test_staff_customers_and_guests_get_no_page_widget_or_file(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $this->get('/admin/orders')->assertOk()->assertDontSee('/admin/reports');
        foreach (['/admin/reports', '/admin/reports/export/orders', '/admin/reports/export/products'] as $uri) {
            $this->get($uri)->assertForbidden();
        }
        foreach (self::WIDGETS as $widget) {
            Livewire::test($widget)->assertForbidden();
        }

        $this->actingAs(User::factory()->create())->get('/admin/reports/export/orders')->assertForbidden();
        auth()->logout();
        $this->get('/admin/reports/export/orders')->assertRedirect('/admin/login');
    }
}
