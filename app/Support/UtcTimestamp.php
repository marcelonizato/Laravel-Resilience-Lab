<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Formats instants in UTC so the interface does not depend on a numeric locale.
 */
final class UtcTimestamp
{
    /**
     * Format an instant as `2026-10-28 16:04:00 UTC`.
     */
    public static function display(?CarbonInterface $moment): ?string
    {
        if ($moment === null) {
            return null;
        }

        return $moment->copy()->utc()->format('Y-m-d H:i:s').' UTC';
    }

    /**
     * Serialize an instant as ISO 8601 with an explicit offset.
     */
    public static function iso(?CarbonInterface $moment): ?string
    {
        if ($moment === null) {
            return null;
        }

        return $moment->copy()->utc()->toIso8601String();
    }
}
