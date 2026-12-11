<?php

namespace App\Services\Settings;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;

class AppAvailabilityService
{
    public const APP_VERSION_HEADER = 'X-App-Version';

    public const MAINTENANCE_MESSAGE =
        'ODS is undergoing maintenance. Only the owner can sign in until service is restored.';

    public const UPDATE_REQUIRED_MESSAGE =
        'Please update ODS to continue using the app.';

    /**
     * @return array{status: int, message: string}|null
     */
    public function accessDenial(?User $user, ?string $clientVersion): ?array
    {
        if ($user?->role?->name === Role::OWNER) {
            return null;
        }

        if (Setting::get('app.maintenance_mode', false) === true) {
            return [
                'status' => 503,
                'message' => self::MAINTENANCE_MESSAGE,
            ];
        }

        if (! $this->supportsMinimumVersion(
            $clientVersion,
            (string) Setting::get('app.min_supported_version', '0.1.0'),
        )) {
            return [
                'status' => 426,
                'message' => self::UPDATE_REQUIRED_MESSAGE,
            ];
        }

        return null;
    }

    private function supportsMinimumVersion(
        ?string $clientVersion,
        string $minimumVersion,
    ): bool {
        if (
            $clientVersion === null
            || preg_match('/^\d+\.\d+\.\d+$/D', $clientVersion) !== 1
            || preg_match('/^\d+\.\d+\.\d+$/D', $minimumVersion) !== 1
        ) {
            return false;
        }

        return version_compare($clientVersion, $minimumVersion, '>=');
    }
}
