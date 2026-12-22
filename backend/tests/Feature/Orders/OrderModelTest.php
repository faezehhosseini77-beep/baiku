<?php

namespace Tests\Feature\Orders;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class OrderModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_numbers_are_random_readable_and_unique(): void
    {
        $numbers = Order::factory()->count(30)->create()->pluck('order_number');

        $this->assertCount(30, $numbers->unique());
        foreach ($numbers as $number) {
            $this->assertMatchesRegularExpression('/^BK-[0-9ABCDEFGHJKMNPQRSTVWXYZ]{10}$/', $number);
        }

        $this->assertSame('order_number', (new Order)->getRouteKeyName(), 'URLs use the number, never the id');
    }

    public function test_an_order_number_never_changes(): void
    {
        $order = Order::factory()->create();

        $this->expectException(LogicException::class);
        $order->forceFill(['order_number' => 'BK-0000000000'])->save();
    }

    public function test_relations_and_casts(): void
    {
        $user = User::factory()->create();
        $variant = ProductVariant::factory()->create(['price' => 250_000, 'label' => '90/90-17']);
        $order = Order::factory()->for($user)->withLines([[$variant, 2]], shipping: 50_000)->create();

        $order->refresh();
        $this->assertSame(PaymentMethod::Online, $order->payment_method);
        $this->assertSame(500_000, $order->subtotal);
        $this->assertSame(550_000, $order->grand_total);
        $this->assertNotNull($order->placed_at);
        $this->assertTrue($order->user->is($user));
        $this->assertTrue($user->orders->first()->is($order));

        $item = $order->items->sole();
        $this->assertInstanceOf(OrderItem::class, $item);
        $this->assertSame([$variant->product->name, '90/90-17', $variant->sku, 250_000, 2, 500_000], [$item->product_name, $item->variant_label, $item->sku, $item->unit_price, $item->quantity, $item->line_total]);
        $this->assertTrue($item->variant->is($variant));
        $this->assertTrue($variant->orderItems->first()->is($item));
    }

    public function test_an_order_awaits_payment_only_until_its_hold_runs_out(): void
    {
        $this->freezeTime();
        $order = Order::factory()->create();

        $this->assertNull($order->paid_at);
        $this->assertTrue($order->isAwaitingPayment());
        $this->assertSame(now()->addMinutes(15)->timestamp, $order->payment_expires_at->timestamp);

        $this->travel(15)->minutes();
        $this->assertFalse($order->fresh()->isAwaitingPayment(), 'the hold has run out');

        $this->assertFalse(Order::factory()->expired()->create()->isAwaitingPayment());
        $this->assertFalse(Order::factory()->paid()->create()->isAwaitingPayment(), 'already paid');
    }

    public function test_payments_belong_to_their_order_oldest_first(): void
    {
        $order = Order::factory()->withLines([[ProductVariant::factory()->create(['price' => 4_000]), 1]])->create();
        $first = Payment::factory()->for($order)->create();
        $second = Payment::factory()->for($order)->create();
        Payment::factory()->create();

        $this->assertSame([$first->id, $second->id], $order->payments->pluck('id')->all());
        $this->assertTrue($first->order->is($order));
        $this->assertSame(PaymentStatus::Pending, $first->fresh()->status);
        $this->assertSame(4_000, $first->fresh()->amount, 'the amount of the order, in toman');
        $this->assertNull($first->fresh()->verified_at);
    }

    public function test_nothing_on_a_payment_is_mass_assignable(): void
    {
        $this->expectException(MassAssignmentException::class);

        Payment::query()->create(['order_id' => Order::factory()->create()->id, 'driver' => 'fake', 'amount' => 1, 'status' => 'succeeded']);
    }

    public function test_the_snapshot_does_not_follow_later_catalog_changes(): void
    {
        $variant = ProductVariant::factory()->create(['price' => 100_000, 'label' => 'قدیمی']);
        $order = Order::factory()->withLines([[$variant, 1]])->create();
        $name = $variant->product->name;

        $variant->update(['price' => 180_000, 'label' => 'جدید', 'is_active' => false]);
        $variant->product->update(['name' => 'نام تازه']);

        $item = $order->fresh()->items->sole();
        $this->assertSame([$name, 'قدیمی', 100_000], [$item->product_name, $item->variant_label, $item->unit_price]);
    }

    public function test_specs_snapshot_is_stored_as_json(): void
    {
        $item = OrderItem::factory()->create(['specs_snapshot' => ['size' => '90/90-17', 'position' => 'front']]);

        $this->assertSame(['size' => '90/90-17', 'position' => 'front'], $item->fresh()->specs_snapshot);
    }

    public function test_shipping_fee_defaults_to_zero_and_reads_the_admin_value(): void
    {
        $this->assertSame(0, Setting::shippingFee(), 'D12: 0 until the admin sets it');

        Setting::put(Setting::SHIPPING_FEE, '85000');
        $this->assertSame(85_000, Setting::shippingFee());

        Setting::put(Setting::SHIPPING_FEE, '120000');
        $this->assertSame(120_000, Setting::shippingFee());
        $this->assertSame(1, Setting::query()->count(), 'updated in place');
    }

    public function test_a_broken_shipping_fee_falls_back_to_the_default(): void
    {
        foreach (['-5000', '12.5', 'abc', '', '1e9', ' 100', '9999999999999'] as $bad) {
            Setting::put(Setting::SHIPPING_FEE, $bad);
            $this->assertSame(0, Setting::shippingFee(), var_export($bad, true));
        }

        Setting::put(Setting::SHIPPING_FEE, null);
        $this->assertSame(0, Setting::shippingFee());
    }
}
