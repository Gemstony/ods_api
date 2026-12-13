<?php

namespace App\Http\Resources;

use App\Models\Delivery;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shapes a `Delivery` model into the JSON the Flutter client expects.
 *
 * Field names match `Delivery.fromJson` in `lib/data/models/delivery.dart`
 * exactly — no client-side adaptation needed. `items` and
 * `dispatcher_ticket` are included only when eager-loaded (`whenLoaded`).
 *
 * `available_actions` (Phase 8.1) lists the action keys the currently
 * authenticated rider may invoke:
 *   - assigned   → ['accept']
 *   - accepted   → ['pickup']
 *   - picked_up  → ['deliver']
 *   - otherwise  → []
 * Empty for every non-rider caller.
 */
class DeliveryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $base = [
            'id' => $this->id,
            'tracking_id' => $this->tracking_id,
            'distributor_id' => $this->distributor_id,
            'pickup_branch_id' => $this->pickup_branch_id,
            'service_type' => $this->service_type,
            'status' => $this->status,

            'pickup_address' => $this->pickup_address,
            'pickup_latitude' => $this->pickup_latitude === null
                ? null
                : (float) $this->pickup_latitude,
            'pickup_longitude' => $this->pickup_longitude === null
                ? null
                : (float) $this->pickup_longitude,
            'pickup_contact_phone' => $this->pickup_contact_phone,

            'destination_address' => $this->destination_address,
            'destination_latitude' => $this->destination_latitude === null
                ? null
                : (float) $this->destination_latitude,
            'destination_longitude' => $this->destination_longitude === null
                ? null
                : (float) $this->destination_longitude,
            'destination_region' => $this->destination_region,
            'destination_district' => $this->destination_district,
            'destination_bus_stop' => $this->destination_bus_stop,

            'recipient_name' => $this->recipient_name,
            'recipient_phone' => $this->recipient_phone,

            'distance_km' => $this->distance_km === null
                ? null
                : (float) $this->distance_km,
            'rate_per_km' => $this->rate_per_km === null
                ? null
                : (float) $this->rate_per_km,
            'minimum_fee' => $this->minimum_fee === null
                ? null
                : (float) $this->minimum_fee,
            'rounding_increment' => $this->rounding_increment,
            'calculated_fee' => $this->calculated_fee === null
                ? null
                : (float) $this->calculated_fee,
            'ods_delivery_fee' => $this->ods_delivery_fee === null
                ? null
                : (float) $this->ods_delivery_fee,
            'bus_cargo_fare' => $this->bus_cargo_fare === null
                ? null
                : (float) $this->bus_cargo_fare,
            'discount_amount' => (float) ($this->discount_amount ?? 0),
            'discount_reason' => $this->discount_reason,
            'total_amount' => $this->total_amount === null
                ? null
                : (float) $this->total_amount,
            'amount_paid' => $this->amount_paid,
            'total_paid' => $this->amount_paid,
            'remaining_balance' => $this->remaining_balance,
            'payment_status' => $this->payment_status,
            'rejection_reason' => $this->payment_status === 'rejected'
                ? $this->latestPayment?->failure_reason : null,
            'currency' => $this->currency,

            'rider_id' => $this->rider_id,
            'assigned_at' => $this->assigned_at?->toIso8601String(),
            'assignment_expires_at' => $this->assignment_expires_at?->toIso8601String(),
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'picked_up_at' => $this->picked_up_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),

            'dispatcher_id' => $this->dispatcher_id,
            'dispatched_at' => $this->dispatched_at?->toIso8601String(),

            'batch_id' => $this->batch_id,
            'batch_window_start' => $this->batch_window_start?->toIso8601String(),
            'batch_window_end' => $this->batch_window_end?->toIso8601String(),
            'assignment_group_id' => $this->assignment_group_id,

            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancellation_reason' => $this->cancellation_reason,

            'notes' => $this->notes,

            'items' => $this->whenLoaded('items', function () {
                return DeliveryItemResource::collection($this->items);
            }),

            // Slim contact/location snapshots — enough for the rider to
            // reach the sender and identify the pickup branch without
            // pulling full User/Branch resources.
            'distributor' => $this->whenLoaded('distributor', function () {
                return $this->distributor ? [
                    'id' => $this->distributor->id,
                    'name' => $this->distributor->name,
                    'phone' => $this->distributor->phone,
                ] : null;
            }),
            'rider' => $this->whenLoaded('rider', function () {
                return $this->rider ? [
                    'id' => $this->rider->id,
                    'name' => $this->rider->name,
                ] : null;
            }),
            'pickup_branch' => $this->whenLoaded('pickupBranch', function () {
                return $this->pickupBranch ? [
                    'id' => $this->pickupBranch->id,
                    'name' => $this->pickupBranch->name,
                    'address' => $this->pickupBranch->address,
                ] : null;
            }),
            'manual_payment_pending' => $this->whenLoaded(
                'pendingManualPayment',
                fn () => $this->pendingManualPayment !== null,
            ),

            // Keep the legacy single-payment field for older clients.
            'payment' => $this->whenLoaded('latestPayment', function () {
                $payment = $this->latestPayment;

                return $payment === null ? null : $this->paymentPayload($payment);
            }),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments
                ->map(fn (Payment $payment) => $this->paymentPayload($payment, history: true))
                ->all()),

            // Phase 9.1 — dispatched regional deliveries carry their ticket.
            'dispatcher_ticket' => $this->whenLoaded('dispatcherTicket', function () {
                return new DispatcherTicketResource($this->dispatcherTicket);
            }),

            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];

        if ($this->resource->getAttribute('hours_at_branch') !== null) {
            $base['hours_at_branch'] = (int) $this->resource->getAttribute('hours_at_branch');
        }

        // Phase 8.1 — rider-only available_actions.
        $currentUser = auth()->user();
        $availableActions = [];
        if (
            $currentUser instanceof User
            && $currentUser->role?->name === 'rider'
            && (int) $this->rider_id === (int) $currentUser->id
        ) {
            $availableActions = match ($this->status) {
                Delivery::STATUS_ASSIGNED => ['accept'],
                Delivery::STATUS_ACCEPTED => ['pickup'],
                Delivery::STATUS_PICKED_UP => ['deliver'],
                default => [],
            };
        }
        $base['available_actions'] = $availableActions;

        return $base;
    }

    private function paymentPayload(Payment $payment, bool $history = false): array
    {
        $method = $payment->paymentMethod;
        $isRejected = $payment->status === Payment::STATUS_FAILED
            && in_array($payment->method, [Payment::METHOD_CASH, Payment::METHOD_MANUAL], true);

        return [
            'id' => $payment->id,
            'delivery_id' => $payment->delivery_id,
            'stage' => $payment->stage,
            'amount' => (float) $payment->amount,
            'currency' => $payment->currency,
            'method' => $payment->method,
            'payment_method_id' => $payment->payment_method_id,
            'payment_method_name' => $method?->name,
            'payment_method' => $method === null ? null : [
                'id' => $method->id,
                'name' => $method->name,
                'slug' => $method->slug,
                'description' => $method->description,
                'payment_number' => $method->payment_number,
                'payment_name' => $method->payment_name,
                'is_system' => (bool) $method->is_system,
                'is_active' => (bool) $method->is_active,
                'sort_order' => $method->sort_order,
            ],
            'payer_name' => $payment->payer_name,
            'payment_reference' => $payment->payment_reference,
            'status' => $history ? match (true) {
                $payment->status === Payment::STATUS_COMPLETED => 'approved',
                $isRejected => 'rejected',
                in_array($payment->status, [Payment::STATUS_PENDING, Payment::STATUS_PROCESSING], true) => 'pending',
                default => $payment->status,
            } : $payment->status,
            'raw_status' => $payment->status,
            'reference' => $payment->reference,
            'provider_reference' => $payment->provider_reference,
            'initiated_by' => $payment->initiated_by,
            'initiated_at' => $payment->initiated_at?->toIso8601String(),
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'failed_at' => $payment->failed_at?->toIso8601String(),
            'failure_reason' => $payment->failure_reason,
            'rejection_reason' => $isRejected ? $payment->failure_reason : null,
        ];
    }
}
