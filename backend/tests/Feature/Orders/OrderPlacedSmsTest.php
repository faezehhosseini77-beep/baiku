<?php

namespace Tests\Feature\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentService;
use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class OrderPlacedSmsTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '09351234567';

    private function sms(): FakeSmsSender
    {
        return app(SmsSender::class);
    }

    private function order(?string $phone = self::PHONE): Order
    {
        $user = $phone === null ? User::factory()->create() : User::factory()->withPhone($phone)->create();

        return Order::factory()->for($user)
            ->withLines([[ProductVariant::factory()->create(['price' => 50_000]), 1]])
            ->create(['recipient_phone' => '09129876543']);
    }

    private function started(Order $order): Payment
    {
        app(PaymentService::class)->start($order);

        return $order->payments()->reorder('id', 'desc')->firstOrFail();
    }

    private function returnFromBank(Payment $payment): TestResponse
    {
        return $this->get("/payments/callback/{$payment->token}")->assertStatus(303);
    }

    private function useKavenegar(): void
    {
        config([
            'sms.driver' => 'kavenegar',
            'sms.kavenegar.api_key' => 'secret-key-123',
            'sms.kavenegar.templates' => ['login' => 'baikulogin', 'order' => 'baikuorder'],
        ]);
        $this->app->forgetInstance(SmsSender::class);
        Http::preventStrayRequests();
    }

    public function test_a_paid_order_texts_its_number_to_the_customer_once(): void
    {
        $order = $this->order();
        $payment = $this->started($order);
        $this->sms()->assertNothingSent();

        $this->returnFromBank($payment);
        $this->returnFromBank($payment); // the bank, or a page refresh, calls again

        $this->assertCount(1, $this->sms()->sent());
        $this->assertSame("سفارش شما با کد {$order->order_number} در بایکو ثبت شد.", $this->sms()->lastMessageTo(self::PHONE));
    }

    public function test_an_account_without_a_mobile_uses_the_recipients_number(): void
    {
        $this->returnFromBank($this->started($this->order(phone: null)));

        $this->sms()->assertSentTo('09129876543');
    }

    public function test_an_order_that_was_not_paid_texts_nothing(): void
    {
        $failed = $this->started($this->order());
        app(PaymentGateway::class)->willFail();
        $this->returnFromBank($failed);

        $late = $this->started($this->order('09361234567'));
        app(PaymentGateway::class)->willSucceed();
        $this->travel(16)->minutes();
        $this->returnFromBank($late);

        $this->sms()->assertNothingSent();
    }

    public function test_the_message_waits_until_the_payment_is_done_and_the_page_answered(): void
    {
        $order = $this->order();
        $payment = $this->started($order);

        // Outside a request nothing ends the response, so the message is still waiting.
        app(PaymentService::class)->complete($payment);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->sms()->assertNothingSent();

        app(DeferredCallbackCollection::class)->invoke();
        $this->sms()->assertSentTo(self::PHONE);
    }

    public function test_kavenegar_being_down_never_touches_the_order_and_is_only_logged(): void
    {
        $order = $this->order();
        $payment = $this->started($order);
        $this->useKavenegar();
        Http::fake(fn () => throw new ConnectionException('timed out for https://api.kavenegar.com/v1/secret-key-123/'));
        Log::spy();

        $this->returnFromBank($payment);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertNotNull($order->fresh()->paid_at);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $message === 'Order SMS was not sent.'
            && $context['order'] === $order->order_number
            && ! str_contains(json_encode($context), 'secret-key-123')
            && ! str_contains(json_encode($context), self::PHONE));
    }

    public function test_even_a_wrong_sms_driver_does_not_stop_the_payment(): void
    {
        $order = $this->order();
        $payment = $this->started($order);
        config(['sms.driver' => 'carrier-pigeon']);
        $this->app->forgetInstance(SmsSender::class);
        Log::spy();

        $this->returnFromBank($payment);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        Log::shouldHaveReceived('error')->once();
    }
}
