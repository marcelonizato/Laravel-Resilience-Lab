<?php

require dirname(__DIR__).'/bootstrap.php';

use ProviderSimulator\Application;
use ProviderSimulator\Ledger;

$ledgerPath = getenv('LEDGER_PATH');
$token = getenv('INTERNAL_TOKEN');

$application = new Application(
    new Ledger(is_string($ledgerPath) && $ledgerPath !== '' ? $ledgerPath : '/data/ledger.sqlite'),
    is_string($token) ? $token : '',
);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH);
$body = file_get_contents('php://input');
$headers = function_exists('getallheaders') ? getallheaders() : [];

if (! is_string($path)) {
    $path = '/';
}

if (! is_string($body)) {
    $body = '';
}

if (! is_array($headers)) {
    $headers = [];
}

$normalizedHeaders = [];

foreach ($headers as $name => $value) {
    if (is_string($name) && is_string($value)) {
        $normalizedHeaders[$name] = $value;
    }
}

$response = $application->handle($method, $path, $body, $normalizedHeaders);

http_response_code($response->status);
header('Content-Type: application/json');

foreach ($response->headers as $name => $value) {
    if (! str_contains($name, "\n") && ! str_contains($name, "\r") && ! str_contains($value, "\n") && ! str_contains($value, "\r")) {
        header($name.': '.$value);
    }
}

echo $response->body();
