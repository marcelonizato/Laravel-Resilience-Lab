<?php

namespace ProviderSimulator;

/**
 * Sends one HTTP POST and returns the status code.
 */
interface HttpPoster
{
    /**
     * Post a raw body. Implementations must not log the body or headers.
     *
     * @param  array<string, string>  $headers
     */
    public function post(string $url, string $body, array $headers): int;
}
