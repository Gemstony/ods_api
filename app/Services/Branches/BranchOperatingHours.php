<?php

namespace App\Services\Branches;

use Carbon\CarbonInterface;

class BranchOperatingHours
{
    /**
     * Treat absent schedules as unrestricted for branches not yet configured.
     *
     * @param  array<string, mixed>|null  $operatingHours
     */
    public static function isOpen(
        ?array $operatingHours,
        CarbonInterface $localTime,
    ): bool {
        if ($operatingHours === null || $operatingHours === []) {
            return true;
        }

        $day = strtolower($localTime->englishDayOfWeek);
        $hours = $operatingHours[$day] ?? null;
        if (! is_array($hours)) {
            return false;
        }

        $isActive = array_key_exists('active', $hours)
            ? filter_var($hours['active'], FILTER_VALIDATE_BOOLEAN)
            : isset($hours['open'], $hours['close']);

        $opensAt = $hours['open'] ?? null;
        $closesAt = $hours['close'] ?? null;
        if (
            ! $isActive
            || ! is_string($opensAt)
            || ! is_string($closesAt)
            || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $opensAt)
            || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $closesAt)
            || $opensAt >= $closesAt
        ) {
            return false;
        }

        $currentTime = $localTime->format('H:i');

        return $currentTime >= $opensAt && $currentTime < $closesAt;
    }
}
