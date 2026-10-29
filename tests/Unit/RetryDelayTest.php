<?php

namespace Tests\Unit;

use App\Support\Resilience\ExponentialBackoff;
use App\Support\Resilience\RandomInteger;
use App\Support\Resilience\RetryDelay;
use Tests\TestCase;

class RetryDelayTest extends TestCase
{
    public function test_retry_after_seconds_stay_inside_the_documented_bounds(): void
    {
        $delay = $this->delay(0);

        $this->assertSame(1, $delay->seconds(1, '0'));
        $this->assertSame(45, $delay->seconds(1, '45'));
        $this->assertSame(120, $delay->seconds(1, '500'));
    }

    public function test_an_http_date_retry_after_becomes_a_bounded_delay(): void
    {
        $delay = $this->delay(0);
        $now = strtotime('Wed, 21 Oct 2015 07:28:00 GMT');

        $this->assertIsInt($now);
        $this->assertSame(30, $delay->seconds(1, 'Wed, 21 Oct 2015 07:28:30 GMT', $now));
        $this->assertSame(1, $delay->seconds(1, 'Wed, 21 Oct 2015 07:27:00 GMT', $now));
    }

    public function test_an_invalid_retry_after_uses_backoff_and_bounded_jitter(): void
    {
        $delay = $this->delay(1);

        $this->assertSame(1, $delay->seconds(1, 'tomorrow'));
        $this->assertSame(5, $delay->seconds(3, 'tomorrow'));
        $this->assertSame(31, $delay->seconds(10, null));
    }

    /**
     * Build a delay calculator whose jitter is a fixed offset.
     */
    private function delay(int $jitter): RetryDelay
    {
        return new RetryDelay(new ExponentialBackoff, new class($jitter) implements RandomInteger
        {
            public function __construct(private readonly int $jitter) {}

            public function between(int $min, int $max): int
            {
                return max($min, min($max, $this->jitter));
            }
        });
    }
}
