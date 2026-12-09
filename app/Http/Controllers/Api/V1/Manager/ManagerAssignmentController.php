<?php

namespace App\Http\Controllers\Api\V1\Manager;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryResource;
use App\Models\Role;
use App\Models\User;
use App\Services\Assignment\AssignmentService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Manager-triggered manual assignment (Phase 10.2).
 *
 * Endpoint:
 *   POST /manager/assignment/run
 *
 * Runs the FIFO queue assignment against the manager's own branch.
 * Useful as a safety valve if the scheduled job is delayed or if a
 * manager sees batched deliveries sitting longer than expected. The
 * controller also supports a manager-selected rider for one package.
 */
class ManagerAssignmentController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly AssignmentService $assignmentService) {}

    public function availableRiders(Request $request): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        if ($branchId === null) {
            return $this->error(
                'Your account is not assigned to a branch.',
                null,
                403,
            );
        }

        $riders = User::query()
            ->where('branch_id', $branchId)
            ->where('status', User::STATUS_ACTIVE)
            ->where('is_available', true)
            ->whereHas('role', fn ($query) => $query->where('name', Role::RIDER))
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'phone']);

        $items = $riders->map(fn (User $rider): array => [
            'id' => $rider->id,
            'name' => $rider->name,
            'phone' => $rider->phone,
        ])->all();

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

    public function assignPackage(Request $request, int $deliveryId): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        if ($branchId === null) {
            return $this->error(
                'Your account is not assigned to a branch.',
                null,
                403,
            );
        }

        $validated = $request->validate([
            'rider_id' => ['required', 'integer', 'min:1'],
        ]);

        $delivery = $this->assignmentService->assignPackageToRider(
            deliveryId: $deliveryId,
            riderId: (int) $validated['rider_id'],
            branchId: (int) $branchId,
        );

        return $this->success(
            data: (new DeliveryResource($delivery))->toArray($request),
            message: 'Package assigned to rider.',
        );
    }

    public function run(Request $request): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        if ($branchId === null) {
            return $this->error(
                'Your account is not assigned to a branch.',
                null,
                403,
            );
        }

        $result = $this->assignmentService->assignBatchedDeliveries(
            branchId: (int) $branchId,
        );

        return $this->success(
            data: $result->toArray(),
            message: $result->skipped
                ? ($result->skipReason ?? 'Assignment skipped.')
                : 'Assignment run completed.',
        );
    }

    public function releaseExpired(Request $request): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        if ($branchId === null) {
            return $this->error(
                'Your account is not assigned to a branch.',
                null,
                403,
            );
        }

        $released = $this->assignmentService->releaseExpiredAssignments(
            branchId: (int) $branchId,
        );

        return $this->success(
            data: ['released' => $released],
            message: 'Expired assignments released.',
        );
    }
}
