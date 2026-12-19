<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/cart/quote: { "items": [ { "variant_id": 12, "quantity": 2 }, ... ] }
 *
 * Only variant_id and quantity are read. Anything else the browser sends (a price, a total)
 * is ignored, never trusted (architecture B-6-1). A variant that does not exist is not an
 * error here: it comes back as "unavailable", because an old cart may still hold it.
 */
class CartQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'list', 'min:1', 'max:'.(int) config('catalog.cart_max_lines')],
            'items.*' => ['required', 'array'],
            'items.*.variant_id' => ['required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.(int) config('catalog.cart_max_line_quantity')],
        ];
    }

    /**
     * @return list<array{variant_id: int, quantity: int}>
     */
    public function lines(): array
    {
        return array_map(fn (array $item) => [
            'variant_id' => (int) $item['variant_id'],
            'quantity' => (int) $item['quantity'],
        ], $this->validated('items'));
    }
}
