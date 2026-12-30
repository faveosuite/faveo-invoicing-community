<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Traits\RequestJsonValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Override;

class InvoiceRequest extends FormRequest
{
    use RequestJsonValidation;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<mixed>
     */
    public function rules(): array
    {
        return [
            'user' => ['required'],
            'date' => ['required', 'date'],
            'domain' => ['sometimes', 'nullable', 'regex:/^(?!:\/\/)(?=.{1,255}$)((.{1,63}\.){1,127}(?![0-9]*$)[a-z0-9-]+\.?)$/i'],
            // Every order needs a plan: its period, price and included features make the license
            'plan' => ['required', Rule::exists('plans', 'id')->where('product', $this->input('product'))],
            'price' => ['required'],
            'product' => ['required'],
            // {"<entitlement id>": quantity} — extras sold with the plan.
            'extras' => ['sometimes', 'array'],
            'extras.*' => ['integer', 'min:0', 'max:9999'],
        ];
    }

    #[Override]
    public function messages()
    {
        return [
            'user.required' => __('validation.invoice.user.required'),
            'date.required' => __('validation.invoice.date.required'),
            'date.date' => __('validation.invoice.date.date'),
            'domain.regex' => __('validation.invoice.domain.regex'),
            'plan.required' => __('validation.invoice.plan.required'),
            'plan.exists' => __('validation.invoice.plan.exists'),
            'price.required' => __('validation.invoice.price.required'),
            'product.required' => __('validation.invoice.product.required'),
        ];
    }
}
