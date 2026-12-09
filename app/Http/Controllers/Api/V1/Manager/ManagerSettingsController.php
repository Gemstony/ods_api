<?php

namespace App\Http\Controllers\Api\V1\Manager;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Manager\UpdateManagerSettingsRequest;
use App\Models\Setting;
use App\Services\Audit\AuditLogger;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ManagerSettingsController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(): JsonResponse
    {
        $settings = Setting::query()
            ->whereIn('key', UpdateManagerSettingsRequest::EDITABLE_KEYS)
            ->orderBy('category')
            ->orderBy('key')
            ->get()
            ->groupBy('category')
            ->map(fn ($items) => $items->map(fn (Setting $setting) => $this->serialize($setting))->all())
            ->all();

        return $this->success($settings, 'OK');
    }

    public function bulkUpdate(UpdateManagerSettingsRequest $request): JsonResponse
    {
        $pairs = $request->input('settings');
        $keys = array_column($pairs, 'key');
        $existing = Setting::query()->whereIn('key', $keys)->get()->keyBy('key');

        foreach ($keys as $key) {
            if (! $existing->has($key)) {
                return $this->error("Setting not found: {$key}", null, 404);
            }
        }

        $changes = [];
        DB::transaction(function () use ($pairs, $existing, $request, &$changes): void {
            foreach ($pairs as $pair) {
                $key = $pair['key'];
                $value = $pair['value'];
                $setting = $existing->get($key);
                $oldValue = json_decode($setting->value, true);

                Setting::set(
                    key: $key,
                    value: $value,
                    category: $setting->category,
                    userId: $request->user()->id,
                    description: $setting->description,
                    isPublic: $setting->is_public,
                );

                $changes[] = [
                    'key' => $key,
                    'old' => $oldValue,
                    'new' => $value,
                ];
            }
        });

        $updated = Setting::query()
            ->whereIn('key', $keys)
            ->orderBy('key')
            ->get()
            ->map(fn (Setting $setting) => $this->serialize($setting))
            ->all();

        $this->auditLogger->logCurrentUser(
            action: 'manager.settings.bulk_updated',
            description: 'Updated operational settings',
            changes: ['changes' => $changes],
        );

        return $this->success($updated, 'Settings updated.');
    }

    private function serialize(Setting $setting): array
    {
        return [
            'key' => $setting->key,
            'value' => json_decode($setting->value, true),
            'category' => $setting->category,
            'description' => $setting->description,
            'is_public' => (bool) $setting->is_public,
            'updated_by' => $setting->updated_by,
            'updated_at' => $setting->updated_at?->toIso8601String(),
        ];
    }
}
