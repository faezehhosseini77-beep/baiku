<?php

namespace Tests\Feature\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Payments\FakePaymentGateway;
use App\Services\Payments\PaymentGateway;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentRoutesTest extends TestCase
{
    use RefreshDatabase;

    private FakePaymentGateway $gateway;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = app(PaymentGateway::class);
        $this->customer = User::factory()->create();
    }

    private function order(?User $user = null): Order
    {
        return Order::factory()->for($user ?? $this->customer)
            ->withLines([[ProductVariant::factory()->create(['price' => 50_000]), 1]])
            ->create();
    }

    private function pay(Order $order)
    {
        return $this->actingAs($this->customer, 'sanctum')->postJson("/api/v1/orders/{$order->order_number}/pay");
    }

    public function test_pay_returns_where_to_send_the_customer(): void
    {
        $order = $this->order();

        $this->pay($order)
            ->assertOk()
            ->assertExactJson(['data' => [
                'url' => 'https://fake-gateway.test/pay/FAKE000001',
                'method' => 'GET',
                'fields' => [],
            ]]);

        $this->assertSame(1, $order->payments()->count());
    }

    public function test_pay_needs_a_signed_in_owner(): void
    {
        $order = $this->order();

        $this->postJson("/api/v1/orders/{$order->order_number}/pay")->assertUnauthorized();

        $someoneElse = $this->order(User::factory()->create());
        $this->pay($someoneElse)->assertNotFound();
        $this->actingAs($this->customer, 'sanctum')->postJson('/api/v1/orders/BK-0000000000/pay')->assertNotFound();

        $this->gateway->assertNothingStarted();
    }

    public function test_pay_refuses_a_paid_or_expired_order_with_a_reason(): void
    {
        $paid = Order::factory()->for($this->customer)->paid()->create();
        $expired = Order::factory()->for($this->customer)->expired()->create();

        $this->pay($paid)->assertStatus(409)->assertJsonPath('reason', 'not_awaiting_payment');
        $this->pay($expired)->assertStatus(409)->assertJsonPath('reason', 'payment_expired')
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'مهلت پرداخت'));

        $this->gateway->assertNothingStarted();
    }

    public function test_an_unreachable_gateway_is_a_503_in_persian(): void
    {
        $this->gateway->failToStart();

        $this->pay($this->order())
            ->assertStatus(503)
            ->assertJsonPath('reason', 'gateway_unavailable')
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'درگاه پرداخت'));
    }

    public function test_pay_is_limited_per_user(): void
    {
        config(['payment.start_per_minute' => 2]);
        $order = $this->order();

        $this->pay($order)->assertOk();
        $this->pay($order)->assertOk();
        $this->pay($order)->assertTooManyRequests();
        $this->assertSame(2, $order->payments()->count());
    }

    public function test_the_callback_completes_the_payment_and_sends_the_customer_to_the_result_page(): void
    {
        $order = $this->order();
        $this->pay($order)->assertOk();
        $payment = $order->payments()->sole();

        foreach (['get', 'post'] as $method) {
            $this->app['auth']->forgetGuards();
            $this->{$method}("/payments/callback/{$payment->token}", ['Status' => 'OK'])
                ->assertStatus(303)
                ->assertRedirect('/payment-result.html?order='.$order->order_number);
        }

        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertCount(1, $this->gateway->verified(), 'GET then POST: verified once');
    }

    public function test_the_result_never_travels_in_the_address(): void
    {
        $order = $this->order();
        $this->pay($order);
        $payment = $order->payments()->sole();
        $this->gateway->willFail();

        $location = $this->get("/payments/callback/{$payment->token}?Status=OK")->headers->get('Location');

        $this->assertStringNotContainsString('status', strtolower(parse_url($location, PHP_URL_QUERY)));
        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status, 'Status=OK from the address changed nothing');
    }

    /** A POST from the bank's site carries no cookies (SameSite=Lax): a new session cookie in the answer would sign the customer out. */
    public function test_the_callback_never_replaces_the_customers_session(): void
    {
        $order = $this->order();
        $this->pay($order);
        $token = $order->payments()->sole()->token;

        foreach (['get', 'post'] as $method) {
            $this->assertSame([], $this->{$method}("/payments/callback/{$token}")->assertStatus(303)->headers->getCookies());
        }
    }

    public function test_an_unknown_or_malformed_token_is_a_404(): void
    {
        $order = $this->order();
        $this->pay($order);
        $payment = $order->payments()->sole();

        $this->get('/payments/callback/'.str_repeat('a', 40))->assertNotFound();
        $this->get('/payments/callback/'.$payment->id)->assertNotFound(); // the sequential id is not the address
        $this->get('/payments/callback/'.substr($payment->token, 0, 39).'!')->assertNotFound();

        $this->gateway->assertNotVerified();
    }

    public function test_only_short_scalar_callback_fields_reach_the_gateway(): void
    {
        $order = $this->order();
        $this->pay($order);
        $payment = $order->payments()->sole();

        $this->post("/payments/callback/{$payment->token}", [
            'Authority' => 'FAKE000001',
            'Status' => 'OK',
            'nested' => ['x' => 'y'],
            'huge' => str_repeat('a', 501),
        ]);

        $this->assertSame(['Authority' => 'FAKE000001', 'Status' => 'OK'], $this->gateway->verified()[0]->callbackData);
    }

    public function test_the_callback_is_limited_per_ip(): void
    {
        config(['payment.callback_per_minute' => 2]);
        $order = $this->order();
        $this->pay($order);
        $token = $order->payments()->sole()->token;

        $this->get("/payments/callback/{$token}")->assertStatus(303);
        $this->get("/payments/callback/{$token}")->assertStatus(303);
        $this->get("/payments/callback/{$token}")->assertTooManyRequests();
    }

    public function test_the_order_shows_its_payment_state_to_its_owner(): void
    {
        $this->freezeSecond();
        $order = $this->order();

        $this->actingAs($this->customer, 'sanctum')->getJson("/api/v1/orders/{$order->order_number}")
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_payment')
            ->assertJsonPath('data.can_pay', true)
            ->assertJsonPath('data.payment_expires_at', now()->addMinutes(15)->toIso8601String())
            ->assertJsonPath('data.payment_seconds_left', 900)
            ->assertJsonPath('data.paid_at', null)
            ->assertJsonPath('data.last_payment', null);

        $this->gateway->willCancel();
        $this->pay($order);
        $this->get('/payments/callback/'.$order->payments()->sole()->token);

        $this->actingAs($this->customer, 'sanctum')->getJson("/api/v1/orders/{$order->order_number}")
            ->assertJsonPath('data.can_pay', true)
            ->assertJsonPath('data.last_payment.status', 'cancelled')
            ->assertJsonPath('data.last_payment.message', PaymentStatus::Cancelled->customerMessage())
            ->assertJsonMissingPath('data.last_payment.authority')
            ->assertJsonMissingPath('data.last_payment.card_pan');

        $this->gateway->willSucceed('REF-42');
        $this->pay($order);
        $this->get('/payments/callback/'.Payment::query()->latest('id')->first()->token);

        $this->actingAs($this->customer, 'sanctum')->getJson("/api/v1/orders/{$order->order_number}")
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.can_pay', false)
            ->assertJsonPath('data.payment_expires_at', null)
            ->assertJsonPath('data.payment_seconds_left', null)
            ->assertJsonPath('data.paid_at', now()->toIso8601String())
            ->assertJsonPath('data.last_payment.status', 'succeeded')
            ->assertJsonPath('data.last_payment.ref_id', 'REF-42');
    }

    public function test_the_expiry_task_runs_every_minute(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('baiku:expire-payments')->assertSuccessful();

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command, 'baiku:expire-payments'));
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
