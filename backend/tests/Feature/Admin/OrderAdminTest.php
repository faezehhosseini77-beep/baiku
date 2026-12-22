<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\InvalidOrderTransition;
use App\Services\Orders\OrderStatusChanger;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Orders in the panel (stage 7-6): read-only list and detail, search by order number or phone,
 * status and date filters, one button per allowed transition, and a print page.
 */
class OrderAdminTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->variant = Product::factory()->tire()->create()->variants()->firstOrFail();
        $this->variant->update(['price' => 1_500_000, 'stock_quantity' => 10]);
    }

    /** A paid order (pending), unless $paid is false. */
    private function order(array $attributes = [], int $quantity = 2, bool $paid = true): Order
    {
        return Order::factory()->withLines([[$this->variant, $quantity]], shipping: 85_000)
            ->when($paid, fn ($factory) => $factory->paid())
            ->create($attributes);
    }

    private function moveTo(Order $order, OrderStatus ...$path): Order
    {
        foreach ($path as $status) {
            $order = app(OrderStatusChanger::class)->change($order, $status);
        }

        return $order;
    }

    public function test_staff_and_admin_open_the_list_and_detail_customers_and_guests_do_not(): void
    {
        $order = $this->order();

        foreach ([User::factory()->staff()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user);
            $this->get('/admin/orders')->assertOk()->assertSee($order->order_number);
            $this->get("/admin/orders/{$order->order_number}")->assertOk()->assertSee($order->recipient_name);
        }

        // the order's own customer is still not a panel user
        $this->actingAs($order->user);
        $this->get('/admin/orders')->assertForbidden();
        $this->get("/admin/orders/{$order->order_number}")->assertForbidden();
        $this->get("/admin/orders/{$order->order_number}/print")->assertForbidden();

        auth()->logout();
        $this->get('/admin/orders')->assertRedirect('/admin/login');
        $this->get("/admin/orders/{$order->order_number}/print")->assertRedirect('/admin/login');
    }

    public function test_there_is_no_create_edit_or_delete(): void
    {
        $this->assertSame(['index', 'view'], array_keys(OrderResource::getPages()));

        $order = $this->order();
        $admin = User::factory()->admin()->create();
        foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
            $this->assertFalse($admin->can($ability, $order), $ability);
        }
        $this->assertFalse($admin->can('deleteAny', Order::class));

        $this->actingAs($admin);
        $this->assertFalse(OrderResource::canCreate(), 'orders come only from checkout');
        $this->assertFalse(OrderResource::canEdit($order));
        $this->assertFalse(OrderResource::canDelete($order));
        $this->get("/admin/orders/{$order->order_number}/edit")->assertNotFound();
        $this->get('/admin/orders/create')->assertNotFound();
    }

    public function test_search_by_order_number_or_phone_in_persian_digits(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $a = $this->order(['recipient_phone' => '09121112233']);
        $this->assertStringStartsWith('BK-', $a->order_number);
        $b = $this->order(['recipient_phone' => '09354445566']);

        Livewire::test(ListOrders::class)
            ->searchTable(strtolower($a->order_number))
            ->assertCanSeeTableRecords([$a])
            ->assertCanNotSeeTableRecords([$b])
            ->searchTable('۰۹۳۵ ۴۴۴')
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a])
            ->searchTable('0912-111')
            ->assertCanSeeTableRecords([$a])
            ->assertCanNotSeeTableRecords([$b])
            ->searchTable('%')
            ->assertCanNotSeeTableRecords([$a, $b]);
    }

    public function test_search_does_not_reach_other_columns(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $order = $this->order(['recipient_name' => 'نام بسیار خاص', 'address_line' => 'خیابان یکتا پلاک ۱۲']);

        Livewire::test(ListOrders::class)
            ->searchTable('نام بسیار خاص')
            ->assertCanNotSeeTableRecords([$order]);
    }

    public function test_filter_by_status_and_by_date_in_tehran_days(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $pending = $this->order();
        $cancelled = $this->moveTo($this->order(), OrderStatus::Cancelled);

        Livewire::test(ListOrders::class)
            ->filterTable('status', OrderStatus::Cancelled->value)
            ->assertCanSeeTableRecords([$cancelled])
            ->assertCanNotSeeTableRecords([$pending]);

        // times are stored in the app timezone (Tehran); the day runs 00:00 to 23:59:59
        $at = fn (Order $order, string $time) => $order->forceFill(['placed_at' => Carbon::parse($time, 'Asia/Tehran')])->saveQuietly();
        $justAfterMidnight = $this->order();
        $at($justAfterMidnight, '2026-12-19 00:00:30');
        $lateEvening = $this->order();
        $at($lateEvening, '2026-12-19 23:59:30');
        $dayBefore = $this->order();
        $at($dayBefore, '2026-12-18 23:59:30');
        $at($pending, '2026-12-20 00:00:30');
        $at($cancelled, '2026-12-20 08:00:00');

        Livewire::test(ListOrders::class)
            ->filterTable('placed_at', ['from' => '2026-12-19', 'until' => '2026-12-19'])
            ->assertCanSeeTableRecords([$justAfterMidnight, $lateEvening])
            ->assertCanNotSeeTableRecords([$dayBefore, $pending, $cancelled]);
    }

    public function test_the_list_and_detail_show_persian_dates_and_amounts(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $order = $this->order();
        $order->forceFill(['placed_at' => Carbon::parse('2026-12-19 10:00:00', 'Asia/Tehran')])->saveQuietly();

        $this->get('/admin/orders')->assertSee('۱۴۰۵/۰۹/۲۸ ۱۰:۰۰')->assertSee('۳٬۰۸۵٬۰۰۰ تومان');
        $this->get("/admin/orders/{$order->order_number}")
            ->assertOk()
            ->assertSee('۲۸ آذر ۱۴۰۵، ساعت ۱۰:۰۰')
            ->assertSee($order->items->first()->product_name)
            ->assertSee('۳٬۰۰۰٬۰۰۰ تومان')
            ->assertSee('مبلغ‌ها بدون مالیات است')
            ->assertSee('پرداخت اینترنتی')
            ->assertDontSee('پرداخت در محل')
            ->assertSee($order->province)
            ->assertSee($order->city);
    }

    public function test_only_allowed_transitions_have_buttons(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        $expected = [
            'awaiting_payment' => ['status_cancelled'],
            'pending' => ['status_processing', 'status_cancelled'],
            'processing' => ['status_shipped', 'status_cancelled'],
            'shipped' => ['status_delivered'],
            'delivered' => [],
            'cancelled' => [],
        ];
        $paths = [
            'awaiting_payment' => [],
            'pending' => [],
            'processing' => [OrderStatus::Processing],
            'shipped' => [OrderStatus::Processing, OrderStatus::Shipped],
            'delivered' => [OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered],
            'cancelled' => [OrderStatus::Cancelled],
        ];
        $all = ['status_processing', 'status_shipped', 'status_delivered', 'status_cancelled'];

        foreach ($paths as $name => $path) {
            $order = $this->moveTo($this->order(paid: $name !== 'awaiting_payment'), ...$path);
            $this->assertSame($name, $order->status->value);
            $page = Livewire::test(ViewOrder::class, ['record' => $order->order_number]);
            foreach ($all as $action) {
                in_array($action, $expected[$name], true)
                    ? $page->assertActionVisible($action)
                    : $page->assertActionHidden($action);
            }
            $page->assertActionVisible('print');
        }
    }

    public function test_staff_can_cancel_an_unpaid_order_but_never_mark_it_paid(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $order = $this->order(quantity: 3, paid: false);

        Livewire::test(ViewOrder::class, ['record' => $order->order_number])
            ->assertSee('در انتظار پرداخت')
            ->assertDontSee('ثبت پرداخت')
            ->assertActionDoesNotExist('status_pending')
            ->callAction('status_cancelled')
            ->assertNotified('وضعیت سفارش «لغو شده» شد.');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertNull($order->fresh()->paid_at);
        $this->assertSame(13, $this->variant->fresh()->stock_quantity, 'the reserved units are back');

        // and the service itself refuses it, whatever a page sends
        $unpaid = $this->order(paid: false);
        $this->expectException(InvalidOrderTransition::class);
        app(OrderStatusChanger::class)->change($unpaid, OrderStatus::Pending);
    }

    public function test_staff_moves_an_order_along_and_cancelling_returns_stock(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $order = $this->order(quantity: 3);

        Livewire::test(ViewOrder::class, ['record' => $order->order_number])
            ->callAction('status_processing')
            ->assertNotified('وضعیت سفارش «در حال آماده‌سازی» شد.')
            ->assertActionHidden('status_processing')
            ->assertActionVisible('status_shipped')
            ->callAction('status_cancelled')
            ->assertActionHidden('status_shipped');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(13, $this->variant->fresh()->stock_quantity, 'the 3 units are back');
    }

    public function test_a_stale_page_cannot_apply_a_transition_that_is_no_longer_allowed(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $order = $this->order();

        $page = Livewire::test(ViewOrder::class, ['record' => $order->order_number]);
        // someone else cancels it meanwhile; the page still shows the old buttons
        $this->moveTo($order->fresh(), OrderStatus::Cancelled);

        $page->callAction('status_processing');
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(12, $this->variant->fresh()->stock_quantity, 'stock returned once, not twice');
    }

    public function test_a_transition_refused_by_the_service_shows_its_message(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $order = $this->order();
        // the race OrderStatusChanger guards under its row lock: allowed when the button was
        // pressed, no longer allowed when the transaction runs
        $this->mock(OrderStatusChanger::class)
            ->shouldReceive('change')
            ->andThrow(new InvalidOrderTransition(OrderStatus::Cancelled, OrderStatus::Processing));

        Livewire::test(ViewOrder::class, ['record' => $order->order_number])
            ->callAction('status_processing')
            ->assertNotified('وضعیت تغییر نکرد');

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_the_print_page_is_plain_html_with_persian_dates_and_the_snapshot(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $order = $this->order(['customer_note' => '<script>alert(1)</script>']);
        $order->forceFill(['placed_at' => Carbon::parse('2026-12-19 10:00:00', 'Asia/Tehran')])->saveQuietly();
        $this->variant->product->update(['name' => 'نام تازه در کاتالوگ']);

        $response = $this->get("/admin/orders/{$order->order_number}/print")->assertOk();

        $response->assertSee($order->order_number)
            ->assertSee('۲۸ آذر ۱۴۰۵، ساعت ۱۰:۰۰')
            ->assertSee($order->items->first()->product_name)
            ->assertDontSee('نام تازه در کاتالوگ')
            ->assertSee('۳٬۰۸۵٬۰۰۰ تومان')
            ->assertSee('window.print()', false)
            ->assertSee('@media print', false)
            ->assertDontSee('<script>alert(1)</script>', false);

        $this->get('/admin/orders/BK-0000000000/print')->assertNotFound();
    }

    public function test_the_detail_shows_the_customer_s_mobile_not_an_email(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $customer = User::factory()->withPhone('09351112233')->create();
        $order = $this->order(['user_id' => $customer->id, 'recipient_phone' => '09129998877']);

        $this->get("/admin/orders/{$order->order_number}")
            ->assertOk()
            ->assertSee('09351112233') // the account's own number, next to the recipient's
            ->assertSee('09129998877');

        // An older account with only an email still shows something.
        $old = User::factory()->create(['email' => 'old-customer@example.test']);
        $this->assertSame('old-customer@example.test', OrderResource::customerAccount($this->order(['user_id' => $old->id])));
        $this->assertSame('09351112233', OrderResource::customerAccount($order));

        $order->user->delete();
        $this->get("/admin/orders/{$order->order_number}")->assertOk()->assertSee('حساب حذف شده');
    }

    public function test_policy_rules(): void
    {
        $order = $this->order();
        $admin = User::factory()->admin()->create();
        $staff = User::factory()->staff()->create();
        $owner = $order->user;
        $stranger = User::factory()->create();

        foreach ([$admin, $staff] as $user) {
            $this->assertTrue($user->can('viewAny', Order::class));
            $this->assertTrue($user->can('view', $order));
            $this->assertTrue($user->can('changeStatus', $order));
            $this->assertTrue($user->can('print', $order));
            $this->assertFalse($user->can('update', $order));
            $this->assertFalse($user->can('delete', $order));
        }

        $this->assertTrue($owner->can('view', $order), 'the API shows a customer their own order');
        $this->assertFalse($owner->can('changeStatus', $order), 'customers never cancel (decision 7)');
        $this->assertFalse($owner->can('print', $order));
        $this->assertFalse($owner->can('viewAny', Order::class));
        $this->assertFalse($stranger->can('view', $order));
    }
}
