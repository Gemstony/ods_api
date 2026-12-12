<?php

namespace App\Http\Requests\Api\V1\Owner;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validation for creating a custom payment method.
 *
 * Payload: `{"name": "...", "description": "...", "payment_number": "...",
 *           "payment_name": "...", "is_active": true}`
 *
 * `payment_number` / `payment_name` are the destination details shown to
 * the payer (e.g. a Lipa Namba or bank account and its registered name).
 *
 * `slug` and `is_system` are never client-settable — the slug is derived
 * from the name, and system methods only come from seeders.
 */
class StorePaymentMethodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100', 'unique:payment_methods,name'],
            'description' => ['nullable', 'string', 'max:500'],
            'payment_number' => ['nullable', 'string', 'max:100'],
            'payment_name' => ['nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
