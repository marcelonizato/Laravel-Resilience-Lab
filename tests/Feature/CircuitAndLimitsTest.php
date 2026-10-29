<?php

namespace Tests\Feature;

use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use App\Support\Resilience\CircuitBreaker;
use App\Support\Resilience\DistributedSemaphore;
use App\Support\Resilience\IntegrationGuard;
use App\Support\Resilience\OutboundRateLimit;
use Tests\TestCase;

class CircuitAndLimitsTest extends TestCase
{
    public function test_five_outages_open_the_circuit_and_only_one_probe_is_admitted(): void
    {
        config([
            'resilience.coordination.circuit.failure_threshold' => 5,
            'resilience.coordination.circuit.open_seconds' => 30,
            'resilience.coordination.circuit.probe_lease_seconds' => 15,
        ]);

        $guard = $this->app->make(IntegrationGuard::class);
        $breaker = $this->app->make(CircuitBreaker::class);
        $now = 1_700_000_000;

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $admission = $guard->acquire('payments', 'charge', $now);
            $this->assertTrue($admission->allowed);
            $guard->observe($admission, $this->outage(), $now);
            $guard->release($admission);
        }

        $this->assertSame('closed', $breaker->state('payments', 'charge'));
        $this->assertSame(4, $breaker->failures('payments', 'charge'));

        $opening = $guard->acquire('payments', 'charge', $now);
        $guard->observe($opening, $this->outage(), $now);
        $guard->release($opening);

        $this->assertSame('open', $breaker->state('payments', 'charge'));

        $refused = $guard->acquire('payments', 'charge', $now + 10);
        $this->assertFalse($refused->allowed);
        $this->assertSame('circuit_open', $refused->reason);

        $probe = $guard->acquire('payments', 'charge', $now + 30);
        $second = $guard->acquire('payments', 'charge', $now + 30);

        $this->assertTrue($probe->allowed);
        $this->assertTrue($probe->probe);
        $this->assertFalse($second->allowed);
        $this->assertSame('circuit_open', $second->reason);

        $replacement = $guard->acquire('payments', 'charge', $now + 30 + 15);
        $this->assertTrue($replacement->allowed);
        $this->assertTrue($replacement->probe);
        $guard->observe($replacement, $this->success(), $now + 30 + 15);
        $guard->release($replacement);

        $recovered = $guard->acquire('payments', 'charge', $now + 30 + 15);
        $this->assertTrue($recovered->allowed);
        $this->assertFalse($recovered->probe);
        $this->assertSame('closed', $breaker->state('payments', 'charge'));
        $guard->release($recovered);
        $guard->release($probe);
    }

    public function test_a_decline_and_a_rate_limit_do_not_open_the_circuit(): void
    {
        config(['resilience.coordination.circuit.failure_threshold' => 5]);

        $guard = $this->app->make(IntegrationGuard::class);
        $breaker = $this->app->make(CircuitBreaker::class);
        $now = 1_700_000_100;

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $admission = $guard->acquire('payments', 'charge', $now);
            $this->assertTrue($admission->allowed);
            $guard->observe($admission, new ProviderResult(ProviderOutcome::Failed, 422, 5, null, 'The payment was declined.'), $now);
            $guard->release($admission);
        }

        $this->assertSame('closed', $breaker->state('payments', 'charge'));
        $this->assertSame(0, $breaker->failures('payments', 'charge'));

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $admission = $guard->acquire('shipping', 'create', $now);
            $guard->observe($admission, $this->outage(), $now);
            $guard->release($admission);
        }

        $limited = $guard->acquire('shipping', 'create', $now);
        $guard->observe($limited, new ProviderResult(
            ProviderOutcome::Transient,
            429,
            5,
            null,
            'The provider is rate limited.',
            [],
            '30',
        ), $now);
        $guard->release($limited);

        $this->assertSame(4, $breaker->failures('shipping', 'create'));
        $this->assertSame('closed', $breaker->state('shipping', 'create'));
    }

    public function test_the_semaphore_allows_one_holder_and_recovers_an_expired_lease(): void
    {
        config([
            'resilience.coordination.limits.shipping.concurrency' => 1,
            'resilience.coordination.semaphore_lease_seconds' => 30,
        ]);

        $semaphore = $this->app->make(DistributedSemaphore::class);
        $first = $semaphore->acquire('shipping', 5_000);
        $second = $semaphore->acquire('shipping', 5_000);

        $this->assertTrue($first->acquired);
        $this->assertFalse($second->acquired);
        $this->assertNotSame('', $first->token);

        $recovered = $semaphore->acquire('shipping', 5_030);
        $this->assertTrue($recovered->acquired);
        $this->assertNotSame($first->token, $recovered->token);

        $semaphore->release('shipping', $first);
        $stillHeld = $semaphore->acquire('shipping', 5_030);
        $this->assertFalse($stillHeld->acquired);

        $semaphore->release('shipping', $recovered);
        $this->assertTrue($semaphore->acquire('shipping', 5_030)->acquired);
    }

    public function test_calls_per_minute_are_independent_of_the_semaphore(): void
    {
        config(['resilience.coordination.limits.notifications.per_minute' => 2]);

        $limit = $this->app->make(OutboundRateLimit::class);

        $this->assertTrue($limit->acquire('notifications')->acquired);
        $this->assertTrue($limit->acquire('notifications')->acquired);

        $refused = $limit->acquire('notifications');
        $this->assertFalse($refused->acquired);
        $this->assertGreaterThan(0, $refused->retryAfterSeconds);
    }

    private function outage(): ProviderResult
    {
        return new ProviderResult(ProviderOutcome::Transient, 503, 5, null, 'The provider is unavailable.');
    }

    private function success(): ProviderResult
    {
        return new ProviderResult(ProviderOutcome::Succeeded, 201, 5, 'pay_probe', null);
    }
}
