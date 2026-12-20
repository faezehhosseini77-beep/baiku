<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Services\Sms\MobileNumber;
use App\Support\Formatting\IranianMobile;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/auth/otp/send: { phone } (stage 9-5). The number may be typed any common
 * way (Persian digits, +98, spaces); validated() gives the normalized 09xxxxxxxxx.
 */
class SendOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = IranianMobile::normalize($this->input('phone'));

        if ($normalized !== null) {
            $this->merge(['phone' => $normalized]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:'.MobileNumber::PATTERN],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.required' => 'شمارهٔ موبایل را وارد کنید.',
            'phone.*' => 'شمارهٔ موبایل درست نیست؛ مثلاً ۰۹۱۲۳۴۵۶۷۸۹.',
        ];
    }
}
