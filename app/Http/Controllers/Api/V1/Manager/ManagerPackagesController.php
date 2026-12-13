<?php

namespace App\Http\Controllers\Api\V1\Manager;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryResource;
use App\Models\Delivery;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Manager's package inventory for their own branch.
 *
 * Endpoint:
 *   GET /manager/packages
 *
 * "Packages at branch" = Receive deliveries and Send deliveries picked up
 * from this branch. Paid and batched packages can be assigned; assigned
 * packages remain here until the Rider accepts. Regional deliveries use
 * the manager dispatch flow.
 *
 * Accepted and later statuses are excluded because the Rider has accepted
 * the offer or picked up the package.
 *   - paid     — payment complete, no rider yet
 *   - batched  — part of a batching group, still at branch
 *   - assigned — rider has not accepted the offer yet
 *
 * Each delivery carries a virtual `hours_at_branch` attribute,
 * computed server-side from the delivery's `created_at`. Ordered
 * oldest-first so aging packages surface at the top.
 */
class ManagerPackagesController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        if ($branchId === null) {
            return $this->error(
                'Your account is not assigned to a branch.',
                null,
                403,
            );
        }

        $packages = Delivery::with([
            'items',
            'distributor:id,name,phone',
            'pickupBranch:id,name,address',
            'rider:id,name',
            'pendingManualPayment',
            'latestPayment',
        ])
            ->withSum('completedPayments', 'amount')
            ->where('pickup_branch_id', $branchId)
            ->whereIn('service_type', [
                Delivery::SERVICE_RECEIVE,
                Delivery::SERVICE_SEND,
            ])
            ->where(function ($query): void {
                $query->whereIn('status', [
                    Delivery::STATUS_PAID,
                    Delivery::STATUS_BATCHED,
                ])->orWhere(function ($query): void {
                    $query->where('status', Delivery::STATUS_ASSIGNED)
                        ->whereNotNull('rider_id')
                        ->whereNull('accepted_at');
                });
            })
            ->orderBy('created_at') // oldest first
            ->limit(100)
            ->get();

        // Attach `hours_at_branch` to each delivery before serializing.
        //
        // Base timestamp = the delivery's `created_at`. The transition
        // `created_at` → `paid` is a few seconds (create-then-pay), so
        // for an hours-granularity metric the delta is negligible. When
        // finer precision is needed (e.g., Phase 11 with heavy payment
        // flows), this can join `payments.paid_at` instead.
        foreach ($packages as $pkg) {
            /** @var Delivery $pkg */
            $since = $pkg->created_at ?? now();
            $pkg->setAttribute(
                'hours_at_branch',
                max(0, (int) now()->diffInHours($since, absolute: true)),
            );
        }

        $items = [];
        foreach ($packages as $pkg) {
            $items[] = (new DeliveryResource($pkg))->toArray($request);
        }

        return $this->success(
            data: [
                'data' => $items,
                'total' => count($items),
                'per_page' => 100,
                'current_page' => 1,
                'last_page' => 1,
            ],
            message: 'OK',
        );
    }
}
