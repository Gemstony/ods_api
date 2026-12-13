<?php

namespace Tests\Feature\Manager;

use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PricingConfigSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagerAssignmentControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder)->run();
        (new PricingConfigSeeder)->run();
        (new SettingsSeeder)->run();
    }

    protected function branch(string $code = 'KRK-01'): Branch
    {
        return Branch::factory()->create([
            'code' => $code,
            'operating_hours' => null,
        ]);
    }

    protected function manager(Branch $branch): User
    {
        return User::factory()->role(Role::MANAGER)->create([
            'branch_id' => $branch->id,
        ]);
    }

    protected function rider(Branch $branch, ?string $since = null): User
    {
        return User::factory()->role(Role::RIDER)->create([
            'branch_id' => $branch->id,
            'is_available' => true,
            'available_since' => $since ?? now()->subMinute(),
        ]);
    }

    protected function batchedReceive(Branch $branch): Delivery
    {
        $delivery = Delivery::factory()->create([
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_RECEIVE,
            'status' => Delivery::STATUS_BATCHED,
            'rider_id' => null,
        ]);
        Payment::factory()->completed()->create([
            'delivery_id' => $delivery->id,
            'initiated_by' => $delivery->distributor_id,
            'amount' => $delivery->total_amount,
        ]);

        return $delivery;
    }

    // ─── Auth ───────────────────────────────────────────────
    public function test_requires_authentication(): void
    {
        $this->postJson('/api/v1/manager/assignment/run')->assertStatus(401);
    }

    public function test_rejects_non_manager(): void
    {
        $rider = User::factory()->role(Role::RIDER)->create();
        $this->actingAs($rider, 'api')
            ->postJson('/api/v1/manager/assignment/run')
            ->assertStatus(403);
    }

    public function test_rejects_manager_without_branch(): void
    {
        $manager = User::factory()->role(Role::MANAGER)->create(['branch_id' => null]);
        $this->actingAs($manager, 'api')
            ->postJson('/api/v1/manager/assignment/run')
            ->assertStatus(403);
    }

    // ─── Happy path ─────────────────────────────────────────
    public function test_assigns_batched_deliveries_to_available_riders(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $this->rider($branch);
        $this->batchedReceive($branch);

        $response = $this->actingAs($manager, 'api')
            ->postJson('/api/v1/manager/assignment/run');

        $response
            ->assertStatus(200)
            ->assertJsonPath('data.assignments_made', 1)
            ->assertJsonPath('data.skipped', false);
    }

    public function test_does_not_touch_other_branches(): void
    {
        $branchA = $this->branch('KRK-01');
        $branchB = $this->branch('UPG-02');
        $manager = $this->manager($branchA);
        $this->rider($branchA);
        $this->rider($branchB);
        $deliveryA = $this->batchedReceive($branchA);
        $deliveryB = $this->batchedReceive($branchB);

        $this->actingAs($manager, 'api')
            ->postJson('/api/v1/manager/assignment/run')
            ->assertStatus(200);

        $this->assertSame(Delivery::STATUS_ASSIGNED, $deliveryA->fresh()->status);
        $this->assertSame(Delivery::STATUS_BATCHED, $deliveryB->fresh()->status);
    }

    public function test_returns_zero_when_no_batched_deliveries(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $this->rider($branch);

        $this->actingAs($manager, 'api')
            ->postJson('/api/v1/manager/assignment/run')
            ->assertStatus(200)
            ->assertJsonPath('data.assignments_made', 0);
    }

    public function test_returns_zero_when_no_riders_available(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $this->batchedReceive($branch);

        $response = $this->actingAs($manager, 'api')
            ->postJson('/api/v1/manager/assignment/run');

        $response
            ->assertStatus(200)
            ->assertJsonPath('data.assignments_made', 0)
            ->assertJsonPath('data.deliveries_unassigned', 1);
    }

    public function test_lists_only_available_active_riders_from_own_branch(): void
    {
        $branch = $this->branch();
        $otherBranch = $this->branch('UPG-02');
        $manager = $this->manager($branch);
        $available = $this->rider($branch);
        $unavailable = $this->rider($branch);
        $unavailable->markBusy();
        $otherBranchRider = $this->rider($otherBranch);
        $this->rider($branch)->forceFill(['status' => User::STATUS_DEACTIVATED])->save();
        User::factory()->role(Role::RECEIVER)->create([
            'branch_id' => $branch->id,
            'is_available' => true,
        ]);

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/assignment/riders');

        $response->assertStatus(200);
        $ids = array_column($response->json('data.data'), 'id');
        $this->assertSame([$available->id], $ids);
        $this->assertNotContains($unavailable->id, $ids);
        $this->assertNotContains($otherBranchRider->id, $ids);
    }

    public function test_manager_assigns_batched_package_to_selected_rider(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $rider = $this->rider($branch);
        $delivery = $this->batchedReceive($branch);

        $response = $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/packages/{$delivery->id}/assign", [
                'rider_id' => $rider->id,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', Delivery::STATUS_ASSIGNED)
            ->assertJsonPath('data.rider_id', $rider->id)
            ->assertJsonPath('data.rider.name', $rider->name);
        $this->assertDatabaseHas('deliveries', [
            'id' => $delivery->id,
            'status' => Delivery::STATUS_ASSIGNED,
            'rider_id' => $rider->id,
        ]);
        $this->assertFalse($rider->fresh()->is_available);
    }

    public function test_manager_can_assign_paid_package_without_waiting_for_batcher(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $rider = $this->rider($branch);
        $delivery = Delivery::factory()->create([
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_RECEIVE,
            'status' => Delivery::STATUS_PAID,
            'rider_id' => null,
        ]);
        Payment::factory()->completed()->create([
            'delivery_id' => $delivery->id,
            'initiated_by' => $delivery->distributor_id,
            'amount' => $delivery->total_amount,
        ]);

        $response = $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/packages/{$delivery->id}/assign", [
                'rider_id' => $rider->id,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', Delivery::STATUS_ASSIGNED)
            ->assertJsonPath('data.rider_id', $rider->id);
        $this->assertFalse($rider->fresh()->is_available);
    }

    public function test_manager_can_assign_send_delivery_picked_up_from_own_branch(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $rider = $this->rider($branch);
        $delivery = Delivery::factory()->create([
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_SEND,
            'status' => Delivery::STATUS_PAID,
            'rider_id' => null,
        ]);
        Payment::factory()->completed()->create([
            'delivery_id' => $delivery->id,
            'initiated_by' => $delivery->distributor_id,
            'amount' => $delivery->total_amount,
        ]);

        $response = $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/packages/{$delivery->id}/assign", [
                'rider_id' => $rider->id,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.service_type', Delivery::SERVICE_SEND)
            ->assertJsonPath('data.status', Delivery::STATUS_ASSIGNED)
            ->assertJsonPath('data.rider_id', $rider->id);
    }

    public function test_manager_assigned_package_appears_in_riders_task_list(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $rider = $this->rider($branch);
        $delivery = $this->batchedReceive($branch);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/packages/{$delivery->id}/assign", [
                'rider_id' => $rider->id,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.rider_id', $rider->id);

        $this->actingAs($rider, 'api')
            ->getJson('/api/v1/rider/deliveries')
            ->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $delivery->id)
            ->assertJsonPath('data.data.0.status', Delivery::STATUS_ASSIGNED)
            ->assertJsonPath('data.data.0.rider_id', $rider->id);

        $this->getJson('/api/v1/rider/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.tasks.available', 1);
    }

    public function test_manager_can_reassign_package_before_rider_accepts(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $oldRider = $this->rider($branch);
        $oldRider->markBusy();
        $newRider = $this->rider($branch);
        $delivery = Delivery::factory()->create([
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_RECEIVE,
            'status' => Delivery::STATUS_ASSIGNED,
            'rider_id' => $oldRider->id,
            'accepted_at' => null,
            'assigned_at' => now()->subMinute(),
            'assignment_expires_at' => now()->addMinutes(4),
        ]);

        $response = $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/packages/{$delivery->id}/assign", [
                'rider_id' => $newRider->id,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.rider_id', $newRider->id);
        $this->assertTrue($oldRider->fresh()->is_available);
        $this->assertFalse($newRider->fresh()->is_available);
        $this->assertDatabaseHas('deliveries', [
            'id' => $delivery->id,
            'rider_id' => $newRider->id,
            'status' => Delivery::STATUS_ASSIGNED,
            'accepted_at' => null,
        ]);
    }

    public function test_manager_cannot_reassign_after_rider_accepts(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $rider = $this->rider($branch);
        $rider->markBusy();
        $newRider = $this->rider($branch);
        $delivery = Delivery::factory()->create([
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_RECEIVE,
            'status' => Delivery::STATUS_ASSIGNED,
            'rider_id' => $rider->id,
            'accepted_at' => null,
        ]);

        $this->actingAs($rider, 'api')
            ->postJson("/api/v1/rider/deliveries/{$delivery->id}/accept")
            ->assertStatus(200)
            ->assertJsonPath('data.status', Delivery::STATUS_ACCEPTED);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/packages/{$delivery->id}/assign", [
                'rider_id' => $newRider->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('delivery');

        $this->assertSame($rider->id, $delivery->fresh()->rider_id);
        $this->assertTrue($newRider->fresh()->is_available);
    }

    public function test_manager_cannot_assign_package_outside_own_branch(): void
    {
        $managerBranch = $this->branch('KRK-01');
        $otherBranch = $this->branch('UPG-02');
        $manager = $this->manager($managerBranch);
        $rider = $this->rider($managerBranch);
        $delivery = $this->batchedReceive($otherBranch);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/packages/{$delivery->id}/assign", [
                'rider_id' => $rider->id,
            ])
            ->assertStatus(404);

        $this->assertSame(Delivery::STATUS_BATCHED, $delivery->fresh()->status);
    }

    public function test_manager_cannot_assign_regional_delivery_to_a_rider(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $rider = $this->rider($branch);
        $delivery = Delivery::factory()->create([
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_REGIONAL,
            'status' => Delivery::STATUS_PAID,
        ]);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/packages/{$delivery->id}/assign", [
                'rider_id' => $rider->id,
            ])
            ->assertStatus(404);

        $this->assertSame(Delivery::STATUS_PAID, $delivery->fresh()->status);
        $this->assertTrue($rider->fresh()->is_available);
    }
}
