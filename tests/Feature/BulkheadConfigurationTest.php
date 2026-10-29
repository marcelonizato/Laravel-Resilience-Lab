<?php

namespace Tests\Feature;

use Tests\TestCase;

class BulkheadConfigurationTest extends TestCase
{
    public function test_each_worker_role_owns_one_queue_and_compose_limits_its_container(): void
    {
        $compose = file_get_contents(base_path('compose.yaml'));
        $this->assertIsString($compose);

        $this->assertStringContainsString('WORKER_ROLE: web', $compose);
        $this->assertStringContainsString('WORKER_ROLE: payments', $compose);
        $this->assertStringContainsString('WORKER_ROLE: shipping', $compose);
        $this->assertStringContainsString('WORKER_ROLE: notifications', $compose);
        $this->assertStringContainsString('WORKER_ROLE: webhooks', $compose);
        $this->assertSame(4, substr_count($compose, 'mem_limit: 512m'));

        /** @var array<string, array<string, mixed>> $defaults */
        $defaults = config('horizon.defaults');

        $this->assertSame(['payments'], $defaults['supervisor-payments']['queue']);
        $this->assertSame(['shipping'], $defaults['supervisor-shipping']['queue']);
        $this->assertSame(['notifications'], $defaults['supervisor-notifications']['queue']);
        $this->assertSame(['webhooks'], $defaults['supervisor-webhooks']['queue']);
        $this->assertSame(1, $defaults['supervisor-payments']['tries']);
        $this->assertSame(1, $defaults['supervisor-notifications']['tries']);
    }
}
