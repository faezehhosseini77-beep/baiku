<?php

namespace App\Services\Payments;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A pretend bank for development and the browser checks (stage 10-1). start() sends the
 * customer to our own page /payments/sandbox/{authority} (stage 10-4), where three buttons
 * call complete() with paid, failed or cancelled. verify() then answers like a real gateway:
 * from the server-side state only, never from the callback URL.
 *
 * Refused in production (start and complete throw), and baiku:check-production fails while
 * PAYMENT_DRIVER is sandbox. No money moves, nothing leaves the server.
 */
class SandboxPaymentGateway implements PaymentGateway
{
    public const OUTCOMES = ['paid', 'failed', 'cancelled'];

    public function __construct(private readonly Cache $cache) {}

    public function start(PaymentRequest $request): PaymentRedirect
    {
        $this->refuseInProduction();

        $authority = 'SBX'.Str::random(32);

        $this->cache->put($this->key($authority), [
            'reference' => $request->reference,
            'amount_rial' => Rial::fromToman($request->amount),
            'callback_url' => $request->callbackUrl,
            'description' => $request->description,
            'outcome' => null,
            'ref_id' => null,
        ], now()->addMinutes($this->ttlMinutes()));

        return new PaymentRedirect($authority, URL::to('/payments/sandbox/'.$authority));
    }

    public function verify(PaymentVerification $verification): PaymentResult
    {
        $state = $this->find($verification->authority);

        if ($state === null) {
            return PaymentResult::failed('unknown_authority');
        }

        if ($state['reference'] !== $verification->reference) {
            return PaymentResult::failed('reference_mismatch');
        }

        if ($state['amount_rial'] !== Rial::fromToman($verification->amount)) {
            return PaymentResult::failed('amount_mismatch');
        }

        return match ($state['outcome']) {
            'paid' => PaymentResult::succeeded((string) $state['ref_id'], '6037-99**-****-1234'),
            'cancelled' => PaymentResult::cancelled(),
            'failed' => PaymentResult::failed('declined'),
            default => PaymentResult::failed('not_paid'), // back on the callback without choosing
        };
    }

    /**
     * The pretend bank page's buttons. The first choice is final, like a real bank.
     *
     * @return string the callback URL to send the customer back to
     */
    public function complete(string $authority, string $outcome): string
    {
        $this->refuseInProduction();

        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException("Unknown sandbox outcome [{$outcome}].");
        }

        $state = $this->find($authority) ?? throw new PaymentGatewayException('Unknown or expired sandbox payment.');

        if ($state['outcome'] === null) {
            $state['outcome'] = $outcome;
            $state['ref_id'] = $outcome === 'paid' ? 'SBX-'.random_int(100_000_000, 999_999_999) : null;
            $this->cache->put($this->key($authority), $state, now()->addMinutes($this->ttlMinutes()));
        }

        return $state['callback_url'];
    }

    /**
     * What the pretend bank page shows (amount in rial, description), or null.
     *
     * @return array{reference: string, amount_rial: int, callback_url: string, description: string, outcome: ?string, ref_id: ?string}|null
     */
    public function find(string $authority): ?array
    {
        if (preg_match('/^SBX[A-Za-z0-9]{32}\z/', $authority) !== 1) {
            return null;
        }

        $state = $this->cache->get($this->key($authority));

        return is_array($state) ? $state : null;
    }

    private function key(string $authority): string
    {
        return 'payment-sandbox:'.$authority;
    }

    private function ttlMinutes(): int
    {
        return max(1, (int) config('payment.sandbox.ttl_minutes'));
    }

    private function refuseInProduction(): void
    {
        if (app()->isProduction()) {
            throw new PaymentGatewayException('The sandbox payment gateway is not available in production.');
        }
    }
}
