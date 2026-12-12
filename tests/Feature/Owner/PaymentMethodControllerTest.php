<?php

namespace Tests\Feature\Owner;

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

    protected function owner(): User
    {
        return User::factory()->role(Role::OWNER)->create();
    }

    protected function manager(): User
    {
        return User::factory()->role(Role::MANAGER)->create();
    }

    // ─── Authorization ────────────────────────────────────────
    public function test_all_endpoints_require_authentication(): void
    {
        $method = PaymentMethod::where('slug', 'cash')->firstOrFail();

        $this->getJson('/api/v1/owner/payment-methods')->assertStatus(401);
        $this->postJson('/api/v1/owner/payment-methods', ['name' => 'X'])->assertStatus(401);
        $this->putJson("/api/v1/owner/payment-methods/{$method->id}", [])->assertStatus(401);
        $this->deleteJson("/api/v1/owner/payment-methods/{$method->id}")->assertStatus(401);
    }

    public function test_all_endpoints_reject_non_owner_roles(): void
    {
        $manager = $this->manager();
        $method = PaymentMethod::where('slug', 'cash')->firstOrFail();

        $this->actingAs($manager, 'api')
            ->getJson('/api/v1/owner/payment-methods')->assertStatus(403);
        $this->actingAs($manager, 'api')
            ->postJson('/api/v1/owner/payment-methods', ['name' => 'Savings'])->assertStatus(403);
        $this->actingAs($manager, 'api')
            ->putJson("/api/v1/owner/payment-methods/{$method->id}", ['name' => 'X'])->assertStatus(403);
        $this->actingAs($manager, 'api')
            ->deleteJson("/api/v1/owner/payment-methods/{$method->id}")->assertStatus(403);
    }

    // ─── index ────────────────────────────────────────────────
    public function test_index_returns_seeded_methods(): void
    {
        $response = $this->actingAs($this->owner(), 'api')
            ->getJson('/api/v1/owner/payment-methods');

        $response
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'name', 'slug', 'description', 'is_system', 'is_active'],
                ],
            ]);

        $clickpesa = collect($response->json('data'))->firstWhere('slug', 'clickpesa');
        $this->assertTrue($clickpesa['is_system']);
    }

    // ─── store ────────────────────────────────────────────────
    public function test_store_creates_custom_method_with_generated_slug(): void
    {
        $response = $this->actingAs($this->owner(), 'api')
            ->postJson('/api/v1/owner/payment-methods', [
                'name' => 'Direct Lipa Namba',
                'description' => 'Pay directly to our Lipa number.',
                'payment_number' => '0754123456',
                'payment_name' => 'ODS Logistics Ltd',
            ]);

        $response
            ->assertStatus(201)
            ->assertJsonPath('data.slug', 'direct_lipa_namba')
            ->assertJsonPath('data.payment_number', '0754123456')
            ->assertJsonPath('data.payment_name', 'ODS Logistics Ltd')
            ->assertJsonPath('data.is_system', false)
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('payment_methods', [
            'slug' => 'direct_lipa_namba',
            'payment_number' => '0754123456',
            'payment_name' => 'ODS Logistics Ltd',
            'is_system' => false,
        ]);
    }

    public function test_store_generates_unique_slug_on_collision(): void
    {
        PaymentMethod::create([
            'name' => 'Bank Transfer',
            'slug' => 'bank_transfer',
            'is_system' => false,
            'is_active' => true,
        ]);

        // Different name, same derived slug → numeric suffix kicks in.
        $this->actingAs($this->owner(), 'api')
            ->postJson('/api/v1/owner/payment-methods', ['name' => 'Bank Transfer!'])
            ->assertStatus(201)
            ->assertJsonPath('data.slug', 'bank_transfer_2');
    }

    public function test_store_validates_name(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner, 'api')
            ->postJson('/api/v1/owner/payment-methods', [])
            ->assertStatus(422);

        $this->actingAs($owner, 'api')
            ->postJson('/api/v1/owner/payment-methods', ['name' => 'Cash'])
            ->assertStatus(422); // duplicate name
    }

    // ─── update ───────────────────────────────────────────────
    public function test_update_renames_and_describes_custom_method(): void
    {
        $method = PaymentMethod::where('slug', 'cash')->firstOrFail();

        $response = $this->actingAs($this->owner(), 'api')
            ->putJson("/api/v1/owner/payment-methods/{$method->id}", [
                'name' => 'Cash at Branch',
                'description' => 'Hand cash to the branch cashier.',
                'payment_number' => '0712345678',
                'payment_name' => 'Branch Cashier',
            ]);

        $response
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Cash at Branch')
            ->assertJsonPath('data.payment_number', '0712345678')
            ->assertJsonPath('data.payment_name', 'Branch Cashier')
            ->assertJsonPath('data.slug', 'cash'); // slug is immutable
    }

    public function test_update_can_clear_payment_destination(): void
    {
        $method = PaymentMethod::where('slug', 'cash')->firstOrFail();
        $method->update(['payment_number' => '0712345678', 'payment_name' => 'X']);

        $this->actingAs($this->owner(), 'api')
            ->putJson("/api/v1/owner/payment-methods/{$method->id}", [
                'payment_number' => null,
                'payment_name' => null,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.payment_number', null)
            ->assertJsonPath('data.payment_name', null);
    }

    public function test_update_toggles_active_state(): void
    {
        $method = PaymentMethod::where('slug', 'cash')->firstOrFail();

        $this->actingAs($this->owner(), 'api')
            ->putJson("/api/v1/owner/payment-methods/{$method->id}", ['is_active' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse($method->fresh()->is_active);
    }

    public function test_update_allows_toggling_system_method(): void
    {
        $method = PaymentMethod::where('slug', PaymentMethod::SLUG_CLICKPESA)->firstOrFail();

        $this->actingAs($this->owner(), 'api')
            ->putJson("/api/v1/owner/payment-methods/{$method->id}", ['is_active' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);
    }

    public function test_update_rejects_renaming_system_method(): void
    {
        $method = PaymentMethod::where('slug', PaymentMethod::SLUG_CLICKPESA)->firstOrFail();

        $this->actingAs($this->owner(), 'api')
            ->putJson("/api/v1/owner/payment-methods/{$method->id}", [
                'name' => 'Something Else',
            ])
            ->assertStatus(422);

        $this->assertSame('ClickPesa', $method->fresh()->name);
    }

    public function test_update_rejects_changing_system_method_destination(): void
    {
        $method = PaymentMethod::where('slug', PaymentMethod::SLUG_CLICKPESA)->firstOrFail();

        $this->actingAs($this->owner(), 'api')
            ->putJson("/api/v1/owner/payment-methods/{$method->id}", [
                'payment_number' => '999',
            ])
            ->assertStatus(422);
    }

    // ─── destroy ──────────────────────────────────────────────
    public function test_destroy_deletes_custom_method(): void
    {
        $method = PaymentMethod::factory()->create();

        $this->actingAs($this->owner(), 'api')
            ->deleteJson("/api/v1/owner/payment-methods/{$method->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('payment_methods', ['id' => $method->id]);
    }

    public function test_destroy_rejects_system_method(): void
    {
        $method = PaymentMethod::where('slug', PaymentMethod::SLUG_CLICKPESA)->firstOrFail();

        $this->actingAs($this->owner(), 'api')
            ->deleteJson("/api/v1/owner/payment-methods/{$method->id}")
            ->assertStatus(422);

        $this->assertDatabaseHas('payment_methods', ['id' => $method->id]);
    }

    public function test_system_method_cannot_be_force_deleted_via_model(): void
    {
        $method = PaymentMethod::where('slug', PaymentMethod::SLUG_CLICKPESA)->firstOrFail();

        $this->assertFalse($method->delete());
        $this->assertDatabaseHas('payment_methods', ['id' => $method->id]);
    }
}
