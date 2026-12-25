<?php

namespace App\Services\Payments;

use InvalidArgumentException;

/**
 * Where to send the customer to pay. authority is the gateway's token for this payment (kept
 * with the payment and sent back to verify). Most gateways use a GET redirect; some want a
 * form POST with fields.
 */
final readonly class PaymentRedirect
{
    /**
     * @param  array<string, string>  $fields  form fields for a POST redirect
     */
    public function __construct(
        public string $authority,
        public string $url,
        public string $method = 'GET',
        public array $fields = [],
    ) {
        if ($authority === '') {
            throw new InvalidArgumentException('A gateway authority cannot be empty.');
        }

        if (! in_array($method, ['GET', 'POST'], true)) {
            throw new InvalidArgumentException('A payment redirect is GET or POST.');
        }

        if (! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) || parse_url($url, PHP_URL_HOST) === null) {
            throw new InvalidArgumentException('A payment redirect URL must be http(s).');
        }
    }
}
