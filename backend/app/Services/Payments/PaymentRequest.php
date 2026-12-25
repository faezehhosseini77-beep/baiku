<?php

namespace App\Services\Payments;

use InvalidArgumentException;

/**
 * What a gateway needs to start a payment. reference is our own id for this payment attempt
 * (it comes back in verify); amount is in toman.
 */
final readonly class PaymentRequest
{
    public const MAX_REFERENCE = 64;

    public function __construct(
        public string $reference,
        public int $amount,
        public string $callbackUrl,
        public string $description,
        public ?string $mobile = null,
    ) {
        if ($reference === '' || strlen($reference) > self::MAX_REFERENCE || preg_match('/^[A-Za-z0-9_-]+\z/', $reference) !== 1) {
            throw new InvalidArgumentException('A payment reference is 1-64 letters, digits, "-" or "_".');
        }

        if ($amount < 1) {
            throw new InvalidArgumentException('A payment amount is at least 1 toman.');
        }

        $scheme = strtolower((string) parse_url($callbackUrl, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https'], true) || parse_url($callbackUrl, PHP_URL_HOST) === null) {
            throw new InvalidArgumentException('The callback URL must be an absolute http(s) URL.');
        }
    }
}
