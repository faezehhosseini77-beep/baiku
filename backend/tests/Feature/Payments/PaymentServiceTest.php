<?php

namespace Tests\Feature\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Services\Orders\OrderStatusChanger;
use App\Services\Payments\FakePaymentGateway;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentNotAllowed;
use App\Services\Payments\PaymentRequest;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    private FakePaymentGateway $gateway;

    private PaymentService $payments;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = app(PaymentGateway::class);
        $this->payments = app(PaymentService::class);
        $this->variant = ProductVariant::factory()->create(['price' => 120_000, 'stock_quantity' => 3]);
    }

    private function order(int $quantity = 2): Order
    {
        return Order::factory()->withLines([[$this->variant, $quantity]], shipping: 30_000)->create();
    }

    private function started(Order $order): Payment
    {
        $this->payments->start($order);

        return $order->payments()->reorder('id', 'desc')->firstOrFail();
    }

    public function test_start_opens_an_attempt_for_the_order_total_and_returns_the_bank_address(): void
    {
        $order = $this->order();

        $redirect = $this->payments->start($order);

        $payment = $order->payments()->sole();
        $this->assertSame([PaymentStatus::Pending, 'fake', 270_000, $redirect->authority], [$payment->status, $payment->driver, $payment->amount, $payment->authority]);
        $this->assertSame('https://fake-gateway.test/pay/'.$redirect->authority, $redirect->url);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $payment->token);
        $this->assertNull($payment->verified_at);

        $this->gateway->assertStarted(fn (PaymentRequest $r) => $r->amount === 270_000
            && $r->reference === $order->order_number.'-'.$payment->id
            && $r->callbackUrl === route('payments.callback', $payment)
            && $r->mobile === $order->recipient_phone
            && str_contains($r->description, $order->order_number));
    }

    public function test_the_customer_may_retry_until_the_hold_runs_out_without_extending_it(): void
    {
        $this->freezeTime();
        $order = $this->order();
        $deadline = $order->payment_expires_at->timestamp;

        $this->payments->start($order);
        $this->travel(14)->minutes();
        $this->payments->start($order->fresh());

        $this->assertSame(2, $order->payments()->count());
        $this->assertSame($deadline, $order->fresh()->payment_expires_at->timestamp);

        $this->travel(1)->minutes();
        try {
            $this->payments->start($order->fresh());
            $this->fail('the hold has run out');
        } catch (PaymentNotAllowed $e) {
            $this->assertSame(PaymentNotAllowed::PAYMENT_EXPIRED, $e->reason);
        }
        $this->assertSame(2, $order->payments()->count(), 'no attempt was opened');
    }

    public function test_a_paid_or_cancelled_order_cannot_be_paid_again(): void
    {
        $paid = Order::factory()->paid()->create();
        $cancelled = $this->order();
        app(OrderStatusChanger::class)->change($cancelled, OrderStatus::Cancelled);

        foreach ([$paid, $cancelled] as $order) {
            try {
                $this->payments->start($order);
                $this->fail("{$order->status->value} should not be payable");
            } catch (PaymentNotAllowed $e) {
                $this->assertSame(PaymentNotAllowed::NOT_AWAITING_PAYMENT, $e->reason);
                $this->assertMatchesRegularExpression('/\p{Arabic}/u', $e->getMessage());
            }
        }

        $this->gateway->assertNothingStarted();
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_a_gateway_that_cannot_start_closes_the_attempt_as_failed(): void
    {
        Log::spy();
        $order = $this->order();
        $this->gateway->failToStart();

        try {
            $this->payments->start($order);
            $this->fail('the gateway error should reach the caller');
        } catch (PaymentGatewayException) {
        }

        $payment = $order->payments()->sole();
        $this->assertSame([PaymentStatus::Failed, 'start_failed', null], [$payment->status, $payment->failure_reason, $payment->authority]);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status, 'the customer may try again');
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_verified_payment_marks_the_order_paid(): void
    {
        $this->freezeTime();
        $order = $this->order();
        $payment = $this->started($order);
        $this->gateway->willSucceed('REF-777', '6037-99**-****-1234');

        $result = $this->payments->complete($payment, ['Status' => 'OK']);

        $this->assertSame(PaymentStatus::Succeeded, $result->status);
        $payment->refresh();
        $this->assertSame([PaymentStatus::Succeeded, 'REF-777', '6037-99**-****-1234', null], [$payment->status, $payment->ref_id, $payment->card_pan, $payment->failure_reason]);
        $this->assertSame(now()->timestamp, $payment->verified_at->timestamp);
        $order->refresh();
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(now()->timestamp, $order->paid_at->timestamp);
        $this->assertSame(3, $this->variant->fresh()->stock_quantity, 'paying does not touch the reserved stock');

        $verification = $this->gateway->verified()[0];
        $this->assertSame([$payment->authority, $payment->reference(), 270_000, ['Status' => 'OK']], [$verification->authority, $verification->reference, $verification->amount, $verification->callbackData]);
    }

    public function test_a_repeated_callback_is_verified_once_and_pays_once(): void
    {
        $order = $this->order();
        $payment = $this->started($order);

        $this->payments->complete($payment);
        $this->gateway->willFail(); // whatever the gateway would say now
        $again = $this->payments->complete(Payment::query()->find($payment->id));

        $this->assertSame(PaymentStatus::Succeeded, $again->status);
        $this->assertCount(1, $this->gateway->verified());
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_the_callback_data_is_never_trusted(): void
    {
        $order = $this->order();
        $payment = $this->started($order);
        $this->gateway->willFail('declined');

        $this->payments->complete($payment, ['Status' => 'OK', 'RefID' => 'FORGED', 'amount' => '270000']);

        $payment->refresh();
        $this->assertSame([PaymentStatus::Failed, 'declined', null], [$payment->status, $payment->failure_reason, $payment->ref_id]);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status, 'still payable by another attempt');
    }

    public function test_a_cancel_at_the_bank_closes_only_that_attempt(): void
    {
        $order = $this->order();
        $payment = $this->started($order);
        $this->gateway->willCancel();

        $this->payments->complete($payment);

        $this->assertSame(PaymentStatus::Cancelled, $payment->fresh()->status);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);

        $this->gateway->willSucceed();
        $this->payments->complete($this->started($order->fresh()));
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status, 'a retry pays it');
    }

    public function test_a_tampered_amount_is_never_verified(): void
    {
        Log::spy();
        $order = $this->order();
        $payment = $this->started($order);
        Payment::query()->whereKey($payment->id)->update(['amount' => 1_000]);

        $this->payments->complete(Payment::query()->find($payment->id));

        $this->gateway->assertNotVerified();
        $this->assertSame([PaymentStatus::Failed, 'mismatch'], [$payment->fresh()->status, $payment->fresh()->failure_reason]);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_an_attempt_from_another_driver_is_never_verified(): void
    {
        $order = $this->order();
        $payment = $this->started($order);
        Payment::query()->whereKey($payment->id)->update(['driver' => 'sandbox']);

        $this->payments->complete(Payment::query()->find($payment->id));

        $this->gateway->assertNotVerified();
        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
    }

    public function test_a_gateway_timeout_leaves_the_attempt_pending_for_the_next_callback(): void
    {
        $order = $this->order();
        $payment = $this->started($order);
        $this->gateway->failToVerify();

        $this->assertSame(PaymentStatus::Pending, $this->payments->complete($payment)->status);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->fresh()->status);

        $this->assertSame(PaymentStatus::Pending, $this->payments->complete(Payment::query()->find($payment->id))->status);
        $this->assertCount(2, $this->gateway->verified(), 'asked again on the next callback');
    }

    public function test_a_late_payment_after_the_hold_is_not_verified_and_the_order_is_cancelled(): void
    {
        Log::spy();
        $order = $this->order();
        $payment = $this->started($order);
        $this->travel(16)->minutes();

        $result = $this->payments->complete($payment, ['Status' => 'OK']);

        $this->gateway->assertNotVerified();
        $this->assertSame([PaymentStatus::Expired, 'payment_expired'], [$result->status, $result->failure_reason]);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertNull($order->fresh()->paid_at);
        $this->assertSame(5, $this->variant->fresh()->stock_quantity, 'the 2 reserved units are back');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'Late payment'))->once();
    }

    public function test_a_callback_after_the_expiry_task_is_ignored_and_logged(): void
    {
        Log::spy();
        $order = $this->order();
        $payment = $this->started($order);
        $this->travel(16)->minutes();
        $this->assertSame(1, $this->payments->expireOverdue());

        $result = $this->payments->complete(Payment::query()->find($payment->id));

        $this->gateway->assertNotVerified();
        $this->assertSame(PaymentStatus::Expired, $result->status);
        $this->assertSame(5, $this->variant->fresh()->stock_quantity, 'returned once, not twice');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'Late payment callback ignored'))->once();
    }

    public function test_an_attempt_for_an_order_staff_cancelled_is_never_verified(): void
    {
        $order = $this->order();
        $payment = $this->started($order);
        app(OrderStatusChanger::class)->change($order, OrderStatus::Cancelled);

        $result = $this->payments->complete($payment);

        $this->gateway->assertNotVerified();
        $this->assertSame([PaymentStatus::Expired, 'order_not_payable'], [$result->status, $result->failure_reason]);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_a_second_successful_attempt_is_never_verified(): void
    {
        $order = $this->order();
        $first = $this->started($order);
        $second = $this->started($order->fresh());

        $this->payments->complete($first);
        $result = $this->payments->complete($second);

        $this->assertCount(1, $this->gateway->verified(), 'the bank returns the second payment by itself');
        $this->assertSame([PaymentStatus::Failed, 'order_not_payable'], [$result->status, $result->failure_reason]);
        $this->assertSame(1, Payment::query()->where('status', PaymentStatus::Succeeded)->count());
    }

    public function test_expiry_cancels_only_overdue_unpaid_orders_and_returns_their_stock(): void
    {
        $this->freezeTime();
        $overdue = $this->order(quantity: 2);
        $open = $this->started($overdue);
        $this->travel(5)->minutes();
        $fresh = $this->order(quantity: 1);
        $paid = Order::factory()->paid()->create();
        $this->travel(11)->minutes(); // overdue is 16 minutes old, fresh 11

        $this->assertSame(1, $this->payments->expireOverdue());

        $this->assertSame(OrderStatus::Cancelled, $overdue->fresh()->status);
        $this->assertSame([PaymentStatus::Expired, 'payment_expired', null], [$open->fresh()->status, $open->fresh()->failure_reason, $open->fresh()->verified_at]);
        $this->assertSame(OrderStatus::AwaitingPayment, $fresh->fresh()->status);
        $this->assertSame(OrderStatus::Pending, $paid->fresh()->status);
        // Factory lines take no stock, so 3 + the 2 units of the cancelled order.
        $this->assertSame(5, $this->variant->fresh()->stock_quantity);

        $this->assertSame(0, $this->payments->expireOverdue(), 'nothing left to do');
    }

    public function test_the_expiry_command_reports_how_many_it_cancelled(): void
    {
        Order::factory()->expired()->count(2)->create();
        Order::factory()->create();

        $this->artisan('baiku:expire-payments')
            ->expectsOutputToContain('Cancelled 2 unpaid order(s)')
            ->assertSuccessful();

        $this->assertSame(2, Order::query()->where('status', OrderStatus::Cancelled)->count());
    }
}
