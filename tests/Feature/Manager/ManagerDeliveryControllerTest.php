<?php

namespace Tests\Feature\Manager;

use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DispatcherTicket;
use App\Models\Role;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\Verification\VerificationCodeService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagerDeliveryControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder)->run();
    }

    protected function manager(?Branch $branch = null): User
    {
        $branch ??= Branch::factory()->create();

        return User::factory()->role(Role::MANAGER)->atBranch($branch)->create();
    }

    protected function deliveryFor(Branch $branch, array $overrides = []): Delivery
    {
        $distributor = User::factory()->role(Role::DISTRIBUTOR)->create();

        return Delivery::factory()->create(array_merge([
            'distributor_id' => $distributor->id,
            'pickup_branch_id' => $branch->id,
        ], $overrides));
    }

    // ─── Auth ─────────────────────────────────────────────────
    public function test_requires_authentication(): void
    {
        $this->getJson('/api/v1/manager/deliveries')->assertStatus(401);
    }

    public function test_rejects_non_manager_roles(): void
    {
        $owner = User::factory()->role(Role::OWNER)->create();
        $this->actingAs($owner, 'api')->getJson('/api/v1/manager/deliveries')->assertStatus(403);
    }

    // ─── index ────────────────────────────────────────────────
    public function test_index_returns_only_own_branch_deliveries(): void
    {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        $manager = $this->manager($own);

        $this->deliveryFor($own, ['tracking_id' => 'ODS-OWN-1']);
        $this->deliveryFor($own, ['tracking_id' => 'ODS-OWN-2']);
        $this->deliveryFor($other, ['tracking_id' => 'ODS-OTHER-1']);

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/deliveries');

        $response->assertStatus(200);
        $trackingIds = array_column($response->json('data.data'), 'tracking_id');
        $this->assertContains('ODS-OWN-1', $trackingIds);
        $this->assertContains('ODS-OWN-2', $trackingIds);
        $this->assertNotContains('ODS-OTHER-1', $trackingIds);
    }

    public function test_index_filters_by_status(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $this->deliveryFor($branch, ['status' => Delivery::STATUS_PAID]);
        $this->deliveryFor($branch, ['status' => Delivery::STATUS_DELIVERED]);

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/deliveries?status=paid');

        $this->assertCount(1, $response->json('data.data'));
        $this->assertSame('paid', $response->json('data.data.0.status'));
    }

    public function test_index_filters_by_service_type(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $this->deliveryFor($branch, ['service_type' => Delivery::SERVICE_RECEIVE]);
        $this->deliveryFor($branch, ['service_type' => Delivery::SERVICE_REGIONAL]);

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/deliveries?service_type=regional');

        $this->assertCount(1, $response->json('data.data'));
        $this->assertSame('regional', $response->json('data.data.0.service_type'));
    }

    public function test_index_includes_items(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $delivery = $this->deliveryFor($branch);
        DeliveryItem::factory()->for($delivery)->create([
            'product_name' => 'Salmon Oil',
            'product_code' => 'SLM-001',
            'quantity' => 2,
        ]);

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/deliveries');

        $this->assertCount(1, $response->json('data.data.0.items'));
        $this->assertSame('Salmon Oil', $response->json('data.data.0.items.0.product_name'));
    }

    public function test_index_includes_contacts_and_regional_dispatch_record(): void
    {
        $branch = Branch::factory()->create([
            'name' => 'Kariakoo Branch',
            'address' => 'Market Street',
        ]);
        $manager = $this->manager($branch);
        $distributor = User::factory()->role(Role::DISTRIBUTOR)->create([
            'name' => 'Asha Distributor',
            'phone' => '0711111111',
        ]);
        $delivery = Delivery::factory()->create([
            'distributor_id' => $distributor->id,
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_REGIONAL,
            'status' => Delivery::STATUS_DISPATCHED,
            'recipient_name' => 'Neema Recipient',
            'recipient_phone' => '0722222222',
            'destination_region' => 'Mwanza',
            'destination_district' => 'Nyamagana',
            'destination_bus_stop' => 'Buzuruga',
        ]);
        DispatcherTicket::factory()
            ->for($delivery)
            ->create([
                'dispatcher_id' => $manager->id,
                'provider_name' => 'Kilimanjaro Express',
                'ticket_number' => 'TKT-REG-100',
                'route_from' => 'Dar es Salaam',
                'route_to' => 'Mwanza',
                'transport_fare' => 4200,
            ]);

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/deliveries?service_type=regional');

        $response
            ->assertOk()
            ->assertJsonPath('data.data.0.distributor.name', 'Asha Distributor')
            ->assertJsonPath('data.data.0.distributor.phone', '0711111111')
            ->assertJsonPath('data.data.0.pickup_branch.name', 'Kariakoo Branch')
            ->assertJsonPath(
                'data.data.0.pickup_branch.address',
                'Market Street',
            )
            ->assertJsonPath('data.data.0.recipient_name', 'Neema Recipient')
            ->assertJsonPath('data.data.0.recipient_phone', '0722222222')
            ->assertJsonPath(
                'data.data.0.dispatcher_ticket.ticket_number',
                'TKT-REG-100',
            )
            ->assertJsonPath(
                'data.data.0.dispatcher_ticket.dispatcher.name',
                $manager->name,
            );
    }

    // ─── show ─────────────────────────────────────────────────
    public function test_show_returns_delivery_in_own_branch(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $delivery = $this->deliveryFor($branch, ['tracking_id' => 'ODS-SHOW-1']);

        $response = $this->actingAs($manager, 'api')
            ->getJson("/api/v1/manager/deliveries/{$delivery->id}");

        $response
            ->assertStatus(200)
            ->assertJsonPath('data.tracking_id', 'ODS-SHOW-1');
    }

    public function test_index_filters_by_multiple_statuses(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $this->deliveryFor($branch, ['status' => Delivery::STATUS_PAID]);
        $this->deliveryFor($branch, ['status' => Delivery::STATUS_PICKED_UP]);
        $this->deliveryFor($branch, ['status' => Delivery::STATUS_DISPATCHED]);
        $this->deliveryFor($branch, ['status' => Delivery::STATUS_DELIVERED]);

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/deliveries?status=paid,picked_up,dispatched');

        $response->assertStatus(200);
        $this->assertCount(3, $response->json('data.data'));
        $this->assertNotContains(
            'delivered',
            array_column($response->json('data.data'), 'status'),
        );
    }

    public function test_show_returns_404_for_other_branch_delivery(): void
    {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        $manager = $this->manager($own);
        $delivery = $this->deliveryFor($other);

        $this->actingAs($manager, 'api')
            ->getJson("/api/v1/manager/deliveries/{$delivery->id}")
            ->assertStatus(404);
    }

    public function test_manager_can_read_only_the_pickup_code_for_own_branch(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $distributor = User::factory()->role(Role::DISTRIBUTOR)->create();
        $delivery = $this->deliveryFor($branch, [
            'distributor_id' => $distributor->id,
        ]);

        [, $managerCode] = app(VerificationCodeService::class)->issueForDelivery(
            $delivery,
            VerificationCode::TYPE_DISTRIBUTOR,
            $distributor,
        );
        app(VerificationCodeService::class)->issueForDelivery(
            $delivery,
            VerificationCode::TYPE_RECIPIENT,
            $distributor,
        );

        $response = $this->actingAs($manager, 'api')
            ->getJson(
                "/api/v1/manager/deliveries/{$delivery->id}/verification-code",
            );

        $response->assertOk()
            ->assertJsonPath('data.has_code', true)
            ->assertJsonPath('data.requires_replacement', false)
            ->assertJsonPath('data.manager_code.code', $managerCode);
        $data = $response->json('data');
        $this->assertArrayNotHasKey('recipient', $data);
        $this->assertArrayNotHasKey('recipient_code', $data);
        $this->assertSame(
            2,
            VerificationCode::where('delivery_id', $delivery->id)->count(),
        );
    }

    public function test_manager_cannot_read_code_for_another_branch(): void
    {
        $manager = $this->manager(Branch::factory()->create());
        $otherBranch = Branch::factory()->create();
        $delivery = $this->deliveryFor($otherBranch);

        $this->actingAs($manager, 'api')
            ->getJson(
                "/api/v1/manager/deliveries/{$delivery->id}/verification-code",
            )
            ->assertNotFound();
    }

    public function test_non_manager_cannot_read_manager_code(): void
    {
        $branch = Branch::factory()->create();
        $rider = User::factory()->role(Role::RIDER)->create();
        $delivery = $this->deliveryFor($branch);

        $this->actingAs($rider, 'api')
            ->getJson(
                "/api/v1/manager/deliveries/{$delivery->id}/verification-code",
            )
            ->assertForbidden();
    }
}
