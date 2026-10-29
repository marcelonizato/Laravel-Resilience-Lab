<?php

namespace App\Support;

use App\Models\User;

/**
 * Identifies the seeded operator who may open Horizon, the failure lab, and observability.
 */
final class Administrator
{
    /**
     * Allow only the configured administrator addresses.
     */
    public static function allows(mixed $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $emails = config('resilience.administrators');

        if (! is_array($emails)) {
            return false;
        }

        return in_array($user->email, $emails, true);
    }
}
