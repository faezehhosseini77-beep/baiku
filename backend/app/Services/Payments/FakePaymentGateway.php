<?php

namespace App\Services\Payments;

use Closure;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * Payments in memory for tests (PAYMENT_DRIVER=fake in phpunit.xml). By default every payment
 * succeeds; willFail(), willCancel(), failToStart() and failToVerify() change what happens next.
 * Like a real gateway it checks the amount and reference it was started with.
 */
class FakePaymentGateway implements PaymentGateway
{
    /** @var array<string, PaymentRequest> started payments by authority */
    private array $started = [];

    /** @var list<PaymentVerification> */
    private array $verified = [];

    private PaymentResult $next;

    private ?Throwable $startError = null;

    private ?Throwable $verifyError = null;

    private int $count = 0;

    public function __construct()
    {
        $this->willSucceed();
    }

    public function start(PaymentRequest $request): PaymentRedirect
    {
        if ($this->startError !== null) {
            throw $this->startError;
        }

        $authority = 'FAKE'.str_pad((string) ++$this->count, 6, '0', STR_PAD_LEFT);
        $this->started[$authority] = $request;

        return new PaymentRedirect($authority, 'https://fake-gateway.test/pay/'.$authority);
    }

    public function verify(PaymentVerification $verification): PaymentResult
    {
        $this->verified[] = $verification;

        if ($this->verifyError !== null) {
            throw $this->verifyError;
        }

        $request = $this->started[$verification->authority] ?? null;

        if ($request === null) {
            return PaymentResult::failed('unknown_authority');
        }

        if ($request->reference !== $verification->reference) {
            return PaymentResult::failed('reference_mismatch');
        }

        if ($request->amount !== $verification->amount) {
            return PaymentResult::failed('amount_mismatch');
        }

        return $this->next;
    }

    public function willSucceed(string $refId = 'FAKE-REF-1', ?string $cardPan = '6219-86**-****-0000'): static
    {
        $this->next = PaymentResult::succeeded($refId, $cardPan);

        return $this;
    }

    public function willFail(string $reason = 'declined'): static
    {
        $this->next = PaymentResult::failed($reason);

        return $this;
    }

    public function willCancel(): static
    {
        $this->next = PaymentResult::cancelled();

        return $this;
    }

    public function failToStart(?Throwable $error = null): static
    {
        $this->startError = $error ?? new PaymentGatewayException('Fake gateway is down.');

        return $this;
    }

    public function failToVerify(?Throwable $error = null): static
    {
        $this->verifyError = $error ?? new PaymentGatewayException('Fake gateway timed out.');

        return $this;
    }

    /** @return array<string, PaymentRequest> */
    public function started(): array
    {
        return $this->started;
    }

    /** @return list<PaymentVerification> */
    public function verified(): array
    {
        return $this->verified;
    }

    /**
     * @param  (Closure(PaymentRequest): bool)|null  $matches
     */
    public function assertStarted(?Closure $matches = null, int $times = 1): void
    {
        $found = array_filter($this->started, fn (PaymentRequest $request) => $matches === null || $matches($request));
        Assert::assertCount($times, $found, "Expected {$times} payment(s) started, found ".count($found).'.');
    }

    public function assertNothingStarted(): void
    {
        Assert::assertSame([], $this->started, 'Expected no payment to be started.');
    }

    public function assertNotVerified(): void
    {
        Assert::assertSame([], $this->verified, 'Expected no payment to be verified.');
    }
}
