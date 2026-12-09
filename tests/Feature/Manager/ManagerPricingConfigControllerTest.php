<?php

namespace Tests\Feature\Manager;

use App\Models\PricingConfig;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PricingConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagerPricingConfigControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder)->run();
        (new PricingConfigSeeder)->run();
    }

    private function manager(): User
    {
        return User::factory()->role(Role::MANAGER)->create();
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'local_rate_per_km' => 600,
            'local_minimum_fee' => 1200,
            'local_rounding_increment' => 100,
            'regional_base_fee' => 3000,
            'regional_minimum_fee' => 2500,
            'regional_rounding_increment' => 500,
        ], $overrides);
    }

    public function test_show_exposes_only_local_and_regional_delivery_pricing(): void
    {
        $manager = $this->manager();

        $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/pricing-config')
            ->assertOk()
            ->assertJsonPath('data.local_rate_per_km', 500)
            ->assertJsonPath('data.regional_base_fee', 2000)
            ->assertJsonPath('data.regional_rounding_increment', 500)
            ->assertJsonMissingPath('data.reward_tier1_threshold')
            ->assertJsonMissingPath('data.dispatcher_flat_fee');
    }

    public function test_update_changes_delivery_rates_and_preserves_owner_only_fields(): void
    {
        $manager = $this->manager();
        $before = PricingConfig::current();

        $this->actingAs($manager, 'api')
            ->putJson('/api/v1/manager/pricing-config', $this->validPayload([
                'dispatcher_flat_fee' => 999999,
                'reward_tier1_threshold' => 999,
            ]))
            ->assertOk()
            ->assertJsonPath('data.local_rate_per_km', 600)
            ->assertJsonMissingPath('data.reward_tier1_threshold');

        $after = PricingConfig::current()->fresh();
        $this->assertSame(600.0, $after->local_rate_per_km);
        $this->assertSame(3000.0, $after->regional_base_fee);
        $this->assertSame($before->dispatcher_flat_fee, $after->dispatcher_flat_fee);
        $this->assertSame($before->reward_tier1_threshold, $after->reward_tier1_threshold);
        $this->assertSame($manager->id, $after->updated_by);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $manager->id,
            'action' => 'manager.pricing_config.updated',
        ]);
    }

    public function test_update_rejects_invalid_pricing_and_requires_every_delivery_field(): void
    {
        $manager = $this->manager();
        $originalRate = PricingConfig::current()->local_rate_per_km;

        $this->actingAs($manager, 'api')
            ->putJson('/api/v1/manager/pricing-config', [])
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['local_rate_per_km']]);

        $this->actingAs($manager, 'api')
            ->putJson('/api/v1/manager/pricing-config', $this->validPayload([
                'regional_base_fee' => -1,
            ]))
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['regional_base_fee']]);

        $this->assertSame($originalRate, PricingConfig::current()->local_rate_per_km);
    }

    public function test_pricing_endpoints_require_manager_role_and_authentication(): void
    {
        $this->getJson('/api/v1/manager/pricing-config')->assertUnauthorized();

        $owner = User::factory()->role(Role::OWNER)->create();
        $this->actingAs($owner, 'api')
            ->getJson('/api/v1/manager/pricing-config')
            ->assertForbidden();
    }
}
