<?php

namespace Tests\Feature\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Orders\InvalidOrderTransition;
use App\Services\Orders\OrderStatusChanger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class OrderStatusChangerTest extends TestCase
{
    use RefreshDatabase;

    private OrderStatusChanger $changer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->changer = new OrderStatusChanger;
    }

    public function test_an_order_moves_from_pending_to_delivered_step_by_step(): void
    {
        $order = Order::factory()->create();
        $this->assertSame(OrderStatus::AwaitingPayment, $order->status);

        $this->changer->markPaid($order);
        $this->assertSame(OrderStatus::Pending, $order->status);

        foreach ([OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered] as $next) {
            $this->changer->change($order, $next);

            $this->assertSame($next, $order->status, 'the passed model is updated');
            $this->assertSame($next, $order->fresh()->status, 'and so is the database');
        }
    }

    public function test_skipping_or_reversing_a_step_is_refused_and_changes_nothing(): void
    {
        $refused = [
            [[], OrderStatus::Shipped],
            [[], OrderStatus::Delivered],
            [[], OrderStatus::Pending],
            [[], OrderStatus::AwaitingPayment],
            [[OrderStatus::Processing], OrderStatus::Pending],
            [[OrderStatus::Processing, OrderStatus::Shipped], OrderStatus::Cancelled],
            [[OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered], OrderStatus::Cancelled],
            [[OrderStatus::Cancelled], OrderStatus::Pending],
            [[OrderStatus::Cancelled], OrderStatus::Processing],
        ];

        foreach ($refused as [$path, $to]) {
            $order = Order::factory()->paid()->create();
            foreach ($path as $step) {
                $this->changer->change($order, $step);
            }
            $before = $order->status;

            try {
                $this->changer->change($order, $to);
                $this->fail("{$before->value} → {$to->value} should be refused");
            } catch (InvalidOrderTransition $e) {
                $this->assertSame($before, $e->from);
                $this->assertSame($to, $e->to);
                $this->assertStringContainsString($before->label(), $e->getMessage());
            }

            $this->assertSame($before, $order->fresh()->status);
        }
    }

    public function test_cancelling_returns_the_stock_and_the_sales_count(): void
    {
        $product = Product::factory()->create(['sales_count' => 7]);
        $a = ProductVariant::factory()->for($product)->create(['stock_quantity' => 1]);
        $b = ProductVariant::factory()->for($product)->create(['stock_quantity' => 0]);
        $other = ProductVariant::factory()->create(['stock_quantity' => 4]);
        $order = Order::factory()->withLines([[$a, 2], [$b, 3], [$other, 1]])->create();

        $this->changer->change($order, OrderStatus::Cancelled);

        $this->assertSame(3, $a->fresh()->stock_quantity);
        $this->assertSame(3, $b->fresh()->stock_quantity);
        $this->assertSame(5, $other->fresh()->stock_quantity);
        $this->assertSame(2, $product->fresh()->sales_count, '7 sold minus the 5 cancelled');
    }

    public function test_cancelling_while_processing_also_returns_the_stock(): void
    {
        $variant = ProductVariant::factory()->create(['stock_quantity' => 0]);
        $order = Order::factory()->paid()->withLines([[$variant, 2]])->create();

        $this->changer->change($order, OrderStatus::Processing);
        $this->assertSame(0, $variant->fresh()->stock_quantity, 'only cancelling touches stock');

        $this->changer->change($order, OrderStatus::Cancelled);
        $this->assertSame(2, $variant->fresh()->stock_quantity);
    }

    public function test_stock_returns_to_an_archived_variant_too(): void
    {
        $variant = ProductVariant::factory()->create(['stock_quantity' => 0]);
        $order = Order::factory()->withLines([[$variant, 2]])->create();
        $variant->update(['is_active' => false]);

        $this->changer->change($order, OrderStatus::Cancelled);

        $this->assertSame(2, $variant->fresh()->stock_quantity);
        $this->assertFalse($variant->fresh()->is_active, 'cancelling does not reactivate it');
    }

    public function test_a_second_cancel_is_refused_and_returns_nothing_more(): void
    {
        $variant = ProductVariant::factory()->create(['stock_quantity' => 0]);
        $order = Order::factory()->withLines([[$variant, 2]])->create();
        $stale = Order::query()->find($order->id);

        $this->changer->change($order, OrderStatus::Cancelled);

        // A second staff member still looking at the old "pending" page.
        $this->expectException(InvalidOrderTransition::class);
        try {
            $this->changer->change($stale, OrderStatus::Cancelled);
        } finally {
            $this->assertSame(2, $variant->fresh()->stock_quantity);
        }
    }

    public function test_sales_count_never_goes_below_zero(): void
    {
        $product = Product::factory()->create(['sales_count' => 1]);
        $variant = ProductVariant::factory()->for($product)->create();
        $order = Order::factory()->withLines([[$variant, 3]])->create();

        $this->changer->change($order, OrderStatus::Cancelled);

        $this->assertSame(0, $product->fresh()->sales_count);
    }

    public function test_status_cannot_be_changed_by_saving_the_model(): void
    {
        $order = Order::factory()->create();

        $order->status = OrderStatus::Cancelled;

        try {
            $order->save();
            $this->fail('saving a new status directly should throw');
        } catch (LogicException) {
            $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
        }

        // Not fillable either.
        $order = Order::factory()->create();
        $order->update(['status' => OrderStatus::Delivered, 'paid_at' => now()]);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
        $this->assertNull($order->fresh()->paid_at);
    }

    public function test_paid_at_and_the_payment_deadline_cannot_be_changed_by_saving_the_model(): void
    {
        $order = Order::factory()->create();
        $deadline = $order->payment_expires_at->timestamp;

        foreach (['paid_at' => now(), 'payment_expires_at' => now()->addDay()] as $column => $value) {
            try {
                $order->fresh()->forceFill([$column => $value])->save();
                $this->fail("saving {$column} directly should throw");
            } catch (LogicException) {
            }
        }

        $this->assertNull($order->fresh()->paid_at);
        $this->assertSame($deadline, $order->fresh()->payment_expires_at->timestamp, 'retrying payment never extends the hold');
    }

    public function test_a_new_order_is_always_awaiting_payment_with_a_deadline(): void
    {
        $attempts = [
            'shipped' => fn (Order $order) => $order->status = OrderStatus::Shipped,
            'pending' => fn (Order $order) => $order->status = OrderStatus::Pending,
            'already paid' => fn (Order $order) => $order->paid_at = now(),
            'no deadline' => fn (Order $order) => $order->payment_expires_at = null,
        ];

        foreach ($attempts as $name => $tamper) {
            $order = Order::factory()->make();
            $tamper($order);

            try {
                $order->save();
                $this->fail("a new order that is {$name} should be refused");
            } catch (LogicException) {
                $this->assertFalse($order->exists, $name);
            }
        }

        $this->assertSame(0, Order::query()->count());
    }

    public function test_mark_paid_moves_an_unpaid_order_to_pending_and_records_when(): void
    {
        $this->freezeTime();
        $variant = ProductVariant::factory()->create(['stock_quantity' => 0]);
        $order = Order::factory()->withLines([[$variant, 2]])->create();

        $this->changer->markPaid($order);

        $this->assertSame(OrderStatus::Pending, $order->status, 'the passed model is updated');
        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $fresh->status);
        $this->assertSame(now()->timestamp, $fresh->paid_at->timestamp);
        $this->assertSame(0, $variant->fresh()->stock_quantity, 'paying does not touch the reserved stock');
    }

    public function test_mark_paid_is_refused_unless_the_order_awaits_payment(): void
    {
        $paid = Order::factory()->paid()->create();
        $cancelled = Order::factory()->create();
        $this->changer->change($cancelled, OrderStatus::Cancelled);
        $processing = Order::factory()->paid()->create();
        $this->changer->change($processing, OrderStatus::Processing);

        foreach ([$paid, $cancelled, $processing] as $order) {
            $before = $order->fresh();

            try {
                $this->changer->markPaid(Order::query()->find($order->id));
                $this->fail("{$before->status->value} should not be marked paid");
            } catch (InvalidOrderTransition $e) {
                $this->assertSame($before->status, $e->from);
            }

            $after = $order->fresh();
            $this->assertSame($before->status, $after->status);
            $this->assertEquals($before->paid_at, $after->paid_at, 'paid_at is not moved');
        }
    }

    public function test_a_stale_mark_paid_after_a_cancel_is_refused(): void
    {
        $variant = ProductVariant::factory()->create(['stock_quantity' => 0]);
        $order = Order::factory()->withLines([[$variant, 1]])->create();
        $stale = Order::query()->find($order->id);

        $this->changer->change($order, OrderStatus::Cancelled);

        try {
            $this->changer->markPaid($stale);
            $this->fail('a cancelled order should not be marked paid');
        } catch (InvalidOrderTransition) {
            $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
            $this->assertNull($order->fresh()->paid_at);
            $this->assertSame(1, $variant->fresh()->stock_quantity);
        }
    }

    public function test_cancelling_an_unpaid_order_returns_its_reserved_stock(): void
    {
        $variant = ProductVariant::factory()->create(['stock_quantity' => 1]);
        $order = Order::factory()->expired()->withLines([[$variant, 4]])->create();

        $this->changer->change($order, OrderStatus::Cancelled);

        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }
}
