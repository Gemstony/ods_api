<?php

namespace App\Http\Requests\Api\V1\Distributor;

use App\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validation for POST /distributor/payments/manual.
 *
 * Current contract: `payment_method_id` identifies the active custom
 * method (Cash, Bank Transfer, Lipa Namba, …) and proof fields carry the
 * receipt details the Manager verifies:
 *
 *   payment_method_id  → payment_methods.id (non-system + active)
 *   amount             → amount actually paid
 *   payer_name         → name shown on the payment/receipt
 *   payment_reference  → optional transaction ID or sender phone
 *
 * Legacy clients that only send `method` (cash|manual) still validate —
 * proof fields are only required when `payment_method_id` is present.
 */
class ManualPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'delivery_id' => ['required', 'integer', 'exists:deliveries,id'],
            'payment_method_id' => [
                'required_without:method',
                'integer',
                Rule::exists('payment_methods', 'id')
                    ->where(fn ($q) => $q
                        ->where('is_system', false)
                        ->where('is_active', true)),
            ],
            'method' => [
                'required_without:payment_method_id',
                'string',
                Rule::in([Payment::METHOD_CASH, Payment::METHOD_MANUAL]),
            ],
            'amount' => ['required_with:payment_method_id', 'numeric', 'gt:0'],
            'payer_name' => ['required_with:payment_method_id', 'string', 'max:150'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'stage' => [
                'nullable',
                'string',
                Rule::in([
                    Payment::STAGE_FULL,
                    Payment::STAGE_ODS_FEE,
                    Payment::STAGE_TRANSPORT_FARE,
                ]),
            ],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'method.in' => 'Method must be cash or manual.',
            'payment_method_id.exists' => 'The selected payment method is not available.',
            'amount.required_with' => 'The amount paid is required.',
            'payer_name.required_with' => 'The payer name is required.',
            'stage.in' => 'Stage must be full, ods_fee, or transport_fare.',
        ];
    }
}
