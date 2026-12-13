<?php

namespace Tests\Feature\Receiver;

use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DispatcherTicket;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PricingConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegionalDispatcherControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder)->run();
        (new PricingConfigSeeder)->run();
    }

    protected function branch(): Branch
    {
        return Branch::factory()->create();
    }

    protected function manager(Branch $branch): User
    {
        return User::factory()->role(Role::MANAGER)->create([
            'branch_id' => $branch->id,
            'dispatcher_enabled' => false,
        ]);
    }

    protected function makeRegional(
        Branch $branch,
        string $status = Delivery::STATUS_BATCHED,
        float $busFare = 3500,
    ): Delivery {
        $delivery = Delivery::factory()->create([
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_REGIONAL,
            'status' => $status,
            'bus_cargo_fare' => $busFare,
            'destination_region' => 'Arusha',
            'destination_district' => 'Arusha City',
            'destination_bus_stop' => 'Nairobi Road Station',
        ]);
        if ($status !== Delivery::STATUS_PENDING_PAYMENT) {
            Payment::factory()->completed()->create([
                'delivery_id' => $delivery->id,
                'initiated_by' => $delivery->distributor_id,
                'amount' => $delivery->total_amount,
            ]);
        }

        return $delivery;
    }

    public function test_dispatch_rejects_an_underpaid_regional_delivery(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_PAID);
        $delivery->completedPayments()->update(['amount' => 500]);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/dispatch", [
                'provider_name' => 'Bus Express',
                'provider_type' => 'bus',
                'ticket_number' => 'TEST-123',
                'route_from' => 'Dar es Salaam',
                'route_to' => 'Arusha',
            ])
            ->assertStatus(422);
    }

    // ─── Auth + gate ──────────────────────────────────────────
    public function test_index_requires_authentication(): void
    {
        $this->getJson('/api/v1/manager/regional')->assertStatus(401);
    }

    public function test_index_rejects_receiver_role(): void
    {
        $receiver = User::factory()->role(Role::RECEIVER)->create([
            'dispatcher_enabled' => true,
        ]);
        $this->actingAs($receiver, 'api')
            ->getJson('/api/v1/manager/regional')
            ->assertStatus(403);
    }

    public function test_index_rejects_receiver_without_dispatcher_flag(): void
    {
        $branch = $this->branch();
        $plainReceiver = User::factory()->role(Role::RECEIVER)->create([
            'branch_id' => $branch->id,
            'dispatcher_enabled' => false,
        ]);

        $this->actingAs($plainReceiver, 'api')
            ->getJson('/api/v1/manager/regional')
            ->assertStatus(403);
    }

    // ─── index ────────────────────────────────────────────────
    public function test_index_returns_only_regional_deliveries(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);

        $this->makeRegional($branch);
        Delivery::factory()->create([
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_RECEIVE,
            'status' => Delivery::STATUS_PAID,
        ]);

        $response = $this->actingAs($receiver, 'api')
            ->getJson('/api/v1/manager/regional');

        $this->assertSame(1, $response->json('data.total'));
        $this->assertSame('regional', $response->json('data.data.0.service_type'));
    }

    public function test_index_includes_delivery_contacts_orders_and_dispatch_details(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $distributor = User::factory()->role(Role::DISTRIBUTOR)->create([
            'name' => 'Asha Distributor',
            'phone' => '0711111111',
        ]);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_DISPATCHED);
        $delivery->update([
            'distributor_id' => $distributor->id,
            'recipient_name' => 'Neema Recipient',
            'recipient_phone' => '0722222222',
            'destination_region' => 'Mwanza',
            'destination_district' => 'Nyamagana',
            'destination_bus_stop' => 'Buzuruga',
        ]);
        $delivery->items()->create([
            'exgo_order_id' => 'EXGO-REG-123',
            'sort_order' => 0,
        ]);
        DispatcherTicket::factory()
            ->for($delivery)
            ->create([
                'dispatcher_id' => $manager->id,
                'provider_name' => 'Kilimanjaro Express',
                'provider_type' => DispatcherTicket::PROVIDER_BUS,
                'ticket_number' => 'TKT-REG-123',
                'route_from' => 'Dar es Salaam',
                'route_to' => 'Mwanza',
                'transport_fare' => 4200,
                'notes' => 'Platform 4',
            ]);

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/regional?status=dispatched');

        $response
            ->assertOk()
            ->assertJsonPath('data.data.0.distributor.name', 'Asha Distributor')
            ->assertJsonPath('data.data.0.distributor.phone', '0711111111')
            ->assertJsonPath('data.data.0.recipient_name', 'Neema Recipient')
            ->assertJsonPath('data.data.0.recipient_phone', '0722222222')
            ->assertJsonPath('data.data.0.destination_region', 'Mwanza')
            ->assertJsonPath('data.data.0.destination_district', 'Nyamagana')
            ->assertJsonPath('data.data.0.destination_bus_stop', 'Buzuruga')
            ->assertJsonPath('data.data.0.items.0.exgo_order_id', 'EXGO-REG-123')
            ->assertJsonPath(
                'data.data.0.dispatcher_ticket.provider_name',
                'Kilimanjaro Express',
            )
            ->assertJsonPath(
                'data.data.0.dispatcher_ticket.ticket_number',
                'TKT-REG-123',
            )
            ->assertJsonPath(
                'data.data.0.dispatcher_ticket.transport_fare',
                4200,
            )
            ->assertJsonPath(
                'data.data.0.dispatcher_ticket.notes',
                'Platform 4',
            )
            ->assertJsonPath(
                'data.data.0.dispatcher_ticket.dispatcher.name',
                $manager->name,
            );
    }

    public function test_index_filters_by_status(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);

        $this->makeRegional($branch, Delivery::STATUS_BATCHED);
        $this->makeRegional($branch, Delivery::STATUS_ASSIGNED);

        $response = $this->actingAs($receiver, 'api')
            ->getJson('/api/v1/manager/regional?status=batched');

        $this->assertCount(1, $response->json('data.data'));
        $this->assertSame('batched', $response->json('data.data.0.status'));
    }

    // ─── assign ───────────────────────────────────────────────
    public function test_assign_transitions_batched_to_assigned(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_BATCHED);

        $response = $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/assign");

        $response
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'assigned')
            ->assertJsonPath('data.dispatcher_id', $receiver->id);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'delivery.dispatcher_assigned',
            'actor_id' => $receiver->id,
        ]);
    }

    public function test_assign_422s_on_wrong_status(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_ASSIGNED);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/assign")
            ->assertStatus(422)
            ->assertJsonPath('errors.current_status', 'assigned')
            ->assertJsonPath('errors.expected_status', 'batched');
    }

    public function test_assign_404s_for_other_branch(): void
    {
        $branch = $this->branch();
        $otherBranch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($otherBranch);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/assign")
            ->assertStatus(404);
    }

    // ─── dispatch ─────────────────────────────────────────────
    public function test_dispatch_transitions_assigned_to_dispatched(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_ASSIGNED);
        $delivery->update(['dispatcher_id' => $receiver->id]);

        $response = $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/dispatch", [
                'provider_name' => 'Kilimanjaro Express',
                'provider_type' => 'bus',
                'ticket_number' => 'TKT-1234',
                'route_from' => 'Dar es Salaam',
                'route_to' => 'Arusha',
            ]);

        $response
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'dispatched')
            ->assertJsonPath('data.dispatcher_ticket.provider_name', 'Kilimanjaro Express')
            ->assertJsonPath('data.dispatcher_ticket.ticket_number', 'TKT-1234');

        $this->assertDatabaseHas('deliveries', [
            'id' => $delivery->id,
            'status' => 'dispatched',
        ]);
        $this->assertNotNull($delivery->fresh()->dispatched_at);
        $this->assertDatabaseHas('dispatcher_tickets', [
            'delivery_id' => $delivery->id,
            'dispatcher_id' => $receiver->id,
            'ticket_number' => 'TKT-1234',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'delivery.dispatched',
            'actor_id' => $receiver->id,
        ]);
    }

    public function test_dispatch_inherits_transport_fare_from_bus_cargo_fare(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional(
            $branch,
            Delivery::STATUS_ASSIGNED,
            busFare: 4500,
        );
        $delivery->update(['dispatcher_id' => $receiver->id]);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/dispatch", [
                'provider_name' => 'Express Bus',
                'provider_type' => 'bus',
                'ticket_number' => 'TKT-1',
                'route_from' => 'DSM',
                'route_to' => 'Arusha',
            ])
            ->assertStatus(200);

        $ticket = DispatcherTicket::where('delivery_id', $delivery->id)->first();
        $this->assertSame(4500.0, (float) $ticket->transport_fare);
    }

    public function test_dispatch_allows_explicit_transport_fare_override(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional(
            $branch,
            Delivery::STATUS_ASSIGNED,
            busFare: 3500,
        );
        $delivery->update(['dispatcher_id' => $receiver->id]);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/dispatch", [
                'provider_name' => 'Express Bus',
                'provider_type' => 'bus',
                'ticket_number' => 'TKT-1',
                'route_from' => 'DSM',
                'route_to' => 'Arusha',
                'transport_fare' => 5000,
            ])
            ->assertStatus(200);

        $ticket = DispatcherTicket::where('delivery_id', $delivery->id)->first();
        $this->assertSame(5000.0, (float) $ticket->transport_fare);
    }

    public function test_dispatch_422s_when_delivery_is_still_pending_payment(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_PENDING_PAYMENT);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/dispatch", [
                'provider_name' => 'X',
                'provider_type' => 'bus',
                'ticket_number' => 'TKT-1',
                'route_from' => 'A',
                'route_to' => 'B',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.current_status', 'pending_payment')
            ->assertJsonPath(
                'errors.expected_status',
                'paid, batched, assigned',
            );
    }

    public function test_dispatch_validates_provider_fields(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_ASSIGNED);
        $delivery->update(['dispatcher_id' => $receiver->id]);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/dispatch", [])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => [
                'provider_name',
                'provider_type',
                'route_from',
                'route_to',
            ]]);
    }

    public function test_dispatch_accepts_missing_ticket_number(): void
    {
        $branch = $this->branch();
        $manager = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_PAID);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/dispatch", [
                'provider_name' => 'Kilimanjaro Express',
                'provider_type' => DispatcherTicket::PROVIDER_BUS,
                'route_from' => 'Dar es Salaam',
                'route_to' => 'Arusha',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', Delivery::STATUS_DISPATCHED)
            ->assertJsonPath('data.dispatcher_ticket.ticket_number', null);

        $this->assertDatabaseHas('dispatcher_tickets', [
            'delivery_id' => $delivery->id,
            'ticket_number' => null,
        ]);
    }

    // ─── confirmArrival (9.5) ─────────────────────────────────
    public function test_confirm_arrival_transitions_dispatched_to_delivered(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_DISPATCHED);
        $delivery->update([
            'dispatcher_id' => $receiver->id,
            'dispatched_at' => now()->subHours(6),
        ]);

        $response = $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/confirm-arrival");

        $response
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'delivered');

        $fresh = $delivery->fresh();
        $this->assertSame('delivered', $fresh->status);
        $this->assertNotNull($fresh->delivered_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'delivery.arrived_at_destination',
            'actor_id' => $receiver->id,
        ]);
    }

    public function test_confirm_arrival_422s_on_wrong_status(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_ASSIGNED);
        $delivery->update(['dispatcher_id' => $receiver->id]);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/confirm-arrival")
            ->assertStatus(422)
            ->assertJsonPath('errors.current_status', 'assigned')
            ->assertJsonPath('errors.expected_status', 'dispatched');
    }

    public function test_confirm_arrival_404s_for_other_branch(): void
    {
        $branch = $this->branch();
        $otherBranch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($otherBranch, Delivery::STATUS_DISPATCHED);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/confirm-arrival")
            ->assertStatus(404);
    }

    public function test_confirm_arrival_requires_dispatcher_flag(): void
    {
        $branch = $this->branch();
        $plainReceiver = User::factory()->role(Role::RECEIVER)->create([
            'branch_id' => $branch->id,
            'dispatcher_enabled' => false,
        ]);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_DISPATCHED);

        $this->actingAs($plainReceiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/confirm-arrival")
            ->assertStatus(403);
    }

    public function test_confirm_arrival_records_delivered_at_timestamp(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_DISPATCHED);
        $delivery->update([
            'dispatcher_id' => $receiver->id,
            'dispatched_at' => now()->subDays(2),
        ]);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/confirm-arrival")
            ->assertStatus(200);

        $fresh = $delivery->fresh();
        $this->assertNotNull($fresh->delivered_at);
        // delivered_at should be essentially "now", not the dispatched_at
        $this->assertTrue(
            $fresh->delivered_at->isAfter($fresh->dispatched_at),
            'delivered_at should be later than dispatched_at',
        );
    }

    // ─── ticket ───────────────────────────────────────────────
    public function test_ticket_returns_existing_ticket(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_DISPATCHED);
        DispatcherTicket::factory()->create([
            'delivery_id' => $delivery->id,
            'dispatcher_id' => $receiver->id,
            'ticket_number' => 'TKT-EXIST',
        ]);

        $this->actingAs($receiver, 'api')
            ->getJson("/api/v1/manager/regional/{$delivery->id}/ticket")
            ->assertStatus(200)
            ->assertJsonPath('data.ticket_number', 'TKT-EXIST');
    }

    public function test_ticket_404s_when_none_exists(): void
    {
        $branch = $this->branch();
        $receiver = $this->manager($branch);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_ASSIGNED);

        $this->actingAs($receiver, 'api')
            ->getJson("/api/v1/manager/regional/{$delivery->id}/ticket")
            ->assertStatus(404);
    }

    public function test_manager_can_complete_regional_dispatch_for_own_branch(): void
    {
        $branch = $this->branch();
        $manager = User::factory()->role(Role::MANAGER)->create([
            'branch_id' => $branch->id,
            'dispatcher_enabled' => false,
        ]);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_PAID);

        $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/regional')
            ->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $delivery->id)
            ->assertJsonPath('data.data.0.status', Delivery::STATUS_PAID);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/regional/{$delivery->id}/dispatch", [
                'provider_name' => 'Kilimanjaro Express',
                'provider_type' => DispatcherTicket::PROVIDER_BUS,
                'ticket_number' => 'MGR-TKT-123',
                'route_from' => 'Dar es Salaam',
                'route_to' => 'Arusha',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', Delivery::STATUS_DISPATCHED)
            ->assertJsonPath(
                'data.dispatcher_ticket.ticket_number',
                'MGR-TKT-123',
            );

        $this->actingAs($manager, 'api')
            ->postJson(
                "/api/v1/manager/regional/{$delivery->id}/confirm-arrival",
            )
            ->assertStatus(200)
            ->assertJsonPath('data.status', Delivery::STATUS_DELIVERED);

        $this->assertDatabaseHas('deliveries', [
            'id' => $delivery->id,
            'status' => Delivery::STATUS_DELIVERED,
            'dispatcher_id' => $manager->id,
        ]);
    }

    public function test_manager_regional_operations_are_scoped_to_their_branch(): void
    {
        $managerBranch = $this->branch();
        $otherBranchDelivery = $this->makeRegional($this->branch());
        $manager = User::factory()->role(Role::MANAGER)->create([
            'branch_id' => $managerBranch->id,
            'dispatcher_enabled' => false,
        ]);

        $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/regional')
            ->assertStatus(200)
            ->assertJsonPath('data.total', 0);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/regional/{$otherBranchDelivery->id}/dispatch", [
                'provider_name' => 'Kilimanjaro Express',
                'provider_type' => DispatcherTicket::PROVIDER_BUS,
                'ticket_number' => 'MGR-TKT-404',
                'route_from' => 'Dar es Salaam',
                'route_to' => 'Arusha',
            ])
            ->assertStatus(404);
    }

    public function test_receiver_cannot_access_manager_regional_routes(): void
    {
        $branch = $this->branch();
        $receiver = User::factory()->role(Role::RECEIVER)->create([
            'branch_id' => $branch->id,
            'dispatcher_enabled' => true,
        ]);

        $this->actingAs($receiver, 'api')
            ->getJson('/api/v1/manager/regional')
            ->assertStatus(403);
    }

    public function test_receiver_cannot_assign_regional_delivery(): void
    {
        $branch = $this->branch();
        $receiver = User::factory()->role(Role::RECEIVER)->create([
            'branch_id' => $branch->id,
            'dispatcher_enabled' => true,
        ]);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_BATCHED);

        $this->actingAs($receiver, 'api')
            ->postJson("/api/v1/receiver/regional/{$delivery->id}/assign")
            ->assertStatus(403)
            ->assertJsonPath(
                'message',
                'Regional dispatch operations are managed by branch managers.',
            );
    }

    public function test_dispatcher_enabled_receiver_can_read_regional_history(): void
    {
        $branch = $this->branch();
        $receiver = User::factory()->role(Role::RECEIVER)->create([
            'branch_id' => $branch->id,
            'dispatcher_enabled' => true,
        ]);
        $delivery = $this->makeRegional($branch, Delivery::STATUS_DISPATCHED);

        $this->actingAs($receiver, 'api')
            ->getJson('/api/v1/receiver/regional?status=dispatched')
            ->assertStatus(200)
            ->assertJsonPath('data.data.0.id', $delivery->id);
    }
}
