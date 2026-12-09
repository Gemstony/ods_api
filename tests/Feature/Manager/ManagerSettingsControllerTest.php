<?php

namespace Tests\Feature\Manager;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagerSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder)->run();
        (new SettingsSeeder)->run();
    }

    private function manager(): User
    {
        return User::factory()->role(Role::MANAGER)->create();
    }

    public function test_index_returns_only_batching_and_location_settings(): void
    {
        $manager = $this->manager();

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/settings');

        $response
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'batching' => [['key', 'value', 'category']],
                    'location' => [['key', 'value', 'category']],
                ],
            ])
            ->assertJsonMissingPath('data.security')
            ->assertJsonMissingPath('data.app');
    }

    public function test_bulk_update_persists_allowed_operational_settings(): void
    {
        $manager = $this->manager();

        $response = $this->actingAs($manager, 'api')
            ->putJson('/api/v1/manager/settings', [
                'settings' => [
                    ['key' => 'batching.enabled', 'value' => false],
                    ['key' => 'location.pickup_radius_km', 'value' => 8.5],
                ],
            ]);

        $response->assertOk();
        $this->assertFalse(Setting::get('batching.enabled'));
        $this->assertSame(8.5, Setting::get('location.pickup_radius_km'));
        $this->assertSame(
            $manager->id,
            Setting::query()->where('key', 'batching.enabled')->value('updated_by'),
        );
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $manager->id,
            'action' => 'manager.settings.bulk_updated',
        ]);
    }

    public function test_bulk_update_rejects_settings_outside_manager_allowlist(): void
    {
        $manager = $this->manager();
        $original = Setting::get('app.maintenance_mode');

        $this->actingAs($manager, 'api')
            ->putJson('/api/v1/manager/settings', [
                'settings' => [
                    ['key' => 'app.maintenance_mode', 'value' => true],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['settings.0.key']]);

        $this->assertSame($original, Setting::get('app.maintenance_mode'));
    }

    public function test_bulk_update_rejects_invalid_values_atomically(): void
    {
        $manager = $this->manager();
        $original = Setting::get('batching.window_minutes');

        $this->actingAs($manager, 'api')
            ->putJson('/api/v1/manager/settings', [
                'settings' => [
                    ['key' => 'batching.window_minutes', 'value' => 25],
                    ['key' => 'location.assignment_timeout_minutes', 'value' => 0],
                ],
            ])
            ->assertUnprocessable();

        $this->assertSame($original, Setting::get('batching.window_minutes'));
    }

    public function test_settings_endpoints_require_manager_role_and_authentication(): void
    {
        $this->getJson('/api/v1/manager/settings')->assertUnauthorized();

        $owner = User::factory()->role(Role::OWNER)->create();
        $this->actingAs($owner, 'api')
            ->getJson('/api/v1/manager/settings')
            ->assertForbidden();
    }
}
