<?php

namespace App\Support\Resilience;

use Carbon\CarbonInterface;

/**
 * A short lease that another worker can reclaim after this process stops.
 */
final class OperationLease
{
    /**
     * Identify the process that currently owns the operation.
     */
    public function owner(): string
    {
        $host = gethostname();
        $pid = getmypid();

        return (is_string($host) ? $host : 'unknown').':'.(is_int($pid) ? $pid : 0);
    }

    /**
     * Moment after which a stopped worker's lease may be recovered.
     */
    public function expiresAt(): CarbonInterface
    {
        $seconds = config('resilience.operations.lease_seconds');

        return now()->addSeconds(is_numeric($seconds) ? (int) $seconds : 60);
    }
}
