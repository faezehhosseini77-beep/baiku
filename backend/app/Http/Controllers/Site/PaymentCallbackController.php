<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payments\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where the bank sends the customer back (stage 10-3). The attempt is completed (verified
 * with the gateway, once) and the customer goes to the result page, which reads the order's
 * status from the API as its owner: nothing about the result is put in the address.
 */
class PaymentCallbackController extends Controller
{
    private const MAX_FIELDS = 20;

    private const MAX_LENGTH = 500;

    public function __invoke(Request $request, Payment $payment, PaymentService $payments): RedirectResponse
    {
        $payment = $payments->complete($payment, $this->callbackData($request));

        return redirect()->to('/payment-result.html?order='.urlencode($payment->order->order_number), 303);
    }

    /**
     * The gateway's own fields (its id and status), short scalars only. Untrusted: they are
     * only handed to the driver, which asks the gateway itself.
     *
     * @return array<string, string>
     */
    private function callbackData(Request $request): array
    {
        $data = [];

        foreach ($request->all() as $key => $value) {
            if (count($data) >= self::MAX_FIELDS) {
                break;
            }
            if (is_string($key) && is_scalar($value) && strlen((string) $value) <= self::MAX_LENGTH) {
                $data[$key] = (string) $value;
            }
        }

        return $data;
    }
}
