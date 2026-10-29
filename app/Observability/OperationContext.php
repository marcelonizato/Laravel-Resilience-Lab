<?php

namespace App\Observability;

use Illuminate\Support\Facades\Context;

/**
 * Puts correlation fields on the log context for the current request or job.
 *
 * Persistent workers drop this context between jobs because the queue worker
 * forgets scoped instances before it hydrates the next job payload.
 */
final class OperationContext
{
    /**
     * @var list<string>
     */
    private const KEYS = [
        'correlation_id',
        'order_id',
        'operation_id',
        'event_id',
        'provider',
        'attempt',
    ];

    /**
     * Replace the supplied keys. A null value removes that key so the next job does not inherit it.
     *
     * @param  array<string, string|int|null>  $values
     */
    public function replace(array $values): void
    {
        foreach (self::KEYS as $key) {
            if (! array_key_exists($key, $values)) {
                continue;
            }

            $value = $values[$key];

            if ($value === null || $value === '') {
                Context::forget($key);

                continue;
            }

            Context::add($key, $value);
        }
    }
}
