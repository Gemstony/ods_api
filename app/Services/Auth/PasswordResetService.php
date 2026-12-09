<?php

namespace App\Services\Auth;

use App\Jobs\SendPasswordResetOtp;
use App\Models\PasswordResetOtp;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PasswordResetService
{
    private const OTP_TTL_MINUTES = 15;

    private const OTP_REQUEST_COOLDOWN_MINUTES = 5;

    private const OTP_MAX_ATTEMPTS = 5;

    private const REQUEST_MAX_ATTEMPTS = 5;

    private const LOCKOUT_HOURS = 12;

    public function __construct(
        private readonly RefreshTokenService $refreshTokens,
    ) {}

    /**
     * @return int|null Seconds until the email can request another code.
     */
    public function requestOtp(string $email): ?int
    {
        $email = Str::lower(trim($email));
        $retryAfter = $this->consumeRequestAttempt($email);
        if ($retryAfter !== null) {
            return $retryAfter;
        }

        $user = $this->findEligibleUser($email);
        if ($user === null) {
            return null;
        }

        $otp = (string) random_int(100000, 999999);
        $retryAfter = null;
        $resetOtp = DB::transaction(function () use ($user, $otp, &$retryAfter): ?PasswordResetOtp {
            $lockedUser = User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->first();

            if (
                $lockedUser === null
                || ! $lockedUser->isActive()
                || ! in_array($lockedUser->role?->name, Role::AUTHENTICATABLE_NAMES, true)
            ) {
                return null;
            }

            $latestOtp = PasswordResetOtp::query()
                ->where('user_id', $lockedUser->id)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($latestOtp?->verification_blocked_until?->isFuture()) {
                return null;
            }

            if ($latestOtp?->request_blocked_until?->isFuture()) {
                $retryAfter = max(
                    1,
                    $latestOtp->request_blocked_until->getTimestamp() - now()->timestamp,
                );

                return null;
            }

            $requestCount = PasswordResetOtp::query()
                ->where('user_id', $lockedUser->id)
                ->where('created_at', '>=', now()->subHours(self::LOCKOUT_HOURS))
                ->count();

            if ($requestCount >= self::REQUEST_MAX_ATTEMPTS) {
                $retryAfter = self::LOCKOUT_HOURS * 60 * 60;

                return null;
            }

            PasswordResetOtp::query()
                ->where('user_id', $lockedUser->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            return PasswordResetOtp::create([
                'user_id' => $lockedUser->id,
                'otp_hash' => Hash::make($otp),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::OTP_TTL_MINUTES),
                'request_blocked_until' => $requestCount >= self::REQUEST_MAX_ATTEMPTS - 1
                    ? now()->addHours(self::LOCKOUT_HOURS)
                    : now()->addMinutes(self::OTP_REQUEST_COOLDOWN_MINUTES),
            ]);
        });

        if ($resetOtp === null) {
            return $retryAfter;
        }

        try {
            SendPasswordResetOtp::dispatch(
                $resetOtp->id,
                Crypt::encryptString($otp),
            )->onConnection('database');
        } catch (Throwable $exception) {
            $resetOtp->update(['used_at' => now()]);

            Log::warning('Password reset OTP could not be queued.', [
                'user_id' => $user->id,
                'exception' => $exception::class,
            ]);
        }

        return null;
    }

    private function consumeRequestAttempt(string $email): ?int
    {
        $emailKey = 'auth:password-reset:'.hash('sha256', $email);
        $now = now();
        $lockedUntilKey = "{$emailKey}:locked-until";
        $lockedUntil = Cache::get($lockedUntilKey);

        if (is_numeric($lockedUntil) && (int) $lockedUntil > $now->timestamp) {
            return (int) $lockedUntil - $now->timestamp;
        }

        $cooldownKey = "{$emailKey}:cooldown-until";
        $cooldownUntil = $now->copy()->addMinutes(self::OTP_REQUEST_COOLDOWN_MINUTES);
        if (! Cache::add(
            $cooldownKey,
            $cooldownUntil->timestamp,
            self::OTP_REQUEST_COOLDOWN_MINUTES * 60,
        )) {
            $cooldownUntilTimestamp = Cache::get($cooldownKey);

            return is_numeric($cooldownUntilTimestamp)
                ? max(1, (int) $cooldownUntilTimestamp - $now->timestamp)
                : self::OTP_REQUEST_COOLDOWN_MINUTES * 60;
        }

        $attemptsKey = "{$emailKey}:request-count";
        Cache::add($attemptsKey, 0, self::LOCKOUT_HOURS * 60 * 60);
        $requestCount = Cache::increment($attemptsKey);

        if ($requestCount >= self::REQUEST_MAX_ATTEMPTS) {
            $lockedUntil = $now->copy()->addHours(self::LOCKOUT_HOURS);
            Cache::put(
                $lockedUntilKey,
                $lockedUntil->timestamp,
                self::LOCKOUT_HOURS * 60 * 60,
            );
        }

        return null;
    }

    public function resetPassword(string $email, string $otp, string $newPassword): ?User
    {
        $user = $this->findEligibleUser($email);
        if ($user === null) {
            return null;
        }

        return DB::transaction(function () use ($user, $otp, $newPassword): ?User {
            $lockedUser = User::query()
                ->whereKey($user->id)
                ->where('status', User::STATUS_ACTIVE)
                ->whereHas('role', fn ($query) => $query->whereIn(
                    'name',
                    Role::AUTHENTICATABLE_NAMES,
                ))
                ->lockForUpdate()
                ->first();

            if ($lockedUser === null) {
                return null;
            }

            $resetOtp = PasswordResetOtp::query()
                ->where('user_id', $lockedUser->id)
                ->whereNull('used_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($resetOtp === null) {
                return null;
            }

            if (
                $resetOtp->verification_blocked_until?->isFuture()
                || $resetOtp->expires_at->isPast()
                || $resetOtp->attempts >= self::OTP_MAX_ATTEMPTS
            ) {
                $resetOtp->update(['used_at' => now()]);

                return null;
            }

            if (! Hash::check($otp, $resetOtp->otp_hash)) {
                $resetOtp->attempts++;
                if ($resetOtp->attempts >= self::OTP_MAX_ATTEMPTS) {
                    $resetOtp->used_at = now();
                    $resetOtp->verification_blocked_until = now()->addHours(self::LOCKOUT_HOURS);
                }
                $resetOtp->save();

                return null;
            }

            $resetOtp->update(['used_at' => now()]);
            $lockedUser->forceFill([
                'password' => $newPassword,
                'remember_token' => Str::random(60),
            ])->save();

            $this->refreshTokens->revokeAllForUser($lockedUser);
            event(new PasswordReset($lockedUser));

            return $lockedUser;
        });
    }

    private function findEligibleUser(string $email): ?User
    {
        $normalizedEmail = Str::lower(trim($email));
        $users = User::query()
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->where('status', User::STATUS_ACTIVE)
            ->whereHas('role', fn ($query) => $query->whereIn(
                'name',
                Role::AUTHENTICATABLE_NAMES,
            ))
            ->limit(2)
            ->get();

        return $users->count() === 1 ? $users->first() : null;
    }
}
