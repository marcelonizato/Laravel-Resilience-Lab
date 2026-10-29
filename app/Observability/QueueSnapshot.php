<?php

namespace App\Observability;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Reads Redis queue depth and the oldest ready job's wait time.
 *
 * Missing measurements stay null. A depth of zero is reported only after Redis answers.
 */
final class QueueSnapshot
{
    /**
     * @var list<string>
     */
    private const QUEUES = ['payments', 'shipping', 'notifications', 'webhooks'];

    /**
     * Capture the current queue lists.
     *
     * @return array{available: bool, message: string|null, items: list<array{name: string, depth: int|null, delayed: int|null, reserved: int|null, oldest_wait_seconds: int|null}>}
     */
    public function capture(): array
    {
        try {
            $connection = config('queue.connections.redis.connection');
            $redis = Redis::connection(is_string($connection) && $connection !== '' ? $connection : 'default');
            $redis->ping();
            $items = [];

            foreach (self::QUEUES as $name) {
                $key = 'queues:'.$name;
                $depth = (int) $redis->llen($key);
                $raw = $depth > 0 ? $redis->lindex($key, 0) : null;
                $items[] = [
                    'name' => $name,
                    'depth' => $depth,
                    'delayed' => (int) $redis->zcard($key.':delayed'),
                    'reserved' => (int) $redis->zcard($key.':reserved'),
                    'oldest_wait_seconds' => $this->waitSeconds(is_string($raw) ? $raw : null),
                ];
            }

            return [
                'available' => true,
                'message' => null,
                'items' => $items,
            ];
        } catch (Throwable) {
            return [
                'available' => false,
                'message' => 'Queue depth could not be read from Redis.',
                'items' => array_map(fn (string $name): array => [
                    'name' => $name,
                    'depth' => null,
                    'delayed' => null,
                    'reserved' => null,
                    'oldest_wait_seconds' => null,
                ], self::QUEUES),
            ];
        }
    }

    /**
     * Seconds since the oldest ready payload was pushed. Null when the payload has no timestamp.
     */
    private function waitSeconds(?string $payload): ?int
    {
        if ($payload === null) {
            return null;
        }

        $decoded = json_decode($payload, true);

        if (! is_array($decoded) || ! is_numeric($decoded['createdAt'] ?? null)) {
            return null;
        }

        return max(0, time() - (int) $decoded['createdAt']);
    }
}
