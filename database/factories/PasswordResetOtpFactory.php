<?php

namespace Database\Factories;

use App\Models\PasswordResetOtp;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<PasswordResetOtp>
 */
class PasswordResetOtpFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'otp_hash' => Hash::make('123456'),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(15),
            'used_at' => null,
            'request_blocked_until' => null,
            'verification_blocked_until' => null,
        ];
    }

    public function withOtp(string $otp): static
    {
        return $this->state(fn () => ['otp_hash' => Hash::make($otp)]);
    }
}
