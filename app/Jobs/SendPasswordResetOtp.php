<?php

namespace App\Jobs;

use App\Models\PasswordResetOtp;
use App\Models\Role;
use App\Services\Sms\BeemSmsClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendPasswordResetOtp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 35;

    public function __construct(
        public readonly int $passwordResetOtpId,
        public readonly string $encryptedOtp,
    ) {}

    public function handle(BeemSmsClient $smsClient): void
    {
        $resetOtp = PasswordResetOtp::query()
            ->with('user.role')
            ->find($this->passwordResetOtpId);

        if (
            $resetOtp === null
            || $resetOtp->used_at !== null
            || $resetOtp->expires_at->isPast()
        ) {
            return;
        }

        $latestOtpId = PasswordResetOtp::query()
            ->where('user_id', $resetOtp->user_id)
            ->whereNull('used_at')
            ->latest('id')
            ->value('id');

        if ((int) $latestOtpId !== $resetOtp->id) {
            return;
        }

        $user = $resetOtp->user;
        if (
            $user === null
            || ! $user->isActive()
            || ! in_array($user->role?->name, Role::AUTHENTICATABLE_NAMES, true)
        ) {
            $resetOtp->update(['used_at' => now()]);

            return;
        }

        $destination = $this->normalizePhone((string) $user->phone);
        if ($destination === null) {
            $resetOtp->update(['used_at' => now()]);
            Log::warning('Password reset OTP recipient has an invalid phone number.', [
                'user_id' => $user->id,
            ]);

            return;
        }

        try {
            $otp = Crypt::decryptString($this->encryptedOtp);
            $smsClient->send(
                destAddr: $destination,
                message: "Your ODS password reset code is {$otp}. "
                    .'It expires in 15 minutes. Do not share this code.',
                triggeredBy: 'api',
                redactMessageInLogs: true,
            );
        } catch (Throwable $exception) {
            $resetOtp->update(['used_at' => now()]);
            Log::warning('Password reset OTP SMS could not be sent.', [
                'user_id' => $user->id,
                'exception' => $exception::class,
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        PasswordResetOtp::query()
            ->whereKey($this->passwordResetOtpId)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        Log::warning('Password reset OTP queue job failed.', [
            'password_reset_otp_id' => $this->passwordResetOtpId,
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }

    private function normalizePhone(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if ($digits === null) {
            return null;
        }

        if (preg_match('/^0(?:6[1-9]|7[1-9])\d{7}$/', $digits) === 1) {
            return '255'.substr($digits, 1);
        }

        if (preg_match('/^255(?:6[1-9]|7[1-9])\d{7}$/', $digits) === 1) {
            return $digits;
        }

        return null;
    }
}
