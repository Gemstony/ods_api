<?php

namespace App\Http\Requests\Api\V1\Manager;

use Illuminate\Foundation\Http\FormRequest;

class UpdateManagerPricingConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'local_rate_per_km' => ['required', 'numeric', 'min:0', 'max:100000'],
            'local_minimum_fee' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'local_rounding_increment' => ['required', 'integer', 'min:1', 'max:10000'],
            'regional_base_fee' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'regional_minimum_fee' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'regional_rounding_increment' => ['required', 'integer', 'min:1', 'max:10000'],
        ];
    }
}
