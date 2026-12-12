<?php

namespace App\Http\Requests\Api\V1\Owner;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validation for updating a payment method.
 *
 * All fields are optional so a toggle-only request
 * (`{"is_active": false}`) is valid. System-method restrictions
 * (name/description are immutable) are enforced in the controller.
 */
class UpdatePaymentMethodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $method = $this->route('payment_method');

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'min:2',
                'max:100',
                Rule::unique('payment_methods', 'name')->ignore($method?->id),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            'payment_number' => ['nullable', 'string', 'max:100'],
            'payment_name' => ['nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
