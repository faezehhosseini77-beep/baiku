<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OrderShowRequest;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentNotAllowed;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class PaymentController extends Controller
{
    /**
     * POST /api/v1/orders/{order_number}/pay: starts an attempt and returns where to send the
     * customer ({url, method, fields}). 409 when the order is not awaiting payment or its hold
     * has run out; 503 when the gateway cannot be reached. Another user's order is a 404.
     */
    public function start(OrderShowRequest $request, string $orderNumber, PaymentService $payments): JsonResponse
    {
        $order = $request->user()->orders()->where('order_number', $orderNumber)->first();

        abort_if($order === null, 404, 'Order not found.');
        Gate::authorize('view', $order);

        try {
            $redirect = $payments->start($order);
        } catch (PaymentNotAllowed $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        } catch (PaymentGatewayException) {
            return response()->json([
                'message' => 'اتصال به درگاه پرداخت برقرار نشد. چند دقیقه بعد دوباره تلاش کنید.',
                'reason' => 'gateway_unavailable',
            ], 503);
        }

        return response()->json(['data' => [
            'url' => $redirect->url,
            'method' => $redirect->method,
            'fields' => (object) $redirect->fields,
        ]]);
    }
}
