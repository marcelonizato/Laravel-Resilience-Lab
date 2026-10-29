<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProviderSimulator\Application;
use ProviderSimulator\HttpPoster;
use ProviderSimulator\Ledger;
use ProviderSimulator\Sleeper;
use ProviderSimulator\WebhookCourier;

class ProviderSimulatorTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        require_once dirname(__DIR__, 2).'/services/provider-simulator/bootstrap.php';

        $this->path = sys_get_temp_dir().'/simulator-'.bin2hex(random_bytes(8)).'.sqlite';
    }

    protected function tearDown(): void
    {
        foreach ([$this->path, $this->path.'-wal', $this->path.'-shm'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_a_repeated_payment_key_stores_one_charge(): void
    {
        $application = $this->application();
        $body = (string) json_encode([
            'idempotency_key' => 'payment-key-1',
            'amount_cents' => 1800,
            'currency' => 'USD',
        ]);

        $created = $application->handle('POST', '/payments', $body);
        $replayed = $application->handle('POST', '/payments', $body);

        $this->assertSame(201, $created->status);
        $this->assertSame(200, $replayed->status);
        $this->assertTrue($replayed->payload['replayed']);
        $this->assertSame($created->payload['provider_reference'], $replayed->payload['provider_reference']);
        $this->assertSame(1, $application->handle('GET', '/control/ledger', '', [
            'X-Internal-Token' => 'secret',
        ])->payload['charges']);
    }

    public function test_slow_mode_waits_before_the_charge_is_readable(): void
    {
        $sleeper = new class implements Sleeper
        {
            public int $milliseconds = 0;

            public function sleepMilliseconds(int $milliseconds): void
            {
                $this->milliseconds += $milliseconds;
            }
        };
        $application = $this->application($sleeper);

        $configured = $application->handle('PUT', '/control/providers/payments', (string) json_encode([
            'mode' => 'slow',
            'delay_ms' => 40,
        ]), ['X-Internal-Token' => 'secret']);

        $this->assertSame(200, $configured->status);
        $this->assertSame('The provider will wait before committing each request.', $configured->payload['message']);

        $application->handle('POST', '/payments', (string) json_encode([
            'idempotency_key' => 'slow-key-1',
            'amount_cents' => 500,
            'currency' => 'USD',
        ]));

        $this->assertSame(40, $sleeper->milliseconds);
        $this->assertSame(200, $application->handle('GET', '/payments/by-key/slow-key-1', '')->status);
    }

    public function test_control_routes_reject_a_missing_token(): void
    {
        $response = $this->application()->handle('POST', '/control/reset', '');

        $this->assertSame(401, $response->status);
        $this->assertSame('The internal token is missing or invalid.', $response->payload['message']);
    }

    public function test_malformed_json_is_rejected_in_english(): void
    {
        $response = $this->application()->handle('POST', '/payments', '{');

        $this->assertSame(400, $response->status);
        $this->assertSame('The request body must be a JSON object.', $response->payload['message']);
    }

    public function test_fail_first_mode_fails_a_counted_number_of_times_then_stores_one_charge(): void
    {
        $application = $this->application();
        $configured = $application->handle('PUT', '/control/providers/payments', (string) json_encode([
            'mode' => 'fail_first',
            'fail_count' => 2,
        ]), ['X-Internal-Token' => 'secret']);

        $this->assertSame(200, $configured->status);
        $this->assertSame('The provider will fail a counted number of requests, then recover.', $configured->payload['message']);

        $body = (string) json_encode([
            'idempotency_key' => 'fail-first-key',
            'amount_cents' => 1800,
            'currency' => 'USD',
        ]);

        $this->assertSame(503, $application->handle('POST', '/payments', $body)->status);
        $this->assertSame(503, $application->handle('POST', '/payments', $body)->status);
        $this->assertSame(404, $application->handle('GET', '/payments/by-key/fail-first-key', '')->status);

        $recovered = $application->handle('POST', '/payments', $body);

        $this->assertSame(201, $recovered->status);
        $this->assertSame(1, $application->handle('GET', '/control/ledger', '', [
            'X-Internal-Token' => 'secret',
        ])->payload['charges']);
    }

    public function test_malformed_mode_returns_invalid_json_and_stores_nothing(): void
    {
        $application = $this->application();
        $application->handle('PUT', '/control/providers/payments', (string) json_encode([
            'mode' => 'malformed',
            'malformed_kind' => 'invalid_json',
        ]), ['X-Internal-Token' => 'secret']);

        $response = $application->handle('POST', '/payments', (string) json_encode([
            'idempotency_key' => 'malformed-key',
            'amount_cents' => 1800,
            'currency' => 'USD',
        ]));

        $this->assertSame(200, $response->status);
        $this->assertSame('{', $response->body());
        $this->assertSame(404, $application->handle('GET', '/payments/by-key/malformed-key', '')->status);
    }

    public function test_missing_fields_mode_omits_the_provider_reference(): void
    {
        $application = $this->application();
        $application->handle('PUT', '/control/providers/shipping', (string) json_encode([
            'mode' => 'malformed',
            'malformed_kind' => 'missing_fields',
        ]), ['X-Internal-Token' => 'secret']);

        $response = $application->handle('POST', '/shipping/quotes', '{}');

        $this->assertSame(200, $response->status);
        $this->assertArrayNotHasKey('provider_reference', $response->payload);
        $this->assertSame(0, $application->handle('GET', '/control/ledger', '', [
            'X-Internal-Token' => 'secret',
        ])->payload['quotes']);
    }

    public function test_response_lost_mode_stores_the_charge_before_waiting(): void
    {
        $application = $this->application();
        $sleeper = new class($application) implements Sleeper
        {
            public int $milliseconds = 0;

            public int $statusDuringWait = 0;

            public function __construct(private Application $application) {}

            public function sleepMilliseconds(int $milliseconds): void
            {
                $this->milliseconds += $milliseconds;
                $this->statusDuringWait = $this->application->handle('GET', '/payments/by-key/lost-key', '')->status;
            }
        };
        $application = $this->application($sleeper);
        $application->handle('PUT', '/control/providers/payments', (string) json_encode([
            'mode' => 'response_lost',
            'delay_ms' => 40,
        ]), ['X-Internal-Token' => 'secret']);

        $response = $application->handle('POST', '/payments', (string) json_encode([
            'idempotency_key' => 'lost-key',
            'amount_cents' => 500,
            'currency' => 'USD',
        ]));

        $this->assertSame(201, $response->status);
        $this->assertSame(40, $sleeper->milliseconds);
        $this->assertSame(200, $sleeper->statusDuringWait);
    }

    public function test_slow_mode_does_not_store_the_charge_until_the_wait_finishes(): void
    {
        $application = $this->application();
        $probe = new class($application) implements Sleeper
        {
            public int $statusDuringWait = 0;

            public function __construct(private Application $application) {}

            public function sleepMilliseconds(int $milliseconds): void
            {
                $this->statusDuringWait = $this->application->handle('GET', '/payments/by-key/slow-during', '')->status;
            }
        };
        $application = $this->application($probe);
        $application->handle('PUT', '/control/providers/payments', (string) json_encode([
            'mode' => 'slow',
            'delay_ms' => 40,
        ]), ['X-Internal-Token' => 'secret']);

        $application->handle('POST', '/payments', (string) json_encode([
            'idempotency_key' => 'slow-during',
            'amount_cents' => 500,
            'currency' => 'USD',
        ]));

        $this->assertSame(404, $probe->statusDuringWait);
        $this->assertSame(200, $application->handle('GET', '/payments/by-key/slow-during', '')->status);
    }

    public function test_duplicate_and_out_of_order_webhooks_are_queued_and_signed(): void
    {
        $application = $this->application();
        $duplicate = $application->handle('POST', '/control/webhooks', (string) json_encode([
            'deliveries' => [
                $this->webhook('evt-duplicate', 1, 0),
                $this->webhook('evt-duplicate', 1, 1),
            ],
        ]), ['X-Internal-Token' => 'secret']);

        $this->assertSame(202, $duplicate->status);
        $this->assertSame(2, $duplicate->payload['queued']);

        $ordered = $application->handle('POST', '/control/webhooks', (string) json_encode([
            'deliveries' => [
                $this->webhook('evt-new', 2, 0, 'payment.succeeded'),
                $this->webhook('evt-old', 1, 1, 'payment.failed'),
            ],
        ]), ['X-Internal-Token' => 'secret']);

        $this->assertSame(202, $ordered->status);
        $this->assertSame('Webhook deliveries were queued. The simulator worker signs and sends them.', $ordered->payload['message']);

        $poster = new class implements HttpPoster
        {
            /**
             * @var list<array{url: string, body: string, headers: array<string, string>}>
             */
            public array $posted = [];

            public function post(string $url, string $body, array $headers): int
            {
                $this->posted[] = ['url' => $url, 'body' => $body, 'headers' => $headers];

                return 202;
            }
        };
        $ledger = new Ledger($this->path);
        $courier = new WebhookCourier($ledger, $poster, 'http://laravel.test', [
            'payments' => 'payments-demo-secret',
        ]);

        $this->assertSame(4, $courier->deliverDue(time() + 10));
        $this->assertCount(4, $poster->posted);
        $this->assertSame('http://laravel.test/api/webhooks/payments', $poster->posted[0]['url']);

        $timestamp = $poster->posted[0]['headers']['X-Webhook-Timestamp'];
        $this->assertSame(
            hash_hmac('sha256', $timestamp.'.'.$poster->posted[0]['body'], 'payments-demo-secret'),
            $poster->posted[0]['headers']['X-Webhook-Signature'],
        );
        $this->assertSame(0, $courier->deliverDue(time() + 10));
        $this->assertSame(4, $ledger->snapshot()['webhook_deliveries']['delivered']);
    }

    /**
     * @return array<string, mixed>
     */
    private function webhook(string $eventId, int $version, int $delay, string $type = 'payment.succeeded'): array
    {
        return [
            'event_id' => $eventId,
            'event_type' => $type,
            'version' => $version,
            'delay_seconds' => $delay,
            'idempotency_key' => 'payment-key-1',
            'provider_reference' => 'pay_demo',
            'amount_cents' => 1800,
            'currency' => 'USD',
        ];
    }

    public function test_unavailable_mode_stores_no_charge(): void
    {
        $application = $this->application();
        $application->handle('PUT', '/control/providers/payments', (string) json_encode([
            'mode' => 'unavailable',
        ]), ['X-Internal-Token' => 'secret']);

        $response = $application->handle('POST', '/payments', (string) json_encode([
            'idempotency_key' => 'payment-key-unavailable',
            'amount_cents' => 1800,
            'currency' => 'USD',
        ]));

        $this->assertSame(503, $response->status);
        $this->assertSame('The provider is unavailable.', $response->payload['message']);
        $this->assertSame(404, $application->handle('GET', '/payments/by-key/payment-key-unavailable', '')->status);
    }

    public function test_rate_limited_mode_returns_retry_after_without_a_charge(): void
    {
        $application = $this->application();
        $application->handle('PUT', '/control/providers/payments', (string) json_encode([
            'mode' => 'rate_limited',
            'retry_after_seconds' => 45,
        ]), ['X-Internal-Token' => 'secret']);

        $response = $application->handle('POST', '/payments', (string) json_encode([
            'idempotency_key' => 'payment-key-limited',
            'amount_cents' => 1800,
            'currency' => 'USD',
        ]));

        $this->assertSame(429, $response->status);
        $this->assertSame('45', $response->headers['Retry-After']);
        $this->assertSame(404, $application->handle('GET', '/payments/by-key/payment-key-limited', '')->status);
    }

    public function test_two_processes_store_one_charge_for_the_same_key(): void
    {
        $key = 'concurrent-'.bin2hex(random_bytes(4));
        $start = $this->path.'.start';
        $script = $this->path.'.php';
        new Ledger($this->path);
        file_put_contents($script, <<<'PHP'
<?php
require $argv[1];
$ready = $argv[5];
file_put_contents($ready, 'ready');
$deadline = microtime(true) + 5;
while (! is_file($argv[4])) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, 'The start signal did not arrive.');
        exit(1);
    }
    usleep(1000);
}
$ledger = new ProviderSimulator\Ledger($argv[2]);
$result = $ledger->charge($argv[3], 2499, 'USD');
fwrite(STDOUT, json_encode([
    'created' => $result['created'],
    'reference' => $result['row']['provider_reference'],
], JSON_THROW_ON_ERROR));
PHP);

        $processes = [];

        try {
            foreach (['a', 'b'] as $name) {
                $ready = $this->path.'.ready-'.$name;
                $stdout = $this->path.'.out-'.$name;
                $stderr = $this->path.'.err-'.$name;
                $process = proc_open(
                    [
                        PHP_BINARY,
                        $script,
                        dirname(__DIR__, 2).'/services/provider-simulator/bootstrap.php',
                        $this->path,
                        $key,
                        $start,
                        $ready,
                    ],
                    [
                        0 => ['file', '/dev/null', 'r'],
                        1 => ['file', $stdout, 'w'],
                        2 => ['file', $stderr, 'w'],
                    ],
                    $pipes,
                );
                $this->assertIsResource($process);
                $processes[] = [
                    'process' => $process,
                    'ready' => $ready,
                    'stdout' => $stdout,
                    'stderr' => $stderr,
                ];
            }

            $deadline = microtime(true) + 5;
            while (microtime(true) < $deadline) {
                $readyCount = 0;
                foreach ($processes as $process) {
                    if (is_file($process['ready'])) {
                        $readyCount++;
                    }
                }
                if ($readyCount === 2) {
                    break;
                }
                usleep(1000);
            }
            $this->assertCount(2, array_filter($processes, static fn (array $process): bool => is_file($process['ready'])));
            file_put_contents($start, 'go');

            $results = [];
            foreach ($processes as $process) {
                $exit = $this->waitForProcess($process['process'], 5);
                $stdout = (string) file_get_contents($process['stdout']);
                $stderr = (string) file_get_contents($process['stderr']);
                $this->assertSame(0, $exit, trim($stdout."\n".$stderr));
                $decoded = json_decode($stdout, true);
                $this->assertIsArray($decoded);
                $results[] = $decoded;
            }

            $created = array_values(array_filter(
                $results,
                static fn (array $result): bool => $result['created'] === true,
            ));
            $this->assertCount(1, $created);
            $this->assertSame($results[0]['reference'], $results[1]['reference']);

            $charge = (new Ledger($this->path))->findCharge($key);
            $this->assertIsArray($charge);
            $this->assertSame('USD', $charge['currency']);
            $this->assertSame(2499, (int) $charge['amount_cents']);
        } finally {
            foreach ($processes as $process) {
                $status = proc_get_status($process['process']);
                if ($status['running']) {
                    proc_terminate($process['process']);
                }
                proc_close($process['process']);
                foreach (['ready', 'stdout', 'stderr'] as $path) {
                    if (is_file($process[$path])) {
                        unlink($process[$path]);
                    }
                }
            }
            foreach ([$start, $script] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    /**
     * Wait until a child process exits.
     */
    private function waitForProcess(mixed $process, int $seconds): int
    {
        $deadline = microtime(true) + $seconds;

        do {
            $status = proc_get_status($process);
            if (! $status['running']) {
                return $status['exitcode'];
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        return 1;
    }

    private function application(?Sleeper $sleeper = null): Application
    {
        $sleeper ??= new class implements Sleeper
        {
            public function sleepMilliseconds(int $milliseconds): void {}
        };

        return new Application(new Ledger($this->path), 'secret', $sleeper);
    }
}
