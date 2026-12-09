<?php

namespace App\Http\Requests\Api\V1\Manager;

use App\Services\Settings\SettingsSchema;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class UpdateManagerSettingsRequest extends FormRequest
{
    public const EDITABLE_KEYS = [
        'batching.enabled',
        'batching.window_minutes',
        'batching.early_closure_minutes',
        'batching.max_batch_size',
        'location.pickup_radius_km',
        'location.location_freshness_minutes',
        'location.assignment_timeout_minutes',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'settings' => ['required', 'array', 'min:1', 'max:7'],
            'settings.*' => ['required', 'array:key,value'],
            'settings.*.key' => [
                'required',
                'string',
                Rule::in(self::EDITABLE_KEYS),
            ],
            'settings.*.value' => ['present'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $settings = $this->input('settings', []);
            if (! is_array($settings)) {
                return;
            }

            $keys = array_column($settings, 'key');
            if (count($keys) !== count(array_unique($keys))) {
                $validator->errors()->add(
                    'settings',
                    'Duplicate setting keys are not allowed.',
                );

                return;
            }

            foreach ($settings as $index => $setting) {
                $key = $setting['key'] ?? null;
                if (! is_string($key) || ! in_array($key, self::EDITABLE_KEYS, true)) {
                    continue;
                }

                $rule = SettingsSchema::ruleFor($key);
                if ($rule === null) {
                    continue;
                }

                $valueRules = ['value' => $rule];
                $subRule = SettingsSchema::ruleFor($key.'.*');
                if ($subRule !== null) {
                    $valueRules['value.*'] = $subRule;
                }

                $valueValidator = Validator::make(
                    ['value' => $setting['value'] ?? null],
                    $valueRules,
                );

                foreach ($valueValidator->errors()->all() as $message) {
                    $validator->errors()->add(
                        "settings.{$index}.value",
                        $message,
                    );
                }
            }
        });
    }
}
