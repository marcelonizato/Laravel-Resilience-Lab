<?php

namespace App\Support\Resilience;

/**
 * Counts provider calls per minute, separately from simultaneous calls.
 *
 * The window is one Redis counter. Exhausting it refuses the call and reports
 * the remaining window. It does not sleep and does not open the circuit.
 */
final class OutboundRateLimit
{
    /**
     * Create the limiter over the default Redis connection.
     */
    public function __construct(
        private readonly RedisScripts $redis,
        private readonly CoordinationKeys $keys,
    ) {}

    /**
     * Consume one call from the provider window, or refuse it.
     */
    public function acquire(string $provider): HeldSlot
    {
        $limit = $this->limit($provider);
        $raw = $this->redis->eval(
            $this->script(),
            1,
            $this->keys->rate($provider),
            '60',
            (string) $limit,
        );

        if ($this->intAt($raw, 0) === 1) {
            return new HeldSlot(true, 0);
        }

        return new HeldSlot(false, max(1, $this->intAt($raw, 1)));
    }

    private function script(): string
    {
        return <<<'LUA'
local key = KEYS[1]
local window = tonumber(ARGV[1])
local limit = tonumber(ARGV[2])
if limit <= 0 then
  return {0, tostring(window)}
end
local current = redis.call('INCR', key)
if current == 1 then
  redis.call('EXPIRE', key, window)
end
local ttl = redis.call('TTL', key)
if ttl < 1 then
  ttl = 1
end
if current > limit then
  return {0, tostring(ttl)}
end
return {1, tostring(ttl)}
LUA;
    }

    private function limit(string $provider): int
    {
        $value = config('resilience.coordination.limits.'.$provider.'.per_minute');

        return is_numeric($value) ? (int) $value : 10;
    }

    private function intAt(mixed $raw, int $index): int
    {
        if (! is_array($raw) || ! array_key_exists($index, $raw) || ! is_numeric($raw[$index])) {
            return 0;
        }

        return (int) $raw[$index];
    }
}
