<?php

namespace App\Support\Resilience;

use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use RuntimeException;

/**
 * Runs Redis scripts through Laravel's phpredis connection.
 *
 * The phpredis extension types eval as a script plus an argument array.
 * Laravel's connection types it as a script, a key count, and then the keys
 * and arguments. This class calls the Laravel method so the key count matches
 * the script.
 */
final class RedisScripts
{
    /**
     * Create the script runner.
     */
    public function __construct(private readonly Factory $redis) {}

    /**
     * Evaluate a script. The first `$numberOfKeys` arguments are keys.
     */
    public function eval(string $script, int $numberOfKeys, string ...$arguments): mixed
    {
        return $this->connection()->eval($script, $numberOfKeys, ...$arguments);
    }

    /**
     * Read one hash field.
     */
    public function hget(string $key, string $field): mixed
    {
        return $this->connection()->hget($key, $field);
    }

    /**
     * Write one hash field.
     */
    public function hset(string $key, string $field, string $value): mixed
    {
        return $this->connection()->hset($key, $field, $value);
    }

    /**
     * Use the phpredis connection configured for this application.
     */
    private function connection(): PhpRedisConnection
    {
        $connection = $this->redis->connection();

        if (! $connection instanceof PhpRedisConnection) {
            throw new RuntimeException('Outbound coordination requires the phpredis Redis client.');
        }

        return $connection;
    }
}
