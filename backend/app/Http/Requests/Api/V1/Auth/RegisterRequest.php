<?php

namespace App\Http\Requests\Api\V1\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Sign-up: name, email, password (+ confirmation). Anything else in the body (role, phone, ...)
 * is ignored: only validated() reaches the model, and role is not fillable anyway.
 */
class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'email' => is_string($this->input('email')) ? mb_strtolower(trim($this->input('email'))) : $this->input('email'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:191', 'unique:users,email'],
            // bcrypt only uses the first 72 bytes, so longer passwords are refused instead of silently cut.
            'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'نام را وارد کنید.',
            'name.string' => 'نام معتبر نیست.',
            'name.min' => 'نام باید حداقل ۲ حرف باشد.',
            'name.max' => 'نام حداکثر ۱۰۰ حرف است.',
            'email.required' => 'ایمیل را وارد کنید.',
            'email.string' => 'ایمیل معتبر نیست.',
            'email.email' => 'ایمیل معتبر نیست.',
            'email.max' => 'ایمیل بیش از حد طولانی است.',
            'email.unique' => 'با این ایمیل قبلاً حساب ساخته شده است.',
            'password.required' => 'کلمه عبور را وارد کنید.',
            'password.string' => 'کلمه عبور معتبر نیست.',
            'password.min' => 'کلمه عبور باید حداقل ۸ نویسه باشد.',
            'password.max' => 'کلمه عبور حداکثر ۷۲ نویسه است.',
            'password.confirmed' => 'تکرار کلمه عبور با خودش یکی نیست.',
        ];
    }
}
