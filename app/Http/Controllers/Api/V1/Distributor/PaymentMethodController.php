<?php

namespace App\Http\Controllers\Api\V1\Distributor;

use App\Http\Controllers\Api\V1\Owner\PaymentMethodController as OwnerPaymentMethodController;
use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;

/**
 * Distributor-facing payment-method catalogue — read-only.
 *
 * Endpoint:
 *   GET /distributor/payment-methods → ACTIVE methods only, ordered
 *
 * Distributors consume the catalogue (ways to pay), they never manage it —
 * so only `index` is exposed and only active methods are returned. Disabled
 * methods stay hidden so a distributor can't pick an unusable option.
 */
class PaymentMethodController extends OwnerPaymentMethodController
{
    public function index(): JsonResponse
    {
        $methods = PaymentMethod::ordered()
            ->where('is_active', true)
            ->get()
            ->map(fn (PaymentMethod $m) => $this->serialize($m))
            ->all();

        return $this->success($methods, 'OK');
    }
}
