<?php

namespace App\Services\Payments;

/**
 * What we know when the customer comes back: the authority and amount we stored at start
 * (trusted), and whatever the gateway put in the callback request (not trusted: only a hint,
 * for example that the customer pressed cancel).
 */
final readonly class PaymentVerification
{
    /**
     * @param  array<string, mixed>  $callbackData  the callback's query or form fields
     */
    public function __construct(
        public string $authority,
        public string $reference,
        public int $amount,
        public array $callbackData = [],
    ) {}
}
