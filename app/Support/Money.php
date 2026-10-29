<?php

namespace App\Support;

/**
 * Formats integer cents with an explicit currency code.
 */
final class Money
{
    /**
     * Format a cent amount as `USD 24.99`.
     */
    public static function format(int $cents, string $currency): string
    {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);

        return sprintf('%s%s %d.%02d', $sign, $currency, intdiv($absolute, 100), $absolute % 100);
    }
}
