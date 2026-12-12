<?php

namespace App\Models;

use Database\Factories\PaymentMethodFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment method that can be offered when recording a payment.
 *
 * System methods (`is_system`) are required by the platform — currently
 * only ClickPesa for online USSD-push payments. They can be activated or
 * deactivated, but the model-level `deleting` guard makes them impossible
 * to delete, and the API additionally blocks renaming them.
 *
 * Custom methods are fully owner-managed.
 */
class PaymentMethod extends Model
{
    /** @use HasFactory<PaymentMethodFactory> */
    use HasFactory;

    public const SLUG_CLICKPESA = 'clickpesa';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'payment_number',
        'payment_name',
        'is_system',
        'is_active',
        'sort_order',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * System methods back live platform integrations — silently deleting
     * one (via tinker, a cascade, or a future code path) would break the
     * payment flow, so the guard lives on the model, not just the API.
     */
    protected static function booted(): void
    {
        static::deleting(
            fn (PaymentMethod $method): bool => ! $method->is_system,
        );
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeSystem(Builder $query): Builder
    {
        return $query->where('is_system', true);
    }

    public function scopeCustom(Builder $query): Builder
    {
        return $query->where('is_system', false);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
