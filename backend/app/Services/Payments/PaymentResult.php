<?php

namespace App\Services\Payments;

/**
 * The gateway's answer to verify(). refId is the bank's tracking code (shown to the customer
 * and staff); cardPan is the card number as the gateway masks it, never a full number.
 * reason is a short machine code for logs, never shown as is.
 */
final readonly class PaymentResult
{
    private function __construct(
        public PaymentOutcome $outcome,
        public ?string $refId = null,
        public ?string $cardPan = null,
        public ?string $reason = null,
    ) {}

    public static function succeeded(string $refId, ?string $cardPan = null): self
    {
        return new self(PaymentOutcome::Succeeded, $refId, $cardPan);
    }

    public static function failed(string $reason): self
    {
        return new self(PaymentOutcome::Failed, reason: $reason);
    }

    public static function cancelled(): self
    {
        return new self(PaymentOutcome::Cancelled, reason: 'cancelled');
    }

    public function isSuccessful(): bool
    {
        return $this->outcome === PaymentOutcome::Succeeded;
    }
}
