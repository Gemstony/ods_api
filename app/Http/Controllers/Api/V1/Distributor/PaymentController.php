<?php

namespace App\Http\Controllers\Api\V1\Distributor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Distributor\InitiatePaymentRequest;
use App\Http\Requests\Api\V1\Distributor\ManualPaymentRequest;
use App\Models\Delivery;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly PaymentService $payments) {}

    public function initiate(InitiatePaymentRequest $request): JsonResponse
    {
        $user = $request->user();

        $delivery = Delivery::where('id', $request->integer('delivery_id'))
            ->where('distributor_id', $user->id)
            ->first();

        if ($delivery === null) {
            return $this->error('Delivery not found.', null, 404);
        }

        $phone = (string) ($request->input('phone_number') ?: $user->phone);
        $stage = (string) ($request->input('stage') ?: Payment::STAGE_FULL);

        try {
            $payment = $this->payments->initiatePayment(
                delivery: $delivery,
                initiator: $user,
                phoneNumber: $phone,
                stage: $stage,
                amountPaid: $request->filled('amount') ? (float) $request->input('amount') : null,
            );
        } catch (PaymentException $e) {
            return $this->error(
                $e->getMessage(),
                $e->context,
                $e->httpStatus,
            );
        }

        return $this->success(
            data: $this->paymentPayload($payment, includeUssd: true),
            message: ($payment->metadata['push_unconfirmed'] ?? false)
                ? 'ClickPesa did not confirm the push request. Check your phone and refresh status before retrying.'
                : ($payment->isFailed() || $payment->status === Payment::STATUS_CANCELLED
                ? ($payment->failure_reason ?? 'ClickPesa could not send the USSD prompt.')
                : 'USSD prompt sent. Enter your PIN on your phone to complete payment.'),
            status: 201,
        );
    }

    /**
     * POST /distributor/payments/manual
     *
     * Record a manual payment (cash at branch or off-app mobile money).
     * Delivery stays `pending_payment` until a Manager approves.
     */
    public function manual(ManualPaymentRequest $request): JsonResponse
    {
        $user = $request->user();

        $delivery = Delivery::where('id', $request->integer('delivery_id'))
            ->where('distributor_id', $user->id)
            ->first();

        if ($delivery === null) {
            return $this->error('Delivery not found.', null, 404);
        }

        // Newer clients select a catalogue method; `slug === 'cash'` maps
        // to the cash method, every other custom method lands in the
        // generic 'manual' bucket. Legacy clients send `method` directly.
        $paymentMethod = $request->filled('payment_method_id')
            ? PaymentMethod::find($request->integer('payment_method_id'))
            : null;

        $method = $paymentMethod !== null
            ? ($paymentMethod->slug === Payment::METHOD_CASH
                ? Payment::METHOD_CASH
                : Payment::METHOD_MANUAL)
            : (string) $request->input('method');

        $stage = (string) ($request->input('stage') ?: Payment::STAGE_FULL);
        $notes = $request->input('notes') !== null
            ? (string) $request->input('notes')
            : null;

        try {
            $payment = $this->payments->initiateManualPayment(
                delivery: $delivery,
                initiator: $user,
                method: $method,
                stage: $stage,
                notes: $notes,
                paymentMethod: $paymentMethod,
                amountPaid: $request->filled('amount')
                    ? (float) $request->input('amount')
                    : null,
                payerName: $request->filled('payer_name')
                    ? (string) $request->input('payer_name')
                    : null,
                paymentReference: $request->filled('payment_reference')
                    ? (string) $request->input('payment_reference')
                    : null,
            );
        } catch (PaymentException $e) {
            return $this->error($e->getMessage(), $e->context, $e->httpStatus);
        }

        return $this->success(
            data: $this->paymentPayload($payment),
            message: 'Manual payment recorded. Awaiting Manager approval.',
            status: 201,
        );
    }

    public function show(Request $request, int $payment): JsonResponse
    {
        $model = $this->resolveOwnedPayment($request, $payment);
        if ($model instanceof JsonResponse) {
            return $model;
        }

        return $this->success(
            data: $this->paymentPayload($model),
            message: 'OK',
        );
    }

    public function refresh(Request $request, int $payment): JsonResponse
    {
        $model = $this->resolveOwnedPayment($request, $payment);
        if ($model instanceof JsonResponse) {
            return $model;
        }

        // Manual payments don't touch ClickPesa — no sync needed.
        // Return the current state (which may have changed if a Manager
        // approved/rejected while the Distributor was polling).
        if (in_array($model->method, [Payment::METHOD_CASH, Payment::METHOD_MANUAL], true)) {
            return $this->success(
                data: $this->paymentPayload($model->fresh()),
                message: 'Payment refreshed.',
            );
        }

        $fresh = $this->payments->syncPayment($model);

        return $this->success(
            data: $this->paymentPayload($fresh),
            message: 'Payment refreshed.',
        );
    }

    private function resolveOwnedPayment(Request $request, int $paymentId): Payment|JsonResponse
    {
        $userId = $request->user()->id;

        $model = Payment::with(['delivery', 'paymentMethod:id,name'])
            ->where('id', $paymentId)
            ->whereHas('delivery', fn ($q) => $q->where('distributor_id', $userId))
            ->first();

        if ($model === null) {
            return $this->error('Payment not found.', null, 404);
        }

        return $model;
    }

    private function paymentPayload(Payment $payment, bool $includeUssd = false): array
    {
        $delivery = $payment->relationLoaded('delivery')
            ? $payment->delivery
            : $payment->delivery()->first();

        $payload = [
            'id' => $payment->id,
            'delivery_id' => $payment->delivery_id,
            'delivery_status' => $delivery?->status,
            'stage' => $payment->stage,
            'amount' => (float) $payment->amount,
            'currency' => $payment->currency,
            'method' => $payment->method,
            'payment_method_id' => $payment->payment_method_id,
            'payment_method_name' => $payment->paymentMethod?->name,
            'payer_name' => $payment->payer_name,
            'payment_reference' => $payment->payment_reference,
            'status' => $payment->status,
            'reference' => $payment->reference,
            'provider_reference' => $payment->provider_reference,
            'initiated_by' => $payment->initiated_by,  // ← was missing
            'initiated_at' => $payment->initiated_at?->toIso8601String(),
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'failed_at' => $payment->failed_at?->toIso8601String(),
            'expires_at' => $payment->expires_at?->toIso8601String(),
            'failure_reason' => $payment->failure_reason,
        ];

        if ($includeUssd) {
            $raw = $payment->metadata['clickpesa_response'] ?? [];
            $payload['ussd'] = [
                'provider_status' => $raw['status'] ?? 'PENDING',
                'message' => ($payment->metadata['push_unconfirmed'] ?? false)
                    ? 'ClickPesa did not confirm the request. Check your phone and refresh status.'
                    : ($raw['message']
                        ?? 'A USSD prompt has been sent to your phone. Enter your PIN to confirm.'),
            ];
        }

        return $payload;
    }
}
