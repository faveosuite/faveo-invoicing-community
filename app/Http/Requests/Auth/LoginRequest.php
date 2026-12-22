<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Rules\Honeypot;
use App\Traits\RequestJsonValidation;
use Illuminate\Foundation\Http\FormRequest;
use Override;

class LoginRequest extends FormRequest
{
    use RequestJsonValidation;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /** The field names before this release (`email_username`, `password1`) still work, for API clients not updated yet. */
    #[Override]
    protected function prepareForValidation(): void
    {
        foreach (['login' => 'email_username', 'password' => 'password1'] as $name => $old) {
            if (! $this->has($name) && $this->has($old)) {
                $this->merge([$name => $this->input($old)]);
            }
        }
    }

    /**
     * `login` = email or username.
     *
     * @return array<mixed>
     */
    public function rules(): array
    {
        return [
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
            'honeypot' => [new Honeypot],
        ];
    }

    /**
     * Get the custom validation messages.
     *
     * @return array<mixed>     */
    #[Override]
    /**
     * @return array<mixed>
     */
    public function messages()
    {
        return [
            'login.required' => __('message.password_email'),
            'password.required' => __('message.please_enter_password'),
        ];
    }
}
