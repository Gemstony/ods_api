<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ChangePasswordRequest;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Requests\Api\V1\Auth\LogoutRequest;
use App\Http\Requests\Api\V1\Auth\RefreshTokenRequest;
use App\Http\Requests\Api\V1\Auth\RegisterDistributorRequest;
use App\Http\Requests\Api\V1\Auth\RequestPasswordResetOtpRequest;
use App\Http\Requests\Api\V1\Auth\ResetPasswordWithOtpRequest;
use App\Http\Requests\Api\V1\Auth\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PasswordResetService;
use App\Services\Auth\RefreshTokenService;
use App\Services\Settings\AppAvailabilityService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Throwable;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Authentication endpoints.
 *
 * Response envelope (all endpoints):
 *   success: { "success": true,  "message": "...", "data":    {...}|null }
 *   failure: { "success": false, "message": "...", "errors":  {...}|null }
 *
 * Token lifecycle:
 *   - Access token:   60 min (from JWT_TTL), stateless, sent as Bearer.
 *   - Refresh token:  14 days (from JWT_REFRESH_TTL), rotation on every use.
 */
class AuthController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly RefreshTokenService $refreshTokens,
        private readonly PasswordResetService $passwordResets,
        private readonly AppAvailabilityService $appAvailability,
    ) {}

    // ─────────────────────────────────────────────────────────
    // LOGIN
    // ─────────────────────────────────────────────────────────

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::with('role.permissions')
            ->where('email', $request->email)
            ->first();

        // ─── Password check (generic failure message, no info leak) ─
        if (! $user || ! Hash::check($request->password, $user->password)) {
            return $this->error('Invalid email or password.', null, 401);
        }

        if (! $this->hasAuthenticatableRole($user)) {
            return $this->error(Role::UNRECOGNIZED_ROLE_MESSAGE, null, 403);
        }

        // ─── Status gate ─────────────────────────────────────────
        if (! $user->isActive()) {
            $message = match ($user->status) {
                User::STATUS_PENDING => 'Your account is pending approval. Please wait for the administrator.',
                User::STATUS_SUSPENDED => 'Your account has been suspended. Contact the administrator.',
                User::STATUS_DEACTIVATED => 'Your account has been deactivated.',
                default => 'Your account is not active.',
            };

            return $this->error($message, null, 403);
        }

        $denial = $this->appAvailability->accessDenial(
            $user,
            $request->header(AppAvailabilityService::APP_VERSION_HEADER),
        );
        if ($denial !== null) {
            return $this->error($denial['message'], null, $denial['status']);
        }

        // ─── Issue tokens ─────────────────────────────────────────
        $accessToken = JWTAuth::fromUser($user);
        [, $refreshToken] = $this->refreshTokens->issue($user, $request);

        // ─── Audit ────────────────────────────────────────────────
        AuditLog::record(
            actor: $user,
            action: 'auth.login',
            description: "Logged in from {$request->ip()}",
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->success([
            'user' => new UserResource($user),
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'token_type' => 'bearer',
            'expires_in' => $this->accessTokenTtlSeconds(),
        ], 'Login successful.');
    }

    // ─────────────────────────────────────────────────────────
    // REFRESH (with rotation)
    // ─────────────────────────────────────────────────────────

    public function refresh(RefreshTokenRequest $request): JsonResponse
    {
        $stored = $this->refreshTokens->find($request->refresh_token);

        if (! $stored || ! $stored->isUsable()) {
            return $this->error('Invalid or expired refresh token.', null, 401);
        }

        $user = $stored->user()->with('role.permissions')->first();

        if ($user && ! $this->hasAuthenticatableRole($user)) {
            $this->refreshTokens->revoke($stored);

            return $this->error(Role::UNRECOGNIZED_ROLE_MESSAGE, null, 403);
        }

        if (! $user || ! $user->isActive()) {
            // Revoke the token even if the user is inactive — no point in
            // keeping it around for the next attempt.
            $this->refreshTokens->revoke($stored);

            return $this->error(
                'Your account is not active. Please contact the administrator.',
                null,
                403,
            );
        }

        $denial = $this->appAvailability->accessDenial(
            $user,
            $request->header(AppAvailabilityService::APP_VERSION_HEADER),
        );
        if ($denial !== null) {
            return $this->error($denial['message'], null, $denial['status']);
        }

        // Rotation: revoke old, issue new — atomically enough that a replay
        // of the OLD token fails immediately.
        $this->refreshTokens->revoke($stored);
        $accessToken = JWTAuth::fromUser($user);
        [, $newRefresh] = $this->refreshTokens->issue($user, $request);

        return $this->success([
            'user' => new UserResource($user),
            'access_token' => $accessToken,
            'refresh_token' => $newRefresh,
            'token_type' => 'bearer',
            'expires_in' => $this->accessTokenTtlSeconds(),
        ], 'Token refreshed.');
    }

    public function requestPasswordResetOtp(
        RequestPasswordResetOtpRequest $request,
    ): JsonResponse {
        $retryAfter = $this->passwordResets->requestOtp(
            (string) $request->validated('email'),
        );

        if ($retryAfter !== null) {
            $message = $retryAfter <= 5 * 60
                ? 'Please wait 5 minutes before requesting another code. Use your existing code if one was sent.'
                : 'Too many reset requests. Please wait up to 12 hours before trying again.';

            return $this->error(
                $message,
                ['email' => [$message]],
                429,
            )->header('Retry-After', (string) $retryAfter);
        }

        return $this->success(
            null,
            'If an account matches this email, a code will be sent to its registered phone. '
                .'Wait 5 minutes before requesting another code.',
        );
    }

    public function resetPasswordWithOtp(
        ResetPasswordWithOtpRequest $request,
    ): JsonResponse {
        $user = $this->passwordResets->resetPassword(
            (string) $request->validated('email'),
            (string) $request->validated('otp'),
            (string) $request->validated('password'),
        );

        if ($user === null) {
            return $this->error(
                'The verification code is invalid or expired. Request a new code.',
                ['otp' => ['The verification code is invalid or expired.']],
                422,
            );
        }

        AuditLog::record(
            actor: $user,
            action: 'auth.password_reset',
            description: 'Password reset after SMS verification.',
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->success(
            null,
            'Password updated. Please sign in with your new password.',
        );
    }

    // ─────────────────────────────────────────────────────────
    // LOGOUT (this device)
    // ─────────────────────────────────────────────────────────

    public function logout(LogoutRequest $request): JsonResponse
    {
        // Revoke refresh token if provided AND it belongs to the caller.
        if ($request->filled('refresh_token')) {
            $stored = $this->refreshTokens->find($request->refresh_token);
            if ($stored && $stored->user_id === $request->user()->id) {
                $this->refreshTokens->revoke($stored);
            }
        }

        // Best-effort access-token invalidation (adds to blacklist via cache).
        $this->invalidateCurrentAccessToken();

        return $this->success(null, 'Logged out successfully.');
    }

    // ─────────────────────────────────────────────────────────
    // LOGOUT ALL (all devices)
    // ─────────────────────────────────────────────────────────

    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $count = $this->refreshTokens->revokeAllForUser($user);

        $this->invalidateCurrentAccessToken();

        AuditLog::record(
            actor: $user,
            action: 'auth.logout_all',
            description: "Logged out from all devices ({$count} session(s) revoked)",
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->success(null, 'Logged out from all devices.');
    }

    // ─────────────────────────────────────────────────────────
    // ME
    // ─────────────────────────────────────────────────────────

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('role.permissions', 'branch');

        if (! $this->hasAuthenticatableRole($user)) {
            return $this->error(Role::UNRECOGNIZED_ROLE_MESSAGE, null, 403);
        }

        return $this->success(new UserResource($user), 'OK');
    }

    // ─────────────────────────────────────────────────────────
    // UPDATE PROFILE (self-service, any role)
    // ─────────────────────────────────────────────────────────

    /**
     * Updates the signed-in user's editable fields (name, phone).
     *
     * Email is immutable here — see UpdateProfileRequest for why.
     * Available to every authenticated role; the `users` table is shared.
     */
    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->hasAuthenticatableRole($user)) {
            return $this->error(Role::UNRECOGNIZED_ROLE_MESSAGE, null, 403);
        }

        $changes = [];
        foreach (['name', 'phone'] as $field) {
            $new = $request->input($field);
            if ($user->{$field} !== $new) {
                $changes[$field] = ['from' => $user->{$field}, 'to' => $new];
            }
        }

        $user->update($request->safe()->only(['name', 'phone']));
        $user->load('role.permissions', 'branch');

        if ($changes !== []) {
            AuditLog::record(
                actor: $user,
                action: 'profile.updated',
                description: 'Profile updated: '.implode(', ', array_keys($changes)),
                subject: $user,
                changes: $changes,
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            );
        }

        return $this->success(
            new UserResource($user),
            'Profile updated successfully.',
        );
    }

    // ─────────────────────────────────────────────────────────
    // CHANGE PASSWORD (self-service, any role)
    // ─────────────────────────────────────────────────────────

    /**
     * Changes the signed-in user's password after verifying the current
     * one. The current session stays valid — the caller keeps using its
     * existing tokens. Other devices' refresh tokens are left alone;
     * they expire naturally (use /auth/logout-all to revoke them).
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->hasAuthenticatableRole($user)) {
            return $this->error(Role::UNRECOGNIZED_ROLE_MESSAGE, null, 403);
        }

        if (! Hash::check($request->current_password, $user->password)) {
            return $this->error(
                'The current password you entered is incorrect.',
                ['current_password' => ['The current password is incorrect.']],
                422,
            );
        }

        $user->update(['password' => $request->password]); // auto-hashed via cast

        AuditLog::record(
            actor: $user,
            action: 'auth.password_changed',
            description: 'Password changed',
            subject: $user,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        // Best-effort invalidation of the access token — the client's
        // refresh interceptor will transparently rotate to a new one.
        $this->invalidateCurrentAccessToken();

        return $this->success(null, 'Password changed successfully.');
    }

    // ─────────────────────────────────────────────────────────
    // REGISTER DISTRIBUTOR (self-registration, pending approval)
    // ─────────────────────────────────────────────────────────

    public function registerDistributor(
        RegisterDistributorRequest $request,
    ): JsonResponse {
        $distributorRole = Role::where('name', Role::DISTRIBUTOR)->first();
        if (! $distributorRole) {
            // Seeder should have created this; if it didn't, the deployment
            // is broken. Surface a server error rather than creating a user
            // with no role.
            return $this->error(
                'Registration is temporarily unavailable. Please try again later.',
                null,
                500,
            );
        }

        $user = User::create([
            'role_id' => $distributorRole->id,
            'name' => $request->input('name'),
            'email' => $request->input('email'),
            'phone' => $request->input('phone'),
            'distributor_id' => $request->input('distributor_id'),
            'password' => $request->input('password'), // auto-hashed via cast
            'status' => User::STATUS_PENDING,
        ]);

        // Log the registration. Actor is null because the user doesn't have
        // a token yet — this is a self-service public action.
        AuditLog::record(
            actor: null,
            action: 'user.self_registered',
            description: "Distributor self-registered: {$user->email}",
            subject: $user,
            changes: [
                'role' => Role::DISTRIBUTOR,
                'distributor_id' => $user->distributor_id,
                'status' => $user->status,
            ],
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        $user->load('role.permissions');

        return $this->success(
            data: new UserResource($user),
            message: 'Registration successful. Your account is pending approval. '
            .'You will be notified once an administrator approves it.',
            status: 201,
        );
    }

    // ─────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────

    private function hasAuthenticatableRole(User $user): bool
    {
        return in_array($user->role?->name, Role::AUTHENTICATABLE_NAMES, true);
    }

    protected function accessTokenTtlSeconds(): int
    {
        return (int) config('jwt.ttl', 60) * 60;
    }

    /**
     * Best-effort access-token invalidation. Requires `blacklist_enabled`
     * and a persistent cache store. If anything goes wrong (no token in
     * request, cache unavailable), we log and continue — the token will
     * naturally expire within its TTL.
     */
    protected function invalidateCurrentAccessToken(): void
    {
        try {
            $token = JWTAuth::getToken();
            if ($token) {
                JWTAuth::invalidate($token);
            }
        } catch (Throwable $e) {
            // Silently ignore — logout semantics depend on refresh revocation,
            // not on access-token blacklist.
        }
    }
}
