<?php

namespace App\Http\Requests\Api\V1\Auth;

/**
 * POST /api/v1/auth/otp/verify: { phone, code, name? } (stage 9-5).
 *
 * name is only used when the number has no account yet; for an existing customer it is
 * ignored, never written over the stored name.
 */
class VerifyOtpRequest extends SendOtpRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $code = $this->input('code');

        if (is_string($code)) {
            $this->merge(['code' => preg_replace('/\s+/u', '', strtr($code, [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            ]))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'code' => ['required', 'string', 'regex:/^\d{6}\z/'],
            'name' => ['nullable', 'string', 'min:2', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'code.required' => 'کد ۶ رقمی پیامک‌شده را وارد کنید.',
            'code.*' => 'کد باید ۶ رقم باشد.',
            'name.min' => 'نام باید دست‌کم ۲ حرف باشد.',
            'name.max' => 'نام حداکثر ۱۰۰ حرف است.',
            'name.*' => 'نام درست نیست.',
        ];
    }
}
