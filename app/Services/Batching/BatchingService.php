<?php

namespace App\Services\Batching;

use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Setting;
use App\Services\Audit\AuditLogger;
use App\Services\Branches\BranchOperatingHours;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Groups eligible paid Receive and Send deliveries into batches (Phase 10.1).
 *
 * Batching model — **fixed window**:
 *   - Each run collects currently `paid` + un-batched Receive and Send
 *     deliveries
 *   - Groups Receive by pickup branch and Send by destination GPS bucket
 *   - Transitions each group to `batched` with a batch_id and a window
 *     of `batching.window_minutes` from now
 *   - Lone deliveries still batch (batch-of-1) — nobody gets stranded
 *
 * Downstream (Phase 10.2) the assignment engine iterates batches and
 * assigns riders/dispatchers. Phase 10.3 schedules the job that calls
 * this service automatically.
 *
 * Regional deliveries bypass batching and remain `paid` for direct manager
 * dispatch through a bus/cargo provider.
 *
 * "Same location" definition per service:
 *   Receive → same pickup_branch_id
 *   Send    → same rounded destination GPS (~11 km bucket)
 *
 * Sends without GPS coordinates cannot be grouped and are counted as
 * `deliveriesSkipped` in the result. Receives without a branch are likewise
 * skipped (data-integrity edge case — should not occur in practice but is
 * defensive).
 *
 * Regional deliveries do not receive a batch because their provider-dispatch
 * workflow is independent from local Receive and Send operations.
 *
 * **Audit actor:** the audit write uses `AuditLogger::log()` with the
 * currently authenticated user (if any). When run from the Manager API,
 * the actor is the manager. When run from the scheduled job, CLI, or a
 * direct service call, the actor is null (system action) — exactly the
 * semantics `logSystem()` provides, unified into one call path.
 */
class BatchingService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * Batch eligible `paid` deliveries while their pickup branch is open.
     * Unconfigured schedules remain unrestricted for compatibility.
     *
     * @param  int|null  $branchId  Limit to one branch (Manager button).
     *                              Null = global (scheduled job).
     *                              Note: Send deliveries have no branch_id
     *                              and are therefore never touched when
     *                              $branchId is provided.
     */
    public function batchPendingDeliveries(?int $branchId = null): BatchingResult
    {
        $enabled = (bool) Setting::get('batching.enabled', true);
        if (! $enabled) {
            return BatchingResult::skipped('Batching is disabled.');
        }

        $windowMinutes = (int) Setting::get('batching.window_minutes', 10);
        $windowStart = now();
        $windowEnd = $windowStart->copy()->addMinutes($windowMinutes);

        $query = Delivery::with('pickupBranch')
            ->where('status', Delivery::STATUS_PAID)
            ->whereNull('batch_id')
            ->whereIn('service_type', [
                Delivery::SERVICE_RECEIVE,
                Delivery::SERVICE_SEND,
            ]);

        if ($branchId !== null) {
            $query->where('pickup_branch_id', $branchId);
        }

        $paid = $query->get();

        if ($paid->isEmpty()) {
            return BatchingResult::success(
                batchesCreated: 0,
                deliveriesBatched: 0,
                deliveriesSkipped: 0,
                batchIds: [],
                windowStart: $windowStart,
                windowEnd: $windowEnd,
            );
        }

        $branches = Branch::query()->get()->keyBy('id');
        $localTime = now('Africa/Dar_es_Salaam');
        $paid = $paid->filter(
            fn (Delivery $delivery): bool => $this->isBranchOpenForDelivery(
                $delivery,
                $branches,
                $localTime,
            ),
        );

        if ($paid->isEmpty()) {
            return BatchingResult::success(
                batchesCreated: 0,
                deliveriesBatched: 0,
                deliveriesSkipped: 0,
                batchIds: [],
                windowStart: $windowStart,
                windowEnd: $windowEnd,
            );
        }

        [$groups, $skippedCount] = $this->groupDeliveries($paid);

        if (empty($groups)) {
            return BatchingResult::success(
                batchesCreated: 0,
                deliveriesBatched: 0,
                deliveriesSkipped: $skippedCount,
                batchIds: [],
                windowStart: $windowStart,
                windowEnd: $windowEnd,
            );
        }

        $batchIds = [];
        $deliveriesBatched = 0;

        DB::transaction(function () use (
            $groups,
            $windowStart,
            $windowEnd,
            &$batchIds,
            &$deliveriesBatched,
        ) {
            $branches = Branch::query()->lockForUpdate()->get()->keyBy('id');
            $localTime = now('Africa/Dar_es_Salaam');

            foreach ($groups as $group) {
                $eligibleDeliveries = [];

                foreach ($group['deliveries'] as $candidate) {
                    $delivery = Delivery::query()
                        ->whereKey($candidate->id)
                        ->where('status', Delivery::STATUS_PAID)
                        ->whereNull('batch_id')
                        ->lockForUpdate()
                        ->first();

                    if (
                        $delivery === null
                        || $delivery->payment_status !== 'paid'
                        || ! $this->isBranchOpenForDelivery($delivery, $branches, $localTime)
                    ) {
                        continue;
                    }

                    $delivery->setRelation(
                        'pickupBranch',
                        $branches->get((int) $delivery->pickup_branch_id),
                    );
                    $eligibleDeliveries[] = $delivery;
                }

                if ($eligibleDeliveries === []) {
                    continue;
                }

                $batchId = $this->generateBatchId($eligibleDeliveries[0]);
                foreach ($eligibleDeliveries as $delivery) {
                    $delivery->update([
                        'status' => Delivery::STATUS_BATCHED,
                        'batch_id' => $batchId,
                        'batch_window_start' => $windowStart,
                        'batch_window_end' => $windowEnd,
                    ]);
                    $deliveriesBatched++;
                }

                $batchIds[] = $batchId;
            }
        });

        // audit actor: authenticated user if present (Manager API path),
        // null otherwise (scheduled job / CLI / direct call). `log()`
        // accepts a nullable actor — this is the documented `logSystem`
        // shape used for background operations.
        $this->auditLogger->log(
            auth()->user(),
            action: 'batching.run_completed',
            description: sprintf(
                'Batched %d deliveries into %d batches.',
                $deliveriesBatched,
                count($batchIds),
            ),
            subject: null,
            changes: [
                'batches_created' => count($batchIds),
                'deliveries_batched' => $deliveriesBatched,
                'deliveries_skipped' => $skippedCount,
                'batch_ids' => $batchIds,
                'window_start' => $windowStart->toIso8601String(),
                'window_end' => $windowEnd->toIso8601String(),
                'branch_scope' => $branchId,
            ],
        );

        return BatchingResult::success(
            batchesCreated: count($batchIds),
            deliveriesBatched: $deliveriesBatched,
            deliveriesSkipped: $skippedCount,
            batchIds: $batchIds,
            windowStart: $windowStart,
            windowEnd: $windowEnd,
        );
    }

    // ─────────────────────────────────────────────────────────
    // Grouping
    // ─────────────────────────────────────────────────────────

    private function isBranchOpenForDelivery(
        Delivery $delivery,
        Collection $branches,
        Carbon $localTime,
    ): bool {
        $branch = $delivery->pickup_branch_id === null
            ? $this->nearestActiveBranchForSend($delivery, $branches)
            : $branches->get((int) $delivery->pickup_branch_id);

        return $branch === null
            || BranchOperatingHours::isOpen($branch->operating_hours, $localTime);
    }

    private function nearestActiveBranchForSend(
        Delivery $delivery,
        Collection $branches,
    ): ?Branch {
        if (
            ! $delivery->isSend()
            || $delivery->pickup_latitude === null
            || $delivery->pickup_longitude === null
        ) {
            return null;
        }

        $nearestBranch = null;
        $nearestDistance = null;

        foreach ($branches as $branch) {
            if (
                $branch->status !== Branch::STATUS_ACTIVE
                || $branch->latitude === null
                || $branch->longitude === null
            ) {
                continue;
            }

            $distance = $this->distanceInKilometers(
                (float) $delivery->pickup_latitude,
                (float) $delivery->pickup_longitude,
                (float) $branch->latitude,
                (float) $branch->longitude,
            );

            if ($nearestDistance === null || $distance < $nearestDistance) {
                $nearestBranch = $branch;
                $nearestDistance = $distance;
            }
        }

        return $nearestBranch;
    }

    private function distanceInKilometers(
        float $latitudeOne,
        float $longitudeOne,
        float $latitudeTwo,
        float $longitudeTwo,
    ): float {
        $latitudeDifference = deg2rad($latitudeTwo - $latitudeOne);
        $longitudeDifference = deg2rad($longitudeTwo - $longitudeOne);
        $latitudeOne = deg2rad($latitudeOne);
        $latitudeTwo = deg2rad($latitudeTwo);

        $a = sin($latitudeDifference / 2) ** 2
            + cos($latitudeOne) * cos($latitudeTwo)
            * sin($longitudeDifference / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($a)));
    }

    /**
     * @return array{0: array<string, array{sample: Delivery, deliveries: Delivery[]}>, 1: int}
     */
    private function groupDeliveries(Collection $deliveries): array
    {
        $groups = [];
        $skipped = 0;

        foreach ($deliveries as $delivery) {
            /** @var Delivery $delivery */
            $key = $this->groupKey($delivery);

            if ($key === null) {
                $skipped++;

                continue;
            }

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'sample' => $delivery,
                    'deliveries' => [],
                ];
            }

            $groups[$key]['deliveries'][] = $delivery;
        }

        return [$groups, $skipped];
    }

    private function groupKey(Delivery $delivery): ?string
    {
        if ($delivery->isReceive()) {
            if ($delivery->pickup_branch_id === null) {
                return null;
            }

            return "{$delivery->service_type}:branch:{$delivery->pickup_branch_id}";
        }

        if ($delivery->isSend()) {
            if (
                $delivery->destination_latitude === null ||
                $delivery->destination_longitude === null
            ) {
                return null;
            }
            $lat = round((float) $delivery->destination_latitude, 1);
            $lng = round((float) $delivery->destination_longitude, 1);

            return "send:geo:{$lat}:{$lng}";
        }

        return null;
    }

    // ─────────────────────────────────────────────────────────
    // Batch ID
    // ─────────────────────────────────────────────────────────

    private function generateBatchId(Delivery $sample): string
    {
        $timestamp = now()->format('Ymd-His');
        $rand = strtoupper(bin2hex(random_bytes(2)));

        if ($sample->isReceive()) {
            return sprintf(
                'BATCH-%s-%s-%s',
                $this->branchCode($sample),
                $timestamp,
                $rand,
            );
        }

        return sprintf('BATCH-SEND-%s-%s', $timestamp, $rand);
    }

    private function branchCode(Delivery $delivery): string
    {
        if ($delivery->pickupBranch !== null) {
            return $delivery->pickupBranch->code;
        }

        return 'B'.$delivery->pickup_branch_id;
    }
}
