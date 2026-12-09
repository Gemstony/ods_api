<?php

namespace App\Http\Controllers\Api\V1\Manager;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Manager\UpdateManagerPricingConfigRequest;
use App\Models\PricingConfig;
use App\Services\Audit\AuditLogger;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;

class ManagerPricingConfigController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function show(): JsonResponse
    {
        return $this->success(
            $this->serialize(PricingConfig::current()),
            'OK',
        );
    }

    public function update(UpdateManagerPricingConfigRequest $request): JsonResponse
    {
        $config = PricingConfig::current();
        $old = $this->serialize($config);

        $config->update([
            ...$request->validated(),
            'updated_by' => $request->user()->id,
        ]);

        $config->refresh();
        $new = $this->serialize($config);

        $this->auditLogger->logCurrentUser(
            action: 'manager.pricing_config.updated',
            description: 'Updated local and regional delivery pricing',
            subject: $config,
            changes: ['old' => $old, 'new' => $new],
        );

        return $this->success($new, 'Pricing configuration updated.');
    }

    private function serialize(PricingConfig $config): array
    {
        return [
            'local_rate_per_km' => (float) $config->local_rate_per_km,
            'local_minimum_fee' => (float) $config->local_minimum_fee,
            'local_rounding_increment' => (int) $config->local_rounding_increment,
            'regional_base_fee' => (float) $config->regional_base_fee,
            'regional_minimum_fee' => (float) $config->regional_minimum_fee,
            'regional_rounding_increment' => (int) $config->regional_rounding_increment,
        ];
    }
}
