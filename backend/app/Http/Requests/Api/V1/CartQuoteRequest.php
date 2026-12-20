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
        return self::itemRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::itemMessages();
    }

    /**
     * Persian messages for the cart lines (the API's default locale is not Persian).
     *
     * @return array<string, string>
     */
    public static function itemMessages(): array
    {
        return [
            'items.required' => 'سبد خرید خالی است.',
            'items.min' => 'سبد خرید خالی است.',
            'items.max' => 'تعداد ردیف‌های سبد بیش از حد مجاز است.',
            'items.*' => 'سبد خرید معتبر نیست.',
            'items.*.variant_id.distinct' => 'یک کالا دو بار در سبد آمده است.',
            'items.*.variant_id.*' => 'کالای سبد معتبر نیست.',
            'items.*.quantity.max' => 'تعداد این کالا بیش از حد مجاز است.',
            'items.*.quantity.*' => 'تعداد کالا باید یک عدد صحیح مثبت باشد.',
        ];
    }

    /**
     * The cart lines; checkout (PlaceOrderRequest) takes the same.
     *
     * @return array<string, mixed>
     */
    public static function itemRules(): array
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
