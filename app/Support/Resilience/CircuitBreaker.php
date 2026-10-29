<?php

namespace App\Support\Resilience;

use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use Illuminate\Support\Str;

/**
 * Shared circuit breaker for one provider operation.
 *
 * States are closed, open, and half_open. Transitions use one Redis hash so
 * concurrent workers cannot admit two probes. A business decline or HTTP 422
 * is not an outage. HTTP 429 does not change the failure count; the 429 policy
 * is documented in docs/decisions/circuit-breakers.md.
 */
final class CircuitBreaker
{
    /**
     * Create the breaker over the default Redis connection.
     */
    public function __construct(
        private readonly RedisScripts $redis,
        private readonly CoordinationKeys $keys,
    ) {}

    /**
     * Admit one call or explain how long the circuit stays closed to traffic.
     *
     * `$now` is a unix timestamp. Tests pass a later value to simulate an
     * expired open window or a dead probe without sleeping.
     */
    public function admit(string $provider, string $operation, ?int $now = null): CircuitPermit
    {
        $now ??= time();
        $token = (string) Str::uuid();
        $raw = $this->redis->eval(
            $this->admitScript(),
            1,
            $this->keys->circuit($provider, $operation),
            (string) $now,
            (string) $this->openSeconds(),
            (string) $this->probeLeaseSeconds(),
            $token,
        );

        $decision = $this->stringAt($raw, 0);
        $delay = $this->intAt($raw, 2);

        if ($decision === 'probe') {
            return new CircuitPermit(true, true, $token, 0);
        }

        if ($decision === 'closed') {
            return new CircuitPermit(true, false, '', 0);
        }

        return new CircuitPermit(false, false, '', max(1, $delay));
    }

    /**
     * Record the provider result against the circuit that admitted the call.
     *
     * Timeouts, connection failures, and HTTP 408, 500, 502, 503, and 504 are
     * outages. A definitive response resets the failure sequence. A 429 leaves
     * the sequence unchanged and releases a probe lease when one was held.
     */
    public function record(Admission $admission, ProviderResult $result, ?int $now = null): void
    {
        if ($result->httpStatus === 429) {
            $this->releaseProbe($admission->provider, $admission->operation, $admission->probe, $admission->probeToken, $now);

            return;
        }

        if ($this->isOutage($result)) {
            $this->recordFailure($admission, $now);

            return;
        }

        $this->recordSuccess($admission);
    }

    /**
     * Drop a probe lease without counting the call as success or failure.
     *
     * Used when the caller was admitted and then could not place the HTTP call,
     * and when the provider answered 429.
     */
    public function releaseProbe(string $provider, string $operation, bool $probe, string $token, ?int $now = null): void
    {
        if (! $probe || $token === '') {
            return;
        }

        $now ??= time();
        $this->redis->eval(
            $this->releaseProbeScript(),
            1,
            $this->keys->circuit($provider, $operation),
            (string) $now,
            $token,
        );
    }

    /**
     * Read the current state name. A missing key is closed.
     */
    public function state(string $provider, string $operation): string
    {
        $value = $this->redis->hget($this->keys->circuit($provider, $operation), 'state');

        return is_string($value) && in_array($value, ['closed', 'open', 'half_open'], true) ? $value : 'closed';
    }

    /**
     * Read the consecutive outage count.
     */
    public function failures(string $provider, string $operation): int
    {
        $value = $this->redis->hget($this->keys->circuit($provider, $operation), 'failures');

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * A connection failure, timeout, or listed server status is an outage.
     *
     * HTTP 429 is intentionally excluded.
     */
    public function isOutage(ProviderResult $result): bool
    {
        if ($result->httpStatus === 429) {
            return false;
        }

        if ($result->outcome === ProviderOutcome::Unknown) {
            return true;
        }

        return $result->outcome === ProviderOutcome::Transient
            && in_array($result->httpStatus, [408, 500, 502, 503, 504], true);
    }

    /**
     * Move the open window into the past so the next admission can probe.
     *
     * Production workers wait for the window. Tests use this to avoid sleeping.
     */
    public function expireOpenWindow(string $provider, string $operation): void
    {
        $this->redis->hset(
            $this->keys->circuit($provider, $operation),
            'open_until',
            (string) (time() - 1),
        );
    }

    private function recordFailure(Admission $admission, ?int $now): void
    {
        $now ??= time();
        $this->redis->eval(
            $this->failureScript(),
            1,
            $this->keys->circuit($admission->provider, $admission->operation),
            (string) $now,
            (string) $this->threshold(),
            (string) $this->openSeconds(),
            $admission->probe ? $admission->probeToken : '',
        );
    }

    private function recordSuccess(Admission $admission): void
    {
        $this->redis->eval(
            $this->successScript(),
            1,
            $this->keys->circuit($admission->provider, $admission->operation),
            $admission->probe ? $admission->probeToken : '',
        );
    }

    private function admitScript(): string
    {
        return <<<'LUA'
local key = KEYS[1]
local now = tonumber(ARGV[1])
local openSeconds = tonumber(ARGV[2])
local probeLease = tonumber(ARGV[3])
local token = ARGV[4]
local state = redis.call('HGET', key, 'state')
if not state then
  state = 'closed'
end
local openUntil = tonumber(redis.call('HGET', key, 'open_until') or '0')
local probeUntil = tonumber(redis.call('HGET', key, 'probe_until') or '0')
local probeToken = redis.call('HGET', key, 'probe_token')
if state == 'open' then
  if now < openUntil then
    return {'denied', 'circuit_open', tostring(openUntil - now)}
  end
  state = 'half_open'
end
if state == 'half_open' then
  if probeToken and probeToken ~= '' and now < probeUntil then
    return {'denied', 'circuit_open', tostring(math.max(1, probeUntil - now))}
  end
  redis.call('HSET', key, 'state', 'half_open', 'probe_token', token, 'probe_until', now + probeLease)
  redis.call('EXPIRE', key, openSeconds + probeLease + 120)
  return {'probe', 'half_open', '0'}
end
return {'closed', 'closed', '0'}
LUA;
    }

    private function failureScript(): string
    {
        return <<<'LUA'
local key = KEYS[1]
local now = tonumber(ARGV[1])
local threshold = tonumber(ARGV[2])
local openSeconds = tonumber(ARGV[3])
local token = ARGV[4]
local state = redis.call('HGET', key, 'state') or 'closed'
if state == 'half_open' then
  local current = redis.call('HGET', key, 'probe_token') or ''
  if token ~= '' and current ~= token then
    return 'ignored'
  end
  redis.call('HSET', key, 'state', 'open', 'failures', threshold, 'open_until', now + openSeconds, 'probe_token', '', 'probe_until', 0)
  redis.call('EXPIRE', key, openSeconds + 120)
  return 'open'
end
local failures = tonumber(redis.call('HGET', key, 'failures') or '0') + 1
if failures >= threshold then
  redis.call('HSET', key, 'state', 'open', 'failures', failures, 'open_until', now + openSeconds, 'probe_token', '', 'probe_until', 0)
  redis.call('EXPIRE', key, openSeconds + 120)
  return 'open'
end
redis.call('HSET', key, 'state', 'closed', 'failures', failures, 'probe_token', '', 'probe_until', 0)
redis.call('EXPIRE', key, 3600)
return 'closed'
LUA;
    }

    private function successScript(): string
    {
        return <<<'LUA'
local key = KEYS[1]
local token = ARGV[1]
local state = redis.call('HGET', key, 'state') or 'closed'
if state == 'half_open' then
  local current = redis.call('HGET', key, 'probe_token') or ''
  if token ~= '' and current ~= token then
    return 'ignored'
  end
end
redis.call('HSET', key, 'state', 'closed', 'failures', 0, 'open_until', 0, 'probe_token', '', 'probe_until', 0)
redis.call('EXPIRE', key, 3600)
return 'closed'
LUA;
    }

    private function releaseProbeScript(): string
    {
        return <<<'LUA'
local key = KEYS[1]
local now = tonumber(ARGV[1])
local token = ARGV[2]
local state = redis.call('HGET', key, 'state') or 'closed'
local current = redis.call('HGET', key, 'probe_token') or ''
if state ~= 'half_open' or current == '' or current ~= token then
  return 0
end
redis.call('HSET', key, 'probe_token', '', 'probe_until', now)
return 1
LUA;
    }

    private function stringAt(mixed $raw, int $index): string
    {
        if (! is_array($raw) || ! array_key_exists($index, $raw)) {
            return '';
        }

        $value = $raw[$index];

        return is_string($value) || is_numeric($value) ? (string) $value : '';
    }

    private function intAt(mixed $raw, int $index): int
    {
        $value = $this->stringAt($raw, $index);

        return is_numeric($value) ? (int) $value : 1;
    }

    private function threshold(): int
    {
        $value = config('resilience.coordination.circuit.failure_threshold');

        return is_numeric($value) ? (int) $value : 5;
    }

    private function openSeconds(): int
    {
        $value = config('resilience.coordination.circuit.open_seconds');

        return is_numeric($value) ? (int) $value : 30;
    }

    private function probeLeaseSeconds(): int
    {
        $value = config('resilience.coordination.circuit.probe_lease_seconds');

        return is_numeric($value) ? (int) $value : 15;
    }
}
