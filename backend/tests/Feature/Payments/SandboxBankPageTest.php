<?php

namespace Tests\Feature\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The pretend bank (stage 10-4), from the order to the bank page and back through the callback. */
class SandboxBankPageTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        config(['payment.driver' => 'sandbox', 'cache.default' => 'array']);
        $this->app->forgetInstance(PaymentGateway::class);
        $this->order = Order::factory()->withLines([[ProductVariant::factory()->create(['price' => 270_000]), 1]])->create();
    }

    private function bankUrl(): string
    {
        return app(PaymentService::class)->start($this->order)->url;
    }

    public function test_the_page_shows_the_amount_and_says_it_is_not_a_real_bank(): void
    {
        $response = $this->get($this->bankUrl())->assertOk()
            ->assertSee('بانک واقعی نیست')
            ->assertSee($this->order->order_number)
            ->assertSee('۲٬۷۰۰٬۰۰۰ ریال')
            ->assertSee('۲۷۰٬۰۰۰ تومان')
            ->assertSeeInOrder(['پرداخت موفق', 'پرداخت ناموفق', 'انصراف از پرداخت']);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('<input type="text"', (string) $response->getContent(), 'no card fields');
    }

    /** @return array<string, array{string, PaymentStatus, OrderStatus}> */
    public static function outcomes(): array
    {
        return [
            'paid' => ['paid', PaymentStatus::Succeeded, OrderStatus::Pending],
            'failed' => ['failed', PaymentStatus::Failed, OrderStatus::AwaitingPayment],
            'cancelled' => ['cancelled', PaymentStatus::Cancelled, OrderStatus::AwaitingPayment],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_each_button_goes_back_through_the_callback(string $outcome, PaymentStatus $payment, OrderStatus $order): void
    {
        $bank = $this->bankUrl();
        $attempt = $this->order->payments()->sole();

        $this->post($bank, ['outcome' => $outcome])
            ->assertStatus(303)
            ->assertRedirect(route('payments.callback', $attempt));
        $this->assertSame(PaymentStatus::Pending, $attempt->fresh()->status, 'the button alone changes nothing');

        $this->get(route('payments.callback', $attempt))->assertRedirect('/payment-result.html?order='.$this->order->order_number);
        $this->assertSame($payment, $attempt->fresh()->status);
        $this->assertSame($order, $this->order->fresh()->status);
    }

    public function test_the_first_choice_is_final(): void
    {
        $bank = $this->bankUrl();
        $this->post($bank, ['outcome' => 'failed']);

        $this->get($bank)->assertOk()->assertSee('قبلاً انتخاب شده')->assertDontSee('پرداخت موفق');
        $this->post($bank, ['outcome' => 'paid'])->assertStatus(303);

        $this->get(route('payments.callback', $this->order->payments()->sole()));
        $this->assertSame(OrderStatus::AwaitingPayment, $this->order->fresh()->status);
    }

    public function test_an_unknown_outcome_is_refused(): void
    {
        $bank = $this->bankUrl();

        $this->postJson($bank, ['outcome' => 'refunded'])->assertUnprocessable();
        $this->postJson($bank)->assertUnprocessable();
        $this->get($bank)->assertSee('پرداخت موفق');
    }

    public function test_an_unknown_payment_is_a_404(): void
    {
        foreach (['SBX'.str_repeat('a', 32), 'SBX123', 'x'] as $authority) {
            $this->get("/payments/sandbox/{$authority}")->assertNotFound();
            $this->post("/payments/sandbox/{$authority}", ['outcome' => 'paid'])->assertNotFound();
        }
    }

    public function test_the_page_does_not_exist_in_production_or_with_another_driver(): void
    {
        $bank = $this->bankUrl();

        config(['payment.driver' => 'fake']);
        $this->get($bank)->assertNotFound();
        $this->post($bank, ['outcome' => 'paid'])->assertNotFound();

        config(['payment.driver' => 'sandbox']);
        $this->app->detectEnvironment(fn () => 'production');
        config(['app.url' => 'http://localhost']);
        $this->get(str_replace('http://', 'https://', $bank))->assertNotFound();
        $this->withoutMiddleware()->post(str_replace('http://', 'https://', $bank), ['outcome' => 'paid'])->assertNotFound();

        $this->app->detectEnvironment(fn () => 'testing');
        $this->get($bank)->assertOk()->assertSee('پرداخت موفق');
    }
}
