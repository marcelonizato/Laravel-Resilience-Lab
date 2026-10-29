<?php

namespace App\Support\Resilience;

use Illuminate\Support\Str;

/**
 * Limits simultaneous provider calls across workers.
 *
 * Holders are members of one sorted set. The score is the lease expiry, so a
 * crashed worker's slot can be taken after the lease ends. Release deletes
 * only the caller's ownership token. This class does not wait in a loop.
 */
final class DistributedSemaphore
{
    /**
     * Create the semaphore over the default Redis connection.
     */
    public function __construct(
        private readonly RedisScripts $redis,
        private readonly CoordinationKeys $keys,
    ) {}

    /**
     * Take one slot for a provider or return a delay hint.
     */
    public function acquire(string $provider, ?int $now = null): HeldSlot
    {
        $limit = $this->limit($provider);

        if ($limit <= 0) {
            return new HeldSlot(false, $this->deferSeconds());
        }

        $now ??= time();
        $token = (string) Str::uuid();
        $raw = $this->redis->eval(
            $this->acquireScript(),
            1,
            $this->keys->semaphore($provider),
            (string) $now,
            (string) $this->leaseSeconds(),
            (string) $limit,
            $token,
            (string) $this->deferSeconds(),
        );

        if ($this->intAt($raw, 0) === 1) {
            return new HeldSlot(true, 0, $token);
        }

        return new HeldSlot(false, max(1, $this->intAt($raw, 1)));
    }

    /**
     * Release a slot when the stored token still belongs to this caller.
     */
    public function release(string $provider, HeldSlot $slot): void
    {
        if (! $slot->acquired || $slot->token === '') {
            return;
        }

        $this->redis->eval(
            $this->releaseScript(),
            1,
            $this->keys->semaphore($provider),
            $slot->token,
        );
    }

    private function acquireScript(): string
    {
        return <<<'LUA'
local key = KEYS[1]
local now = tonumber(ARGV[1])
local lease = tonumber(ARGV[2])
local limit = tonumber(ARGV[3])
local token = ARGV[4]
local fallback = tonumber(ARGV[5])
redis.call('ZREMRANGEBYSCORE', key, '-inf', now)
local count = redis.call('ZCARD', key)
if count >= limit then
  local next = redis.call('ZRANGE', key, 0, 0, 'WITHSCORES')
  local retry = fallback
  if next[2] then
    retry = math.max(1, math.ceil(tonumber(next[2]) - now))
  end
  return {0, tostring(retry)}
end
redis.call('ZADD', key, now + lease, token)
redis.call('EXPIRE', key, lease + 60)
return {1, token}
LUA;
    }

    private function releaseScript(): string
    {
        return <<<'LUA'
return redis.call('ZREM', KEYS[1], ARGV[1])
LUA;
    }

    private function limit(string $provider): int
    {
        $value = config('resilience.coordination.limits.'.$provider.'.concurrency');

        return is_numeric($value) ? (int) $value : 2;
    }

    private function leaseSeconds(): int
    {
        $value = config('resilience.coordination.semaphore_lease_seconds');

        return is_numeric($value) ? (int) $value : 30;
    }

    private function deferSeconds(): int
    {
        $value = config('resilience.coordination.concurrency_defer_seconds');

        return is_numeric($value) ? (int) $value : 2;
    }

    private function intAt(mixed $raw, int $index): int
    {
        if (! is_array($raw) || ! array_key_exists($index, $raw) || ! is_numeric($raw[$index])) {
            return 0;
        }

        return (int) $raw[$index];
    }
}
