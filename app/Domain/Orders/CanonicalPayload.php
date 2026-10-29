<?php

namespace App\Domain\Orders;

/**
 * Stable JSON encoding used to detect a changed idempotent payload.
 */
final class CanonicalPayload
{
    /**
     * Hash the canonical JSON form of a payload.
     *
     * Object keys are sorted. List order is preserved, so reordering items is a different payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function hash(array $payload): string
    {
        $encoded = json_encode(
            $this->sortKeys($payload),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $encoded);
    }

    /**
     * Sort associative keys without changing list order.
     */
    private function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->sortKeys(...), $value);
        }

        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = $this->sortKeys($item);
        }

        return $value;
    }
}
