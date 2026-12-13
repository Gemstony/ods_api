<?php

namespace Tests\Feature\ManualPayments;

use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PricingConfigSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualPaymentControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder)->run();
        (new PricingConfigSeeder)->run();
        (new SettingsSeeder)->run();
    }

    protected function distributor(): User
    {
        return User::factory()->role(Role::DISTRIBUTOR)->create();
    }

    protected function manager(Branch $branch): User
    {
        return User::factory()->role(Role::MANAGER)->create(['branch_id' => $branch->id]);
    }

    protected function delivery(User $distributor, Branch $branch): Delivery
    {
        return Delivery::factory()->create([
            'distributor_id' => $distributor->id,
            'pickup_branch_id' => $branch->id,
            'service_type' => Delivery::SERVICE_RECEIVE,
            'status' => Delivery::STATUS_PENDING_PAYMENT,
            'total_amount' => 5000,
            'currency' => 'TZS',
        ]);
    }

    protected function makePendingManualPayment(Delivery $delivery, User $distributor): Payment
    {
        return Payment::create([
            'delivery_id' => $delivery->id,
            'stage' => Payment::STAGE_FULL,
            'amount' => 5000,
            'currency' => 'TZS',
            'method' => Payment::METHOD_CASH,
            'status' => Payment::STATUS_PENDING,
            'initiated_by' => $distributor->id,
            'initiated_at' => now(),
        ]);
    }

    // ─── Distributor manual ─────────────────────────────────
    public function test_distributor_manual_creates_pending_payment(): void
    {
        $distributor = $this->distributor();
        $branch = Branch::factory()->create();
        $delivery = $this->delivery($distributor, $branch);

        $response = $this->actingAs($distributor, 'api')
            ->postJson('/api/v1/distributor/payments/manual', [
                'delivery_id' => $delivery->id,
                'method' => 'cash',
                'notes' => 'Paid at branch reception',
            ]);

        $response
            ->assertStatus(201)
            ->assertJsonPath('data.method', 'cash')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.delivery_status', 'pending_payment');
    }

    public function test_distributor_manual_with_payment_method_records_proof(): void
    {
        $distributor = $this->distributor();
        $branch = Branch::factory()->create();
        $delivery = $this->delivery($distributor, $branch);
        $method = PaymentMethod::factory()->create([
            'name' => 'Bank Transfer',
            'slug' => 'bank_transfer',
        ]);

        $response = $this->actingAs($distributor, 'api')
            ->postJson('/api/v1/distributor/payments/manual', [
                'delivery_id' => $delivery->id,
                'payment_method_id' => $method->id,
                'amount' => 5000,
                'payer_name' => 'Juma Abdalla',
                'payment_reference' => 'TXN123456',
            ]);

        $response
            ->assertStatus(201)
            ->assertJsonPath('data.method', 'manual')
            ->assertJsonPath('data.payment_method_id', $method->id)
            ->assertJsonPath('data.payment_method_name', 'Bank Transfer')
            ->assertJsonPath('data.payer_name', 'Juma Abdalla')
            ->assertJsonPath('data.payment_reference', 'TXN123456')
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('payments', [
            'delivery_id' => $delivery->id,
            'payment_method_id' => $method->id,
            'payer_name' => 'Juma Abdalla',
            'payment_reference' => 'TXN123456',
            'amount' => 5000,
        ]);
    }

    public function test_distributor_manual_cash_slug_maps_to_cash_method(): void
    {
        $distributor = $this->distributor();
        $branch = Branch::factory()->create();
        $delivery = $this->delivery($distributor, $branch);
        $method = PaymentMethod::factory()->create(['slug' => 'cash']);

        $this->actingAs($distributor, 'api')
            ->postJson('/api/v1/distributor/payments/manual', [
                'delivery_id' => $delivery->id,
                'payment_method_id' => $method->id,
                'amount' => 5000,
                'payer_name' => 'Juma Abdalla',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.method', 'cash');
    }

    public function test_distributor_manual_requires_proof_with_payment_method(): void
    {
        $distributor = $this->distributor();
        $branch = Branch::factory()->create();
        $delivery = $this->delivery($distributor, $branch);
        $method = PaymentMethod::factory()->create();

        $this->actingAs($distributor, 'api')
            ->postJson('/api/v1/distributor/payments/manual', [
                'delivery_id' => $delivery->id,
                'payment_method_id' => $method->id,
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['amount', 'payer_name']]);
    }

    public function test_distributor_manual_rejects_inactive_payment_method(): void
    {
        $distributor = $this->distributor();
        $branch = Branch::factory()->create();
        $delivery = $this->delivery($distributor, $branch);
        $method = PaymentMethod::factory()->inactive()->create();

        $this->actingAs($distributor, 'api')
            ->postJson('/api/v1/distributor/payments/manual', [
                'delivery_id' => $delivery->id,
                'payment_method_id' => $method->id,
                'amount' => 5000,
                'payer_name' => 'Juma Abdalla',
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['payment_method_id']]);
    }

    public function test_distributor_manual_rejects_system_payment_method(): void
    {
        $distributor = $this->distributor();
        $branch = Branch::factory()->create();
        $delivery = $this->delivery($distributor, $branch);
        $method = PaymentMethod::factory()->system()->create([
            'slug' => 'clickpesa',
        ]);

        $this->actingAs($distributor, 'api')
            ->postJson('/api/v1/distributor/payments/manual', [
                'delivery_id' => $delivery->id,
                'payment_method_id' => $method->id,
                'amount' => 5000,
                'payer_name' => 'Juma Abdalla',
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['payment_method_id']]);
    }

    public function test_distributor_manual_rejects_when_pending_payment_exists(): void
    {
        $distributor = $this->distributor();
        $branch = Branch::factory()->create();
        $delivery = $this->delivery($distributor, $branch);
        $this->makePendingManualPayment($delivery, $distributor);

        $this->actingAs($distributor, 'api')
            ->postJson('/api/v1/distributor/payments/manual', [
                'delivery_id' => $delivery->id,
                'method' => 'cash',
            ])
            ->assertStatus(409);
    }

    // ─── Manager approval ───────────────────────────────────
    public function test_manager_pending_index_lists_manual_payments(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $distributor = $this->distributor();
        $delivery = $this->delivery($distributor, $branch);
        $this->makePendingManualPayment($delivery, $distributor);

        $response = $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/payments/pending');

        $response->assertStatus(200)->assertJsonPath('data.total', 1);
    }

    public function test_manager_approve_completes_payment_and_delivery(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $distributor = $this->distributor();
        $delivery = $this->delivery($distributor, $branch);
        $payment = $this->makePendingManualPayment($delivery, $distributor);

        $response = $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/payments/{$payment->id}/approve");

        $response
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'completed');

        $this->assertSame(
            Delivery::STATUS_PAID,
            $delivery->fresh()->status,
        );
    }

    public function test_partial_approval_requires_a_second_payment_before_fulfillment(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $distributor = $this->distributor();
        $delivery = $this->delivery($distributor, $branch);
        $method = PaymentMethod::factory()->create();

        $first = $this->actingAs($distributor, 'api')
            ->postJson('/api/v1/distributor/payments/manual', [
                'delivery_id' => $delivery->id,
                'payment_method_id' => $method->id,
                'amount' => 2000,
                'payer_name' => 'Juma Abdalla',
            ])->assertStatus(201)->json('data.id');

        $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/payments/pending')
            ->assertJsonPath('data.data.0.delivery.remaining_balance', 5000);

        $this->postJson("/api/v1/manager/payments/{$first}/approve")
            ->assertOk()
            ->assertJsonPath('data.delivery.payment_status', 'partial')
            ->assertJsonPath('data.delivery.remaining_balance', 3000);

        $this->assertSame(Delivery::STATUS_PENDING_PAYMENT, $delivery->fresh()->status);

        $this->actingAs($distributor, 'api')
            ->getJson("/api/v1/distributor/deliveries/{$delivery->id}")
            ->assertJsonPath('data.payment_status', 'partial')
            ->assertJsonPath('data.amount_paid', 2000)
            ->assertJsonPath('data.remaining_balance', 3000);

        $this->postJson('/api/v1/distributor/payments/manual', [
            'delivery_id' => $delivery->id,
            'payment_method_id' => $method->id,
            'amount' => 4000,
            'payer_name' => 'Juma Abdalla',
        ])->assertStatus(422);

        $second = $this->postJson('/api/v1/distributor/payments/manual', [
            'delivery_id' => $delivery->id,
            'payment_method_id' => $method->id,
            'amount' => 3000,
            'payer_name' => 'Juma Abdalla',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($manager, 'api')
            ->getJson('/api/v1/manager/payments/pending')
            ->assertJsonPath('data.data.0.delivery.amount_paid', 2000)
            ->assertJsonPath('data.data.0.delivery.remaining_balance', 3000);

        $this->postJson("/api/v1/manager/payments/{$second}/approve")
            ->assertOk()
            ->assertJsonPath('data.delivery.payment_status', 'paid');
        $this->assertSame(Delivery::STATUS_PAID, $delivery->fresh()->status);
    }

    public function test_rejection_exposes_reason_and_allows_resubmission(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $distributor = $this->distributor();
        $delivery = $this->delivery($distributor, $branch);
        $payment = $this->makePendingManualPayment($delivery, $distributor);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/payments/{$payment->id}/reject", [
                'reason' => 'Receipt number not found',
            ])->assertOk()
            ->assertJsonPath('data.rejection_reason', 'Receipt number not found');

        $this->actingAs($distributor, 'api')
            ->getJson("/api/v1/distributor/deliveries/{$delivery->id}")
            ->assertJsonPath('data.payment_status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Receipt number not found');

        $this->postJson('/api/v1/distributor/payments/manual', [
            'delivery_id' => $delivery->id,
            'method' => 'cash',
        ])->assertStatus(201);
    }

    public function test_delivery_details_include_every_payment_and_only_approved_amounts_in_total_paid(): void
    {
        $branch = Branch::factory()->create();
        $distributor = $this->distributor();
        $manager = $this->manager($branch);
        $delivery = $this->delivery($distributor, $branch);
        $delivery->update(['total_amount' => 2500]);
        $method = PaymentMethod::factory()->create(['name' => 'Bank Transfer']);

        $first = Payment::factory()->completed()->create([
            'delivery_id' => $delivery->id,
            'initiated_by' => $distributor->id,
            'initiated_at' => now()->subDays(3),
            'amount' => 2000,
            'method' => Payment::METHOD_MANUAL,
            'payment_method_id' => $method->id,
        ]);
        $rejected = Payment::factory()->failed()->create([
            'delivery_id' => $delivery->id,
            'initiated_by' => $distributor->id,
            'initiated_at' => now()->subDays(2),
            'amount' => 500,
            'method' => Payment::METHOD_MANUAL,
            'failure_reason' => 'Receipt could not be verified',
        ]);
        $last = Payment::factory()->completed()->create([
            'delivery_id' => $delivery->id,
            'initiated_by' => $distributor->id,
            'initiated_at' => now()->subDay(),
            'amount' => 500,
            'method' => Payment::METHOD_CASH,
        ]);

        foreach ([
            [$distributor, '/api/v1/distributor/deliveries/'],
            [$manager, '/api/v1/manager/deliveries/'],
        ] as [$user, $path]) {
            $response = $this->actingAs($user, 'api')->getJson($path.$delivery->id);
            $response->assertOk()
                ->assertJsonPath('data.total_amount', 2500)
                ->assertJsonPath('data.total_paid', 2500)
                ->assertJsonPath('data.remaining_balance', 0)
                ->assertJsonPath('data.payments.0.id', $first->id)
                ->assertJsonPath('data.payments.0.amount', 2000)
                ->assertJsonPath('data.payments.0.payment_method_name', 'Bank Transfer')
                ->assertJsonPath('data.payments.0.status', 'approved')
                ->assertJsonPath('data.payments.1.id', $rejected->id)
                ->assertJsonPath('data.payments.1.status', 'rejected')
                ->assertJsonPath('data.payments.1.rejection_reason', 'Receipt could not be verified')
                ->assertJsonPath('data.payments.2.id', $last->id)
                ->assertJsonPath('data.payments.2.status', 'approved')
                ->assertJsonCount(3, 'data.payments');
            $this->assertNotNull($response->json('data.payments.0.initiated_at'));
        }
    }

    public function test_pending_payment_appears_in_detail_without_increasing_total_paid(): void
    {
        $branch = Branch::factory()->create();
        $distributor = $this->distributor();
        $delivery = $this->delivery($distributor, $branch);
        Payment::factory()->create([
            'delivery_id' => $delivery->id,
            'initiated_by' => $distributor->id,
            'amount' => 2000,
            'method' => Payment::METHOD_CASH,
        ]);

        $this->actingAs($distributor, 'api')
            ->getJson("/api/v1/distributor/deliveries/{$delivery->id}")
            ->assertOk()
            ->assertJsonPath('data.total_paid', 0)
            ->assertJsonPath('data.remaining_balance', 5000)
            ->assertJsonPath('data.payments.0.status', 'pending');
    }

    public function test_manager_reject_sets_failed_and_keeps_delivery_pending(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $distributor = $this->distributor();
        $delivery = $this->delivery($distributor, $branch);
        $payment = $this->makePendingManualPayment($delivery, $distributor);

        $response = $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/payments/{$payment->id}/reject", [
                'reason' => 'No cash received at branch.',
            ]);

        $response->assertStatus(200)->assertJsonPath('data.status', 'failed');

        $this->assertSame(
            Delivery::STATUS_PENDING_PAYMENT,
            $delivery->fresh()->status,
        );
    }

    public function test_manager_cannot_approve_other_branch_payment(): void
    {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $managerA = $this->manager($branchA);
        $distributor = $this->distributor();
        $delivery = $this->delivery($distributor, $branchB);
        $payment = $this->makePendingManualPayment($delivery, $distributor);

        $this->actingAs($managerA, 'api')
            ->postJson("/api/v1/manager/payments/{$payment->id}/approve")
            ->assertStatus(404);
    }

    public function test_reject_requires_reason(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->manager($branch);
        $distributor = $this->distributor();
        $delivery = $this->delivery($distributor, $branch);
        $payment = $this->makePendingManualPayment($delivery, $distributor);

        $this->actingAs($manager, 'api')
            ->postJson("/api/v1/manager/payments/{$payment->id}/reject", [])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['reason']]);
    }

    // ─── Owner fallback (Send delivery / no branch) ─────────
    public function test_owner_can_approve_any_manual_payment(): void
    {
        $owner = User::factory()->role(Role::OWNER)->create();
        $branch = Branch::factory()->create();
        $distributor = $this->distributor();
        $delivery = $this->delivery($distributor, $branch);
        $payment = $this->makePendingManualPayment($delivery, $distributor);

        $response = $this->actingAs($owner, 'api')
            ->postJson("/api/v1/owner/payments/{$payment->id}/approve");

        $response->assertStatus(200)->assertJsonPath('data.status', 'completed');
    }
}
