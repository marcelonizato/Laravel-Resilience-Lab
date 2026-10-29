<?php

namespace ProviderSimulator;

/**
 * A JSON HTTP response produced by the simulator.
 */
final class HttpResponse
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     * @param  string|null  $raw  When set, this exact body is sent instead of JSON. Used for the malformed mode.
     */
    public function __construct(
        public readonly int $status,
        public readonly array $payload,
        public readonly array $headers = [],
        public readonly ?string $raw = null,
    ) {}

    /**
     * Encode the payload as a JSON document, or return the raw malformed body.
     */
    public function body(): string
    {
        if ($this->raw !== null) {
            return $this->raw;
        }

        return json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
