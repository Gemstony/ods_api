<?php

namespace Tests\Feature\Distributor;

use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentMethodControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder)->run();
        (new PaymentMethodSeeder)->run();
    }

    protected function distributor(): User
    {
        return User::factory()->role(Role::DISTRIBUTOR)->create();
    }

    // ─── Authorization ────────────────────────────────────────
    public function test_index_requires_authentication(): void
    {
        $this->getJson('/api/v1/distributor/payment-methods')->assertStatus(401);
    }

    public function test_index_rejects_non_distributor_roles(): void
    {
        $owner = User::factory()->role(Role::OWNER)->create();
        $manager = User::factory()->role(Role::MANAGER)->create();

        $this->actingAs($owner, 'api')
            ->getJson('/api/v1/distributor/payment-methods')->assertStatus(403);
        $this->actingAs($manager, 'api')
            ->getJson('/api/v1/distributor/payment-methods')->assertStatus(403);
    }

    // ─── index ────────────────────────────────────────────────
    public function test_index_returns_active_methods_with_destination_details(): void
    {
        $response = $this->actingAs($this->distributor(), 'api')
            ->getJson('/api/v1/distributor/payment-methods');

        $response
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'slug',
                        'description',
                        'payment_number',
                        'payment_name',
                        'is_system',
                        'is_active',
                    ],
                ],
            ]);

        $manual = collect($response->json('data'))->firstWhere('slug', 'manual');
        $this->assertNotNull($manual['payment_number']);
        $this->assertNotNull($manual['payment_name']);
    }

    public function test_index_hides_inactive_methods(): void
    {
        $disabled = PaymentMethod::factory()->create(['is_active' => false]);

        $response = $this->actingAs($this->distributor(), 'api')
            ->getJson('/api/v1/distributor/payment-methods');

        $response->assertStatus(200);
        $this->assertNull(
            collect($response->json('data'))->firstWhere('id', $disabled->id),
        );
    }
}
