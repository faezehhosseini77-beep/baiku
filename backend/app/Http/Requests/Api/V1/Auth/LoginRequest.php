<?php

namespace App\Http\Requests\Api\V1\Auth;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => is_string($this->input('email')) ? mb_strtolower(trim($this->input('email'))) : $this->input('email'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:191'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'ایمیل را وارد کنید.',
            'email.string' => 'ایمیل معتبر نیست.',
            'email.email' => 'ایمیل معتبر نیست.',
            'email.max' => 'ایمیل معتبر نیست.',
            'password.required' => 'کلمه عبور را وارد کنید.',
            'password.string' => 'کلمه عبور معتبر نیست.',
            'password.max' => 'کلمه عبور معتبر نیست.',
        ];
    }

    /**
     * @return array{email: string, password: string}
     */
    public function credentials(): array
    {
        return $this->only('email', 'password');
    }
}
