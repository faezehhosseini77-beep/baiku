<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\SandboxPaymentGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The pretend bank page of the sandbox driver (stage 10-4): three buttons, no card fields.
 * Exists only while PAYMENT_DRIVER is sandbox and never in production; otherwise a 404.
 * The choice is kept on the server by the driver; the callback address says nothing about it.
 */
class SandboxBankController extends Controller
{
    public function show(string $authority): Response
    {
        $payment = $this->gateway()->find($authority);
        abort_if($payment === null, 404);

        return response()->view('payments.sandbox', [
            'authority' => $authority,
            'payment' => $payment,
            'toman' => intdiv($payment['amount_rial'], 10),
        ])->header('Cache-Control', 'no-store');
    }

    public function choose(Request $request, string $authority): RedirectResponse
    {
        $gateway = $this->gateway();
        abort_if($gateway->find($authority) === null, 404);

        $outcome = $request->validate([
            'outcome' => ['required', 'string', Rule::in(SandboxPaymentGateway::OUTCOMES)],
        ])['outcome'];

        return redirect()->away($gateway->complete($authority, $outcome), 303);
    }

    private function gateway(): SandboxPaymentGateway
    {
        abort_if(app()->isProduction() || config('payment.driver') !== 'sandbox', 404);

        $gateway = app(PaymentGateway::class);
        abort_unless($gateway instanceof SandboxPaymentGateway, 404);

        return $gateway;
    }
}
