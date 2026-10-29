<?php

namespace ProviderSimulator;

use RuntimeException;

/**
 * CURL implementation of a single signed webhook POST.
 */
final class CurlHttpPoster implements HttpPoster
{
    /**
     * Post the body and return the HTTP status. A transport failure returns 0.
     *
     * @param  array<string, string>  $headers
     */
    public function post(string $url, string $body, array $headers): int
    {
        if (! function_exists('curl_init')) {
            throw new RuntimeException('The webhook courier requires the curl extension.');
        }

        $handle = curl_init($url);

        if ($handle === false) {
            return 0;
        }

        $lines = ['Content-Type: application/json'];

        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 1,
        ]);

        curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return is_int($status) ? $status : 0;
    }
}
