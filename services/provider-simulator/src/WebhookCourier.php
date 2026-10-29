<?php

namespace ProviderSimulator;

/**
 * Signs queued webhook bodies and posts them to the application.
 *
 * The signature uses the delivery timestamp and the stored body bytes, matching
 * the application's HMAC-SHA256 check. Secrets are not written to the ledger.
 */
final class WebhookCourier
{
    /**
     * @param  array<string, string>  $secrets
     */
    public function __construct(
        private readonly Ledger $ledger,
        private readonly HttpPoster $poster,
        private readonly string $callbackBase,
        private readonly array $secrets,
    ) {}

    /**
     * Deliver due webhooks. Returns how many were accepted.
     */
    public function deliverDue(int $now, int $limit = 20): int
    {
        $accepted = 0;

        foreach ($this->ledger->claimDueWebhooks($now, $limit) as $row) {
            if ($this->deliver($row, $now)) {
                $accepted++;
            }
        }

        return $accepted;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function deliver(array $row, int $now): bool
    {
        $id = $row['id'] ?? null;
        $provider = $row['provider'] ?? null;
        $body = $row['body'] ?? null;
        $attempts = $row['attempts'] ?? 0;

        if (! is_numeric($id) || ! is_string($provider) || ! is_string($body)) {
            return false;
        }

        $secret = $this->secrets[$provider] ?? '';

        if ($secret === '') {
            $this->ledger->releaseWebhook((int) $id, $now + 30, 'The webhook secret is not configured.');

            return false;
        }

        $timestamp = (string) $now;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        $url = rtrim($this->callbackBase, '/').'/api/webhooks/'.$provider;

        try {
            $status = $this->poster->post($url, $body, [
                'X-Webhook-Timestamp' => $timestamp,
                'X-Webhook-Signature' => $signature,
            ]);
        } catch (\Throwable) {
            $status = 0;
        }

        if ($status >= 200 && $status < 300) {
            $this->ledger->completeWebhook((int) $id, gmdate('c', $now));

            return true;
        }

        $backoff = min(60, max(2, (is_numeric($attempts) ? (int) $attempts : 1) * 2));
        $this->ledger->releaseWebhook((int) $id, $now + $backoff, 'The application did not accept the webhook.');

        return false;
    }
}
