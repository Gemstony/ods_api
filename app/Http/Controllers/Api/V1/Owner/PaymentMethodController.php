<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Owner\StorePaymentMethodRequest;
use App\Http\Requests\Api\V1\Owner\UpdatePaymentMethodRequest;
use App\Models\PaymentMethod;
use App\Services\Audit\AuditLogger;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Owner-facing payment-method management.
 *
 * Endpoints:
 *   GET    /owner/payment-methods                 → all methods, ordered
 *   POST   /owner/payment-methods                 → create a custom method
 *   PUT    /owner/payment-methods/{paymentMethod} → rename / toggle
 *   DELETE /owner/payment-methods/{paymentMethod} → remove a custom method
 *
 * System methods (ClickPesa) can only have `is_active` changed — their
 * name and description are immutable and they can never be deleted.
 */
class PaymentMethodController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    // ─── index ────────────────────────────────────────────────
    public function index(): JsonResponse
    {
        $methods = PaymentMethod::ordered()
            ->get()
            ->map(fn (PaymentMethod $m) => $this->serialize($m))
            ->all();

        return $this->success($methods, 'OK');
    }

    // ─── store ────────────────────────────────────────────────
    public function store(StorePaymentMethodRequest $request): JsonResponse
    {
        $method = PaymentMethod::create([
            'name' => $request->string('name')->trim()->toString(),
            'slug' => $this->uniqueSlug($request->string('name')->toString()),
            'description' => $request->input('description'),
            'payment_number' => $request->input('payment_number'),
            'payment_name' => $request->input('payment_name'),
            'is_system' => false,
            'is_active' => $request->boolean('is_active', true),
            'sort_order' => (int) PaymentMethod::max('sort_order') + 10,
            'updated_by' => $request->user()->id,
        ]);

        $this->auditLogger->logCurrentUser(
            action: 'payment_methods.created',
            description: "Created payment method {$method->name} ({$method->slug})",
            subject: $method,
        );

        return $this->success($this->serialize($method), 'Payment method created.', 201);
    }

    // ─── update ───────────────────────────────────────────────
    public function update(UpdatePaymentMethodRequest $request, PaymentMethod $paymentMethod): JsonResponse
    {
        // System methods are configuration-critical: only their active
        // flag may change. Renaming one would disconnect it from the
        // integration that looks it up by slug/name.
        if ($paymentMethod->is_system) {
            $immutable = ['name', 'description', 'payment_number', 'payment_name'];
            foreach ($immutable as $field) {
                if ($request->has($field) && $request->input($field) !== $paymentMethod->{$field}) {
                    return $this->error(
                        'Only the active status of a system payment method can be changed.',
                        null,
                        422,
                    );
                }
            }
        }

        $editable = ['name', 'description', 'payment_number', 'payment_name', 'is_active'];
        $old = $paymentMethod->only($editable);

        $paymentMethod->fill($request->only($editable));
        $paymentMethod->updated_by = $request->user()->id;
        $paymentMethod->save();

        $this->auditLogger->logCurrentUser(
            action: 'payment_methods.updated',
            description: "Updated payment method {$paymentMethod->name} ({$paymentMethod->slug})",
            subject: $paymentMethod,
            changes: [
                'old' => $old,
                'new' => $paymentMethod->only($editable),
            ],
        );

        return $this->success($this->serialize($paymentMethod), 'Payment method updated.');
    }

    // ─── destroy ──────────────────────────────────────────────
    public function destroy(PaymentMethod $paymentMethod): JsonResponse
    {
        if ($paymentMethod->is_system) {
            return $this->error(
                'System payment methods cannot be deleted.',
                null,
                422,
            );
        }

        $snapshot = $paymentMethod->only(['name', 'slug']);
        $paymentMethod->delete();

        $this->auditLogger->logCurrentUser(
            action: 'payment_methods.deleted',
            description: "Deleted payment method {$snapshot['name']} ({$snapshot['slug']})",
            changes: ['old' => $snapshot],
        );

        return $this->success(null, 'Payment method deleted.');
    }

    // ─── Helpers ──────────────────────────────────────────────

    /**
     * Derive a stable, unique slug from the display name. Collisions get
     * a numeric suffix (`bank_transfer`, `bank_transfer_2`, …).
     */
    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name, '_') ?: 'method';
        $slug = $base;
        $i = 2;

        while (PaymentMethod::where('slug', $slug)->exists()) {
            $slug = "{$base}_{$i}";
            $i++;
        }

        return $slug;
    }

    protected function serialize(PaymentMethod $method): array
    {
        return [
            'id' => $method->id,
            'name' => $method->name,
            'slug' => $method->slug,
            'description' => $method->description,
            'payment_number' => $method->payment_number,
            'payment_name' => $method->payment_name,
            'is_system' => (bool) $method->is_system,
            'is_active' => (bool) $method->is_active,
            'sort_order' => $method->sort_order,
            'updated_at' => $method->updated_at?->toIso8601String(),
        ];
    }
}
