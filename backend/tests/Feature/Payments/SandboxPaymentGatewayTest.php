<?php

namespace Tests\Feature\Payments;

use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentOutcome;
use App\Services\Payments\PaymentRequest;
use App\Services\Payments\PaymentVerification;
use App\Services\Payments\SandboxPaymentGateway;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Tests\TestCase;

class SandboxPaymentGatewayTest extends TestCase
{
    private SandboxPaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->gateway = $this->app->make(SandboxPaymentGateway::class);
    }

    private function start(int $amount = 1_850_000, string $reference = 'pay-7'): string
    {
        return $this->gateway->start(new PaymentRequest($reference, $amount, 'http://127.0.0.1:8000/payments/callback/7', 'سفارش BK-1'))->authority;
    }

    private function verify(string $authority, int $amount = 1_850_000, string $reference = 'pay-7', array $callback = [])
    {
        return $this->gateway->verify(new PaymentVerification($authority, $reference, $amount, $callback));
    }

    public function test_start_sends_the_customer_to_our_own_pretend_bank_page_and_remembers_the_amount_in_rial(): void
    {
        $redirect = $this->gateway->start(new PaymentRequest('pay-7', 1_850_000, 'http://127.0.0.1:8000/payments/callback/7', 'سفارش BK-1'));

        $this->assertMatchesRegularExpression('/^SBX[A-Za-z0-9]{32}\z/', $redirect->authority);
        $this->assertSame(url('/payments/sandbox/'.$redirect->authority), $redirect->url, 'same host as the request');
        $this->assertStringEndsWith('/payments/sandbox/'.$redirect->authority, $redirect->url);
        $this->assertSame('GET', $redirect->method);

        $state = $this->gateway->find($redirect->authority);
        $this->assertSame(18_500_000, $state['amount_rial']);
        $this->assertSame('pay-7', $state['reference']);
        $this->assertSame('سفارش BK-1', $state['description']);
        $this->assertNull($state['outcome']);

        $this->assertNotSame($redirect->authority, $this->start(), 'a new authority every time');
    }

    public function test_paid_verifies_as_succeeded_with_a_tracking_code_and_a_masked_card_every_time(): void
    {
        $authority = $this->start();
        $this->assertSame('http://127.0.0.1:8000/payments/callback/7', $this->gateway->complete($authority, 'paid'));

        $first = $this->verify($authority);
        $this->assertSame(PaymentOutcome::Succeeded, $first->outcome);
        $this->assertMatchesRegularExpression('/^SBX-\d{9}\z/', $first->refId);
        $this->assertSame('6037-99**-****-1234', $first->cardPan);

        $again = $this->verify($authority);
        $this->assertSame($first->refId, $again->refId, 'a repeat verify gives the same answer');
    }

    public function test_failed_cancelled_and_not_chosen(): void
    {
        $failed = $this->start();
        $this->gateway->complete($failed, 'failed');
        $this->assertSame([PaymentOutcome::Failed, 'declined'], [$this->verify($failed)->outcome, $this->verify($failed)->reason]);

        $cancelled = $this->start();
        $this->gateway->complete($cancelled, 'cancelled');
        $this->assertSame(PaymentOutcome::Cancelled, $this->verify($cancelled)->outcome);

        $untouched = $this->start();
        $this->assertSame([PaymentOutcome::Failed, 'not_paid'], [$this->verify($untouched)->outcome, $this->verify($untouched)->reason]);
    }

    public function test_the_callback_data_is_never_trusted(): void
    {
        $authority = $this->start();
        $result = $this->verify($authority, callback: ['Status' => 'OK', 'RefID' => 'FORGED', 'outcome' => 'paid']);

        $this->assertSame(PaymentOutcome::Failed, $result->outcome);
        $this->assertNull($result->refId);
    }

    public function test_the_first_choice_is_final(): void
    {
        $authority = $this->start();
        $this->gateway->complete($authority, 'cancelled');
        $this->gateway->complete($authority, 'paid'); // pressing back and choosing again

        $this->assertSame(PaymentOutcome::Cancelled, $this->verify($authority)->outcome);
    }

    public function test_a_different_amount_or_reference_or_unknown_authority_fails(): void
    {
        $authority = $this->start();
        $this->gateway->complete($authority, 'paid');

        $this->assertSame('amount_mismatch', $this->verify($authority, amount: 1_849_999)->reason);
        $this->assertSame('reference_mismatch', $this->verify($authority, reference: 'pay-8')->reason);
        $this->assertSame('unknown_authority', $this->verify('SBX'.str_repeat('a', 32))->reason);
        $this->assertSame('unknown_authority', $this->verify('../../etc')->reason);
        $this->assertNull($this->gateway->find('SBX'.str_repeat('a', 31).'!'));
    }

    public function test_only_authorities_in_the_sandbox_format_are_looked_up(): void
    {
        // Something else in the cache under a key the format would never produce.
        $state = ['reference' => 'pay-7', 'amount_rial' => 18_500_000, 'callback_url' => 'x', 'description' => 'x', 'outcome' => 'paid', 'ref_id' => 'R'];
        Cache::put('payment-sandbox:other-thing', $state, 60);
        Cache::put('payment-sandbox:SBX'.str_repeat('c', 32)."\n", $state, 60);

        $this->assertNull($this->gateway->find('other-thing'));
        $this->assertNull($this->gateway->find('SBX'.str_repeat('c', 32)."\n"));
        $this->assertSame('unknown_authority', $this->verify('other-thing')->reason);
    }

    public function test_the_pretend_bank_forgets_a_payment_after_its_ttl(): void
    {
        config(['payment.sandbox.ttl_minutes' => 60]);
        $authority = $this->start();

        $this->travel(59)->minutes();
        $this->assertNotNull($this->gateway->find($authority));

        $this->travel(2)->minutes();
        $this->assertNull($this->gateway->find($authority));
        $this->assertSame('unknown_authority', $this->verify($authority)->reason);
    }

    public function test_complete_refuses_unknown_outcomes_and_payments(): void
    {
        $authority = $this->start();

        try {
            $this->gateway->complete($authority, 'refunded');
            $this->fail('accepted an unknown outcome');
        } catch (InvalidArgumentException) {
            $this->assertNull($this->gateway->find($authority)['outcome']);
        }

        $this->expectException(PaymentGatewayException::class);
        $this->gateway->complete('SBX'.str_repeat('b', 32), 'paid');
    }

    public function test_it_is_refused_in_production(): void
    {
        $authority = $this->start();
        $this->app->detectEnvironment(fn () => 'production');

        foreach ([fn () => $this->start(), fn () => $this->gateway->complete($authority, 'paid')] as $call) {
            try {
                $call();
                $this->fail('the sandbox worked in production');
            } catch (PaymentGatewayException $e) {
                $this->assertStringContainsString('not available in production', $e->getMessage());
            }
        }

        $this->assertNull(Cache::get('payment-sandbox:'.$authority)['outcome']);
    }
}
