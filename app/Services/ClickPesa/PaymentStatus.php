<?php

namespace App\Services\ClickPesa;

/**
 * The five statuses ClickPesa returns for USSD push payments.
 *
 * SUCCESS and SETTLED are both terminal success — the difference is
 * whether funds have hit the merchant's ClickPesa balance yet. Phase
 * 11.2's Payment state machine maps both to `Payment::STATUS_COMPLETED`
 * because the funds are guaranteed.
 */
enum PaymentStatus: string
{
    case PENDING = 'PENDING';
    case PROCESSING = 'PROCESSING';
    case SUCCESS = 'SUCCESS';
    case SETTLED = 'SETTLED';
    case FAILED = 'FAILED';
    case CANCELLED = 'CANCELLED';
    case EXPIRED = 'EXPIRED';
    case UNKNOWN = 'UNKNOWN';

    public static function fromString(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::UNKNOWN;
        }

        return match (strtoupper(trim($value))) {
            'CANCELED' => self::CANCELLED,
            'TIMEOUT', 'TIMED_OUT' => self::EXPIRED,
            default => self::tryFrom(strtoupper(trim($value))) ?? self::UNKNOWN,
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::SUCCESS, self::SETTLED, self::FAILED, self::CANCELLED, self::EXPIRED], true);
    }

    public function isSuccess(): bool
    {
        return in_array($this, [self::SUCCESS, self::SETTLED], true);
    }

    public function isPending(): bool
    {
        return in_array($this, [self::PENDING, self::PROCESSING], true);
    }
}
