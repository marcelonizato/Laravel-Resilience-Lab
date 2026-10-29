<?php

/**
 * Delivers queued simulator webhooks until the process is stopped.
 *
 * The HTTP server starts this loop in the background. A crash is restarted by
 * the container command. Secrets stay in the environment and are not logged.
 */

require dirname(__DIR__).'/bootstrap.php';

use ProviderSimulator\CurlHttpPoster;
use ProviderSimulator\Ledger;
use ProviderSimulator\WebhookCourier;

$ledgerPath = getenv('LEDGER_PATH');
$ledger = new Ledger(is_string($ledgerPath) && $ledgerPath !== '' ? $ledgerPath : '/data/ledger.sqlite');
$callback = getenv('CALLBACK_BASE_URL');
$callback = is_string($callback) && $callback !== '' ? $callback : 'http://laravel.test';

$secrets = [
    'payments' => getenv('WEBHOOK_SECRET_PAYMENTS') ?: '',
    'shipping' => getenv('WEBHOOK_SECRET_SHIPPING') ?: '',
    'notifications' => getenv('WEBHOOK_SECRET_NOTIFICATIONS') ?: '',
];

$courier = new WebhookCourier($ledger, new CurlHttpPoster, $callback, $secrets);

while (true) {
    try {
        $courier->deliverDue(time());
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Webhook delivery failed: '.$exception->getMessage().PHP_EOL);
    }

    usleep(200000);
}
