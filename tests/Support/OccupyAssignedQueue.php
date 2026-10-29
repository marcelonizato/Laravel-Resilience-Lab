<?php

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Redis;

/**
 * Holds one queue worker, then records when it started and finished.
 *
 * The test assigns the queue at dispatch time. A payment worker that does
 * not listen to the notification queue never runs this job.
 */
class OccupyAssignedQueue implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public int $tries = 1;

    /**
     * Remember which marker to write and how long this worker should stay busy.
     */
    public function __construct(
        public string $marker,
        public string $label,
        public int $holdSeconds,
    ) {}

    /**
     * Record the start, hold the worker, then record the finish.
     */
    public function handle(): void
    {
        Redis::setex($this->key('started'), 120, (string) microtime(true));

        if ($this->holdSeconds > 0) {
            sleep($this->holdSeconds);
        }

        Redis::setex($this->key('finished'), 120, (string) microtime(true));
    }

    /**
     * Build the Redis key for one lifecycle event.
     */
    private function key(string $event): string
    {
        return $this->marker.':'.$this->label.':'.$event;
    }
}
