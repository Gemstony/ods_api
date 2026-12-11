<?php

namespace App\Http\Controllers\Api\V1\Distributor;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\VerificationCode;
use App\Services\Notifications\NotificationService;
use App\Services\Verification\VerificationCodeService;
use App\Services\Verification\VerificationException;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Distributor-issued verification codes (Phase 12.2).
 *
 * Endpoint:
 *   POST /distributor/deliveries/{delivery}/verification/issue
 *
 * Creates (or re-creates) the DISTRIBUTOR_CODE and RECIPIENT_CODE for a
 * delivery. Raw values are encrypted at rest and can be retrieved only by
 * the distributor who owns the delivery.
 * (SMS delivery lands in Phase 13; manual sharing is the interim path).
 *
 * Rate-limited to prevent abuse.
 */
class VerificationController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly VerificationCodeService $verification,
        private readonly NotificationService $notifications,
    ) {}

    public function show(Request $request, int $delivery): JsonResponse
    {
        $model = Delivery::where('id', $delivery)
            ->where('distributor_id', $request->user()->id)
            ->first();

        if ($model === null) {
            return $this->error('Delivery not found.', null, 404);
        }

        $status = $this->verification->currentCodesForDelivery(
            $model,
            $request->user(),
        );
        $data = [
            'delivery_id' => $model->id,
            'tracking_id' => $model->tracking_id,
            ...$status,
        ];

        if ($status['has_codes']) {
            $data['warning'] = 'Codes are encrypted at rest and can be viewed by '
                .'the delivery owner until they expire. Share the DISTRIBUTOR_CODE '
                .'with the Receiver or Rider at pickup, and the RECIPIENT_CODE '
                .'with the recipient before delivery.';
        } elseif ($status['requires_replacement']) {
            $data['warning'] = 'The previous codes cannot be recovered. Generate '
                .'replacement codes to view them.';
        }

        return $this->success(
            data: $data,
            message: $status['has_codes']
                ? 'Saved verification codes found.'
                : 'No recoverable verification codes found.',
        );
    }

    public function issue(Request $request, int $delivery): JsonResponse
    {
        $model = Delivery::where('id', $delivery)
            ->where('distributor_id', $request->user()->id)
            ->first();

        if ($model === null) {
            return $this->error('Delivery not found.', null, 404);
        }

        try {
            [$distCode, $distRaw] = $this->verification->issueForDelivery(
                $model,
                VerificationCode::TYPE_DISTRIBUTOR,
                $request->user(),
            );
            [$recipCode, $recipRaw] = $this->verification->issueForDelivery(
                $model,
                VerificationCode::TYPE_RECIPIENT,
                $request->user(),
            );
        } catch (VerificationException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        try {
            $this->notifications->codeIssued($model, $distRaw, $recipRaw);
        } catch (\Throwable $e) {
            Log::error(
                'Notification write after code issue failed',
                ['delivery_id' => $model->id, 'error' => $e->getMessage()],
            );
        }

        return $this->success(
            data: [
                'delivery_id' => $model->id,
                'tracking_id' => $model->tracking_id,
                'codes' => [
                    'distributor' => [
                        'code' => $distRaw,
                        'expires_at' => $distCode->expires_at?->toIso8601String(),
                    ],
                    'recipient' => [
                        'code' => $recipRaw,
                        'expires_at' => $recipCode->expires_at?->toIso8601String(),
                    ],
                ],
                'warning' => 'Codes are encrypted at rest and can be viewed by '
                    .'the delivery owner until they expire. '
                    .'Share the DISTRIBUTOR_CODE with the Receiver or Rider at pickup, '
                    .'and the RECIPIENT_CODE with the recipient before delivery.',
            ],
            message: 'Verification codes issued.',
        );
    }
}
