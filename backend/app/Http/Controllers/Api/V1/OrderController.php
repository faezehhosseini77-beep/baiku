<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentMethod;
use App\Enums\ShippingMethod;
use App\Enums\ShippingZone;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OrderIndexRequest;
use App\Http\Requests\Api\V1\OrderShowRequest;
use App\Http\Requests\Api\V1\PlaceOrderRequest;
use App\Http\Resources\Cart\CartQuoteResource;
use App\Http\Resources\Orders\OrderListResource;
use App\Http\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Services\Cart\CartQuoter;
use App\Services\Orders\OrderConflict;
use App\Services\Orders\OrderPlacer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    private const PER_PAGE = 10;

    /**
     * Checkout. 201 with the new order; 200 with the same order when the Idempotency-Key
     * was already used by this user; 409 with a fresh quote when the cart or its total changed.
     */
    public function store(PlaceOrderRequest $request, OrderPlacer $placer, CartQuoter $quoter): JsonResponse
    {
        Gate::authorize('create', Order::class);

        $address = $request->address();
        $shippingMethod = $request->enum('shipping_method', ShippingMethod::class);

        try {
            $placed = $placer->place(
                $request->user(),
                $request->validated('idempotency_key'),
                $request->lines(),
                (int) $request->validated('expected_total'),
                $address,
                $request->enum('payment_method', PaymentMethod::class),
                $shippingMethod,
            );
        } catch (OrderConflict $conflict) {
            // Priced again after the rollback, from committed data: what the cart should show now.
            return response()->json([
                'message' => $conflict->getMessage(),
                'reason' => $conflict->reason,
                'quote' => CartQuoteResource::make(
                    $quoter->quote($request->lines(), ShippingZone::of($address['province'], $address['city']), $shippingMethod),
                )->resolve($request),
            ], 409);
        }

        return OrderResource::make($placed->order->load('items')->loadCount('items'))
            ->response()
            ->setStatusCode($placed->created ? 201 : 200);
    }

    /**
     * The signed-in user's orders, newest first.
     */
    public function index(OrderIndexRequest $request): AnonymousResourceCollection
    {
        return OrderListResource::collection(
            $request->user()->orders()
                ->withCount('items')
                ->orderByDesc('placed_at')
                ->orderByDesc('id')
                ->paginate(self::PER_PAGE),
        );
    }

    /**
     * One of the user's own orders. Another user's order number is a 404, like a missing one.
     */
    public function show(OrderShowRequest $request, string $orderNumber): OrderResource
    {
        $order = $request->user()->orders()->where('order_number', $orderNumber)->withCount('items')->with(['items', 'latestPayment'])->first();

        abort_if($order === null, 404, 'Order not found.');
        Gate::authorize('view', $order);

        return OrderResource::make($order);
    }
}
