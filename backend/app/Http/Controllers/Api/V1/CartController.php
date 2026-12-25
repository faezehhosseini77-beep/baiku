<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CartQuoteRequest;
use App\Http\Resources\Cart\CartQuoteResource;
use App\Services\Cart\CartQuoter;

class CartController extends Controller
{
    /**
     * Current prices, availability and totals for the browser's cart (architecture B-6-2).
     * Public: the cart lives in the browser and needs no sign-in until checkout.
     */
    public function quote(CartQuoteRequest $request, CartQuoter $quoter): CartQuoteResource
    {
        return CartQuoteResource::make($quoter->quote($request->lines(), $request->zone(), $request->shippingMethod()));
    }
}
