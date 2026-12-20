<?php

namespace App\Services\Payments;

/**
 * An online payment gateway (stage 10-1). Like SmsSender, one is bound per application,
 * chosen by PAYMENT_DRIVER (config/payment.php):
 *
 * 1. start(): register the payment with the gateway and get where to send the customer.
 * 2. The customer pays (or not) on the gateway's page and is sent back to our callback.
 * 3. verify(): ask the gateway, server to server, what really happened. What the callback
 *    URL says is never trusted on its own.
 *
 * Amounts are in toman everywhere in BAIKU; a driver converts to whatever its gateway wants
 * (Iranian gateways mostly take rial, see Rial).
 */
interface PaymentGateway
{
    /**
     * @throws PaymentGatewayException when the gateway refuses or cannot be reached
     */
    public function start(PaymentRequest $request): PaymentRedirect;

    /**
     * Must be safe to call more than once for the same payment: a repeat gives the same
     * result (real gateways answer "already verified").
     *
     * @throws PaymentGatewayException when the gateway cannot be reached (the result is unknown)
     */
    public function verify(PaymentVerification $verification): PaymentResult;
}
