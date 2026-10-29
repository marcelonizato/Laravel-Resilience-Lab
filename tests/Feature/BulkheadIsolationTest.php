<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Support\OccupyAssignedQueue;
use Tests\TestCase;
use Throwable;

/**
 * Proves a reserved payment worker finishes while a notification worker is still busy.
 */
class BulkheadIsolationTest extends TestCase
{
    /**
     * @var list<array{process: resource, stdout: string, stderr: string}>
     */
    private array $workers = [];

    private string $marker = '';

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $this->stopWorker($worker['process']);

            foreach ([$worker['stdout'], $worker['stderr']] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }

        if ($this->marker !== '') {
            foreach (['notification-hold', 'notification-backlog', 'payment'] as $label) {
                Redis::del($this->marker.':'.$label.':started', $this->marker.':'.$label.':finished');
            }
        }

        parent::tearDown();
    }

    public function test_a_slow_notification_queue_does_not_block_a_payment_worker(): void
    {
        try {
            Redis::connection()->ping();
        } catch (Throwable $exception) {
            $this->markTestSkipped('Redis is not available: '.$exception->getMessage());
        }

        $suffix = str_replace('-', '', (string) Str::uuid());
        $notificationQueue = 'bulkhead-notifications-'.$suffix;
        $paymentQueue = 'bulkhead-payments-'.$suffix;
        $this->marker = 'bulkhead-demo:'.$suffix;

        Queue::connection('redis')->pushOn(
            $notificationQueue,
            new OccupyAssignedQueue($this->marker, 'notification-hold', 5),
        );
        Queue::connection('redis')->pushOn(
            $notificationQueue,
            new OccupyAssignedQueue($this->marker, 'notification-backlog', 0),
        );

        $notificationWorker = $this->startWorker($notificationQueue);
        $holdStarted = $this->waitUntil(
            fn (): bool => Redis::get($this->marker.':notification-hold:started') !== null,
            10_000,
        );
        $this->assertTrue($holdStarted, $this->workerOutput($notificationWorker));
        $this->assertNull(Redis::get($this->marker.':notification-backlog:started'));
        $this->assertSame(1, $this->readyJobs($notificationQueue));

        Queue::connection('redis')->pushOn(
            $paymentQueue,
            new OccupyAssignedQueue($this->marker, 'payment', 0),
        );
        $paymentWorker = $this->startWorker($paymentQueue);
        $paymentFinished = $this->waitUntil(
            fn (): bool => Redis::get($this->marker.':payment:finished') !== null,
            10_000,
        );

        $this->assertTrue($paymentFinished, $this->workerOutput($paymentWorker));
        $this->assertNull(Redis::get($this->marker.':notification-hold:finished'));
        $this->assertNull(Redis::get($this->marker.':notification-backlog:started'));
        $this->assertSame(0, $this->readyJobs($paymentQueue));
        $this->assertSame(1, $this->readyJobs($notificationQueue));

        $notificationFinished = $this->waitUntil(
            fn (): bool => Redis::get($this->marker.':notification-backlog:finished') !== null,
            12_000,
        );
        $this->assertTrue($notificationFinished, $this->workerOutput($notificationWorker));
        $this->assertSame(0, Queue::connection('redis')->size($notificationQueue));
        $this->assertSame(0, Queue::connection('redis')->size($paymentQueue));
    }

    /**
     * Count jobs still waiting on the queue list. A running job is reserved and is not included.
     */
    private function readyJobs(string $queue): int
    {
        return (int) Redis::llen('queues:'.$queue);
    }

    /**
     * Start one worker that listens only to the given queue.
     *
     * @return array{process: resource, stdout: string, stderr: string}
     */
    private function startWorker(string $queue): array
    {
        $stdout = tempnam(sys_get_temp_dir(), 'bulkhead-out-');
        $stderr = tempnam(sys_get_temp_dir(), 'bulkhead-err-');
        $this->assertNotFalse($stdout);
        $this->assertNotFalse($stderr);

        $process = proc_open(
            [
                PHP_BINARY,
                base_path('artisan'),
                'queue:work',
                'redis',
                '--queue='.$queue,
                '--stop-when-empty',
                '--sleep=1',
                '--tries=1',
                '--timeout=20',
            ],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $stdout, 'a'],
                2 => ['file', $stderr, 'a'],
            ],
            $pipes,
            base_path(),
        );
        $this->assertIsResource($process);

        $worker = [
            'process' => $process,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
        $this->workers[] = $worker;

        return $worker;
    }

    /**
     * @param  array{process: resource, stdout: string, stderr: string}  $worker
     */
    private function workerOutput(array $worker): string
    {
        $stdout = is_file($worker['stdout']) ? (string) file_get_contents($worker['stdout']) : '';
        $stderr = is_file($worker['stderr']) ? (string) file_get_contents($worker['stderr']) : '';

        return trim($stdout."\n".$stderr);
    }

    /**
     * Stop a worker that is still running after the assertion.
     */
    private function stopWorker(mixed $process): void
    {
        if (! is_resource($process)) {
            return;
        }

        $status = proc_get_status($process);

        if ($status['running']) {
            proc_terminate($process);
        }

        proc_close($process);
    }

    /**
     * Poll until the condition is true or the budget expires.
     */
    private function waitUntil(callable $ready, int $timeoutMilliseconds): bool
    {
        $deadline = microtime(true) + ($timeoutMilliseconds / 1000);

        do {
            if ($ready()) {
                return true;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        return false;
    }
}
