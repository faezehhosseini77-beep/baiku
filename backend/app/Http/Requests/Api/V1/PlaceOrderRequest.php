<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\PaymentMethod;
use App\Enums\ShippingMethod;
use App\Enums\ShippingZone;
use App\Support\Formatting\IranianMobile;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/orders (architecture B-6-3)
 *
 * Header: Idempotency-Key (16-64 letters, digits, "-" or "_"; the site sends a UUID).
 * Body: items (as in the cart quote), expected_total (the grand total the customer
 * confirmed), payment_method (only "online": there is no payment on delivery), the
 * delivery address and shipping_method, one of those the city offers. Prices are never read from here.
 * Persian or Arabic digits in the phone and postal code are accepted.
 */
class PlaceOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'idempotency_key' => $this->header('Idempotency-Key'),
            // +98, 0098 and 98 become the stored 09… form; anything else is left for the rule to refuse.
            'recipient_phone' => IranianMobile::normalize($this->input('recipient_phone')) ?? self::digits($this->input('recipient_phone')),
            'postal_code' => self::digits($this->input('postal_code')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...CartQuoteRequest::itemRules(),
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/'],
            'expected_total' => ['required', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'shipping_method' => ['bail', 'required', Rule::in(array_column(ShippingMethod::cases(), 'value')), $this->offeredInTheCity(...)],
            'recipient_name' => ['required', 'string', 'min:3', 'max:100'],
            'recipient_phone' => ['required', 'string', 'regex:/^09\d{9}$/'],
            'province' => ['required', 'string', 'min:2', 'max:60'],
            'city' => ['required', 'string', 'min:2', 'max:60'],
            'postal_code' => ['required', 'string', 'regex:/^\d{10}$/'],
            'address_line' => ['required', 'string', 'min:10', 'max:500'],
            'customer_note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...CartQuoteRequest::itemMessages(),
            'idempotency_key.required' => 'شناسهٔ درخواست (Idempotency-Key) فرستاده نشده است.',
            'idempotency_key.*' => 'شناسهٔ درخواست (Idempotency-Key) معتبر نیست.',
            'expected_total.*' => 'مبلغ تأییدشده معتبر نیست.',
            'payment_method.*' => 'روش پرداخت معتبر نیست.',
            'shipping_method.required' => 'روش ارسال را انتخاب کنید.',
            'shipping_method.in' => 'روش ارسال معتبر نیست.',
            'recipient_name.required' => 'نام و نام خانوادگی گیرنده را وارد کنید.',
            'recipient_name.*' => 'نام گیرنده باید بین ۳ تا ۱۰۰ حرف باشد.',
            'recipient_phone.required' => 'شمارهٔ همراه گیرنده را وارد کنید.',
            'recipient_phone.*' => 'شمارهٔ همراه درست نیست؛ مثل ۰۹۱۲۳۴۵۶۷۸۹ یا ⁦+۹۸۹۱۲۳۴۵۶۷۸۹⁩ وارد کنید.',
            'province.required' => 'استان را وارد کنید.',
            'province.*' => 'نام استان معتبر نیست.',
            'city.required' => 'شهر را وارد کنید.',
            'city.*' => 'نام شهر معتبر نیست.',
            'postal_code.required' => 'کد پستی را وارد کنید.',
            'postal_code.*' => 'کد پستی باید ۱۰ رقم باشد.',
            'address_line.required' => 'نشانی را وارد کنید.',
            'address_line.*' => 'نشانی باید بین ۱۰ تا ۵۰۰ حرف باشد.',
            'customer_note.*' => 'توضیحات حداکثر ۱۰۰۰ حرف است.',
        ];
    }

    /** Without a valid address there is nothing to check against; those fields fail on their own. */
    private function offeredInTheCity(string $attribute, mixed $value, Closure $fail): void
    {
        $province = $this->input('province');
        $city = $this->input('city');

        if (is_string($province) && is_string($city)
            && ! in_array(ShippingMethod::tryFrom((string) $value), ShippingZone::of($province, $city)->methods(), true)) {
            $fail('این روش ارسال برای شهر شما نیست؛ یک روش دیگر انتخاب کنید.');
        }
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

    /**
     * @return array{recipient_name: string, recipient_phone: string, province: string, city: string, postal_code: string, address_line: string, customer_note: ?string}
     */
    public function address(): array
    {
        $note = $this->validated('customer_note');

        return [
            'recipient_name' => $this->validated('recipient_name'),
            'recipient_phone' => $this->validated('recipient_phone'),
            'province' => $this->validated('province'),
            'city' => $this->validated('city'),
            'postal_code' => $this->validated('postal_code'),
            'address_line' => $this->validated('address_line'),
            'customer_note' => $note === '' ? null : $note,
        ];
    }

    /**
     * Persian and Arabic digits to ASCII, without spaces or dashes. Non-strings are left
     * as they are so validation rejects them.
     */
    private static function digits(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        return preg_replace('/[\s\-]+/u', '', $value);
    }
}
