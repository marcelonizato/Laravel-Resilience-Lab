<?php

namespace App\Domain\Lab;

/**
 * English descriptions of the failure-lab scenarios.
 *
 * The internal simulator token is not part of this catalog.
 */
final class LabCatalog
{
    /**
     * @return list<array{id: string, label: string, summary: string, expected: string, kind: string}>
     */
    public static function list(): array
    {
        $scenarios = [];

        foreach (self::definitions() as $id => $definition) {
            $scenarios[] = [
                'id' => $id,
                'label' => $definition['label'],
                'summary' => $definition['summary'],
                'expected' => $definition['expected'],
                'kind' => $definition['kind'],
            ];
        }

        return $scenarios;
    }

    /**
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(self::definitions());
    }

    /**
     * @return array{label: string, summary: string, expected: string, kind: string, mode: string, delay_ms: int, retry_after_seconds: int, fail_count: int, malformed_kind: string}|null
     */
    public static function find(string $id): ?array
    {
        return self::definitions()[$id] ?? null;
    }

    /**
     * @return array<string, array{label: string, summary: string, expected: string, kind: string, mode: string, delay_ms: int, retry_after_seconds: int, fail_count: int, malformed_kind: string}>
     */
    private static function definitions(): array
    {
        return [
            'normal' => self::mode(
                'Normal',
                'The provider stores the effect and returns a valid response.',
                'The next call succeeds. A repeated idempotency key keeps the original row.',
                'normal',
            ),
            'slow' => self::mode(
                'Slow',
                'The provider waits before storing the effect.',
                'The caller times out. The effect can appear in the ledger after the wait, so a lost response stays unknown until lookup.',
                'slow',
                5000,
            ),
            'unavailable' => self::mode(
                'Unavailable',
                'The provider answers 503 and stores nothing.',
                'The operation is rescheduled. No charge, shipment, notification, or quote is added for that attempt.',
                'unavailable',
            ),
            'rate_limited' => self::mode(
                'Rate limited',
                'The provider answers 429 with Retry-After and stores nothing.',
                'The queue waits for the indicated delay. The circuit stays closed because a quota response is not an outage.',
                'rate_limited',
                5000,
                30,
            ),
            'fail_first' => self::mode(
                'Fail first',
                'The provider fails a counted number of requests, then recovers.',
                'The first counted calls return 503 with no ledger row. The next call stores one effect.',
                'fail_first',
                5000,
                30,
                2,
            ),
            'malformed' => self::mode(
                'Malformed',
                'The provider answers 200 with invalid JSON or a body that omits required fields.',
                'The call is stored as unknown or rescheduled. The ledger does not gain a row for that attempt.',
                'malformed',
                5000,
                30,
                0,
                'invalid_json',
            ),
            'response_lost' => self::mode(
                'Response lost',
                'The provider stores the effect, then waits before answering.',
                'The caller times out and the payment stays unknown. A lookup during the wait already finds the stored charge.',
                'response_lost',
                5000,
            ),
            'duplicate_webhook' => self::webhook(
                'Duplicate webhook',
                'The simulator queues the same payment event id twice.',
                'The application accepts the first delivery and acknowledges the second without applying it again.',
            ),
            'out_of_order_webhook' => self::webhook(
                'Out-of-order webhook',
                'The simulator queues a newer payment version, then an older version.',
                'The newer success is kept. The older failure does not change that payment.',
            ),
        ];
    }

    /**
     * @return array{label: string, summary: string, expected: string, kind: string, mode: string, delay_ms: int, retry_after_seconds: int, fail_count: int, malformed_kind: string}
     */
    private static function mode(
        string $label,
        string $summary,
        string $expected,
        string $mode,
        int $delayMs = 5000,
        int $retryAfterSeconds = 30,
        int $failCount = 0,
        string $malformedKind = 'invalid_json',
    ): array {
        return [
            'label' => $label,
            'summary' => $summary,
            'expected' => $expected,
            'kind' => 'mode',
            'mode' => $mode,
            'delay_ms' => $delayMs,
            'retry_after_seconds' => $retryAfterSeconds,
            'fail_count' => $failCount,
            'malformed_kind' => $malformedKind,
        ];
    }

    /**
     * @return array{label: string, summary: string, expected: string, kind: string, mode: string, delay_ms: int, retry_after_seconds: int, fail_count: int, malformed_kind: string}
     */
    private static function webhook(string $label, string $summary, string $expected): array
    {
        $definition = self::mode($label, $summary, $expected, 'normal');
        $definition['kind'] = 'webhook';

        return $definition;
    }
}
