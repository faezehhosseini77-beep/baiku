<?php

namespace Tests\Feature\Payments;

use App\Services\Payments\FakePaymentGateway;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentOutcome;
use App\Services\Payments\PaymentRequest;
use App\Services\Payments\PaymentVerification;
use App\Services\Payments\SandboxPaymentGateway;
use App\Services\Sms\FakeSmsSender;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

class PaymentGatewayBindingTest extends TestCase
{
    private function fresh(): PaymentGateway
    {
        $this->app->forgetInstance(PaymentGateway::class);

        return app(PaymentGateway::class);
    }

    public function test_tests_use_the_fake_driver_and_get_one_instance(): void
    {
        $this->assertSame('fake', config('payment.driver'), 'phpunit.xml forces PAYMENT_DRIVER=fake');
        $this->assertInstanceOf(FakePaymentGateway::class, app(PaymentGateway::class));
        $this->assertSame(app(PaymentGateway::class), app(PaymentGateway::class));
    }

    public function test_the_driver_comes_from_config(): void
    {
        config(['payment.driver' => 'sandbox']);
        $this->assertInstanceOf(SandboxPaymentGateway::class, $this->fresh());
    }

    public function test_an_unknown_or_wrong_driver_is_refused(): void
    {
        foreach (['carrier-pigeon' => null, '' => null, 'not-a-gateway' => FakeSmsSender::class] as $driver => $class) {
            config(['payment.driver' => $driver, 'payment.drivers.not-a-gateway' => $class]);

            try {
                $this->fresh();
                $this->fail("driver [{$driver}] was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString("Unknown payment driver [{$driver}]", $e->getMessage());
            }
        }
    }

    public function test_the_defaults(): void
    {
        $config = require base_path('config/payment.php');
        $this->assertSame(15, $config['hold_minutes']);
        $this->assertSame(['sandbox', 'fake'], $config['development_drivers']);
        $this->assertGreaterThan($config['hold_minutes'], $config['sandbox']['ttl_minutes'], 'the pretend bank outlives the hold');
    }

    /* ---------- the fake, which later stages rely on ---------- */

    private function request(int $amount = 500_000, string $reference = 'pay-1'): PaymentRequest
    {
        return new PaymentRequest($reference, $amount, 'https://baiku-shop.ir/payments/callback/1', 'سفارش');
    }

    public function test_the_fake_succeeds_by_default_and_checks_amount_and_reference(): void
    {
        $fake = new FakePaymentGateway;
        $authority = $fake->start($this->request())->authority;

        $ok = $fake->verify(new PaymentVerification($authority, 'pay-1', 500_000));
        $this->assertSame(['FAKE-REF-1', '6219-86**-****-0000'], [$ok->refId, $ok->cardPan]);

        $this->assertSame('amount_mismatch', $fake->verify(new PaymentVerification($authority, 'pay-1', 1))->reason);
        $this->assertSame('reference_mismatch', $fake->verify(new PaymentVerification($authority, 'pay-2', 500_000))->reason);
        $this->assertSame('unknown_authority', $fake->verify(new PaymentVerification('FAKE999999', 'pay-1', 500_000))->reason);
        $this->assertCount(4, $fake->verified());
    }

    public function test_the_fake_can_fail_cancel_or_break(): void
    {
        $fake = new FakePaymentGateway;
        $authority = $fake->start($this->request())->authority;
        $verify = fn () => $fake->verify(new PaymentVerification($authority, 'pay-1', 500_000));

        $this->assertSame(PaymentOutcome::Failed, $fake->willFail('insufficient_funds')->verify(new PaymentVerification($authority, 'pay-1', 500_000))->outcome);
        $this->assertSame('insufficient_funds', $verify()->reason);
        $this->assertSame(PaymentOutcome::Cancelled, $fake->willCancel()->verify(new PaymentVerification($authority, 'pay-1', 500_000))->outcome);
        $this->assertSame('REF-9', $fake->willSucceed('REF-9')->verify(new PaymentVerification($authority, 'pay-1', 500_000))->refId);

        $fake->failToVerify();
        $this->expectException(PaymentGatewayException::class);
        $verify();
    }

    public function test_the_fake_can_refuse_to_start_and_records_starts(): void
    {
        $fake = new FakePaymentGateway;
        $fake->assertNothingStarted();
        $fake->assertNotVerified();

        $first = $fake->start($this->request(100))->authority;
        $second = $fake->start($this->request(200, 'pay-2'))->authority;
        $this->assertSame(['FAKE000001', 'FAKE000002'], [$first, $second]);
        $fake->assertStarted(fn (PaymentRequest $r) => $r->amount === 200);
        $fake->assertStarted(times: 2);

        try {
            $fake->assertStarted(fn (PaymentRequest $r) => $r->amount === 999);
            $this->fail('assertStarted passed for nothing');
        } catch (AssertionFailedError) {
            $this->addToAssertionCount(1);
        }

        $fake->failToStart();
        $this->expectException(PaymentGatewayException::class);
        $fake->start($this->request());
    }
}
