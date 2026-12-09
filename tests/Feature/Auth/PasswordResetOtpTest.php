<?php

namespace Tests\Feature\Auth;

use App\Jobs\SendPasswordResetOtp;
use App\Models\NotificationSmsLog;
use App\Models\PasswordResetOtp;
use App\Models\RefreshToken;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\RefreshTokenService;
use App\Services\Sms\BeemSmsClient;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class PasswordResetOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder)->run();

        config([
            'beem.api_key' => 'test-api-key',
            'beem.secret_key' => 'test-secret-key',
            'beem.sender_id' => 'ODSTZ',
            'beem.base_url' => 'https://apisms.beem.africa/v1',
            'beem.timeout' => 5,
            'beem.connect_timeout' => 2,
        ]);
    }

    public function test_request_queues_an_encrypted_otp_for_the_email_account(): void
    {
        Queue::fake([SendPasswordResetOtp::class]);
        Http::preventStrayRequests();
        Http::fake(['apisms.beem.africa/v1/send' => Http::response([], 200)]);
        $user = $this->activeUser(phone: '0712345678');

        $this->postJson('/api/v1/auth/password/forgot', [
            'email' => Str::upper($user->email),
        ])
            ->assertOk()
            ->assertJsonPath(
                'message',
                'If an account matches this email, a code will be sent to its registered phone. '
                    .'Wait 5 minutes before requesting another code.',
            );

        $record = PasswordResetOtp::firstOrFail();
        $queuedOtp = null;

        Queue::assertPushed(
            SendPasswordResetOtp::class,
            function (SendPasswordResetOtp $job) use (&$queuedOtp, $record): bool {
                $queuedOtp = Crypt::decryptString($job->encryptedOtp);

                return $job->passwordResetOtpId === $record->id
                    && $job->connection === 'database';
            },
        );

        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $queuedOtp);
        $this->assertTrue(Hash::check((string) $queuedOtp, $record->otp_hash));
        $this->assertSame(0, $record->attempts);
        $this->assertTrue($record->expires_at->isAfter(now()->addMinutes(14)));
        Http::assertNothingSent();
    }

    public function test_forgot_request_queues_in_database_without_calling_beem_inline(): void
    {
        Http::preventStrayRequests();
        Http::fake(['apisms.beem.africa/v1/send' => Http::response([], 200)]);
        $user = $this->activeUser();
        $otherUser = User::factory()->role(Role::DISTRIBUTOR)->create([
            'phone' => '255713456789',
            'status' => User::STATUS_ACTIVE,
        ]);

        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertOk();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => $otherUser->email])
            ->assertOk();

        $this->travel(5)->minutes();
        $this->travel(1)->seconds();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertOk();

        $this->assertDatabaseCount('jobs', 3);
        $this->assertDatabaseCount('password_reset_otps', 3);
        Http::assertNothingSent();
    }

    public function test_queue_job_sends_the_code_to_the_registered_phone_and_redacts_sms_logs(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'apisms.beem.africa/v1/send' => Http::response([
                'successful' => true,
                'request_id' => 'otp-request',
                'code' => 100,
                'message' => 'Message Submitted Successfully',
            ], 200),
        ]);

        $user = $this->activeUser(phone: '0712345678');
        $record = PasswordResetOtp::factory()
            ->for($user)
            ->withOtp('123456')
            ->create();

        (new SendPasswordResetOtp(
            $record->id,
            Crypt::encryptString('123456'),
        ))->handle(app(BeemSmsClient::class));

        Http::assertSent(fn (HttpRequest $request): bool => (
            $request['recipients'][0]['dest_addr'] === '255712345678'
            && str_contains($request['message'], '123456')
        ));
        $this->assertSame(
            '[REDACTED]',
            NotificationSmsLog::firstOrFail()->request_body['message'],
        );
    }

    public function test_unknown_email_gets_generic_success_without_queueing_a_code(): void
    {
        Queue::fake([SendPasswordResetOtp::class]);
        Http::preventStrayRequests();
        Http::fake(['apisms.beem.africa/v1/send' => Http::response([], 200)]);

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'missing@ods.test'])
            ->assertOk()
            ->assertJsonPath(
                'message',
                'If an account matches this email, a code will be sent to its registered phone. '
                    .'Wait 5 minutes before requesting another code.',
            );

        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('password_reset_otps', 0);
    }

    public function test_invalid_email_is_rejected_before_queueing_an_otp(): void
    {
        Queue::fake([SendPasswordResetOtp::class]);
        Http::preventStrayRequests();
        Http::fake(['apisms.beem.africa/v1/send' => Http::response([], 200)]);

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Enter a valid email address.');

        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('password_reset_otps', 0);
    }

    public function test_valid_otp_resets_password_and_revokes_refresh_tokens(): void
    {
        $user = $this->activeUser();
        PasswordResetOtp::factory()
            ->for($user)
            ->withOtp('123456')
            ->create();
        app(RefreshTokenService::class)->issue(
            $user,
            Request::create('/api/v1/auth/refresh', 'POST'),
        );

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => $user->email,
            'otp' => '123456',
            'password' => 'new-secure-pass',
            'password_confirmation' => 'new-secure-pass',
        ])
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Password updated. Please sign in with your new password.',
            );

        $this->assertTrue(Hash::check('new-secure-pass', $user->fresh()->password));
        $this->assertNotNull(PasswordResetOtp::firstOrFail()->fresh()->used_at);
        $this->assertNotNull(RefreshToken::firstOrFail()->revoked_at);

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => $user->email,
            'otp' => '123456',
            'password' => 'another-secure-pass',
            'password_confirmation' => 'another-secure-pass',
        ])->assertUnprocessable();

        $this->assertTrue(Hash::check('new-secure-pass', $user->fresh()->password));
    }

    public function test_fifth_otp_request_locks_new_requests_for_twelve_hours(): void
    {
        Queue::fake([SendPasswordResetOtp::class]);
        $user = $this->activeUser();

        for ($requestNumber = 0; $requestNumber < 5; $requestNumber++) {
            $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
                ->assertOk();

            if ($requestNumber < 4) {
                $this->travel(5)->minutes();
                $this->travel(1)->seconds();
            }
        }

        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertTooManyRequests()
            ->assertJsonPath(
                'message',
                'Too many reset requests. Please wait up to 12 hours before trying again.',
            );

        Queue::assertPushed(SendPasswordResetOtp::class, 5);
        $this->assertSame(5, PasswordResetOtp::where('user_id', $user->id)->count());
        $this->assertTrue(
            PasswordResetOtp::where('user_id', $user->id)
                ->latest('id')
                ->firstOrFail()
                ->request_blocked_until
                ->isAfter(now()->addHours(11)),
        );

        $this->travel(12)->hours();
        $this->travel(1)->seconds();

        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertOk();

        Queue::assertPushed(SendPasswordResetOtp::class, 6);
    }

    public function test_repeat_requests_are_limited_to_one_every_five_minutes(): void
    {
        Queue::fake([SendPasswordResetOtp::class]);
        $user = $this->activeUser();
        $unknownEmail = 'missing@ods.test';

        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertOk();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => $unknownEmail])
            ->assertOk();
        $firstOtp = PasswordResetOtp::firstOrFail();

        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertTooManyRequests()
            ->assertJsonPath(
                'message',
                'Please wait 5 minutes before requesting another code. '
                    .'Use your existing code if one was sent.',
            );
        $this->postJson('/api/v1/auth/password/forgot', ['email' => $unknownEmail])
            ->assertTooManyRequests()
            ->assertJsonPath(
                'message',
                'Please wait 5 minutes before requesting another code. '
                    .'Use your existing code if one was sent.',
            );

        $this->travel(4)->minutes();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertTooManyRequests();

        Queue::assertPushed(SendPasswordResetOtp::class, 1);
        $this->assertSame(1, PasswordResetOtp::where('user_id', $user->id)->count());
        $this->assertNull($firstOtp->fresh()->used_at);

        $this->travel(1)->minutes();
        $this->travel(1)->seconds();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertOk();

        Queue::assertPushed(SendPasswordResetOtp::class, 2);
        $this->assertSame(2, PasswordResetOtp::where('user_id', $user->id)->count());
        $this->assertNotNull($firstOtp->fresh()->used_at);
    }

    public function test_fifth_incorrect_otp_locks_verification_for_twelve_hours(): void
    {
        Queue::fake([SendPasswordResetOtp::class]);
        $user = $this->activeUser();
        $record = PasswordResetOtp::factory()
            ->for($user)
            ->withOtp('123456')
            ->create();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/password/reset', [
                'email' => $user->email,
                'otp' => '000000',
                'password' => 'new-secure-pass',
                'password_confirmation' => 'new-secure-pass',
            ])->assertUnprocessable();
        }

        $record->refresh();
        $this->assertSame(5, $record->attempts);
        $this->assertNotNull($record->used_at);
        $this->assertTrue($record->verification_blocked_until->isAfter(now()->addHours(11)));
        $this->assertTrue(Hash::check('secret-pass', $user->fresh()->password));

        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertOk();

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('password_reset_otps', 1);
    }

    public function test_expired_otp_cannot_reset_the_password(): void
    {
        $user = $this->activeUser();
        $record = PasswordResetOtp::factory()
            ->for($user)
            ->withOtp('123456')
            ->create(['expires_at' => now()->subSecond()]);

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => $user->email,
            'otp' => '123456',
            'password' => 'new-secure-pass',
            'password_confirmation' => 'new-secure-pass',
        ])->assertUnprocessable();

        $this->assertNotNull($record->fresh()->used_at);
        $this->assertTrue(Hash::check('secret-pass', $user->fresh()->password));
    }

    public function test_sms_failure_from_queue_job_invalidates_the_otp(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'apisms.beem.africa/v1/send' => Http::response([
                'code' => 102,
                'message' => 'Insufficient balance',
            ], 200),
        ]);

        $user = $this->activeUser();
        $record = PasswordResetOtp::factory()
            ->for($user)
            ->withOtp('123456')
            ->create();

        (new SendPasswordResetOtp(
            $record->id,
            Crypt::encryptString('123456'),
        ))->handle(app(BeemSmsClient::class));

        $this->assertNotNull($record->fresh()->used_at);
    }

    public function test_receiver_account_cannot_request_a_password_reset_code(): void
    {
        Queue::fake([SendPasswordResetOtp::class]);
        $receiver = User::factory()->role(Role::RECEIVER)->create([
            'phone' => '255712345678',
            'status' => User::STATUS_ACTIVE,
        ]);

        $this->postJson('/api/v1/auth/password/forgot', ['email' => $receiver->email])
            ->assertOk()
            ->assertJsonPath(
                'message',
                'If an account matches this email, a code will be sent to its registered phone. '
                    .'Wait 5 minutes before requesting another code.',
            );

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('password_reset_otps', 0);
    }

    private function activeUser(string $phone = '255712345678'): User
    {
        return User::factory()->role(Role::DISTRIBUTOR)->create([
            'phone' => $phone,
            'password' => Hash::make('secret-pass'),
            'status' => User::STATUS_ACTIVE,
        ]);
    }
}
