<?php

declare(strict_types=1);
use GuzzleHttp\Client;

// T-065 probe: what createSubscriptionInvoiceEmailTemplate needs beyond the published OpenAPI body.
require __DIR__.'/../../vendor/autoload.php';

$secret = null;
foreach (file(__DIR__.'/../../.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    if (str_starts_with($line, 'PORTONE_API_SECRET=')) {
        $secret = trim(substr($line, 19), "\"' ");
    }
}

$http = new Client(['base_uri' => 'https://api.portone.io', 'http_errors' => false, 'headers' => ['Authorization' => 'PortOne '.$secret]]);
$suffix = bin2hex(random_bytes(4));
$steps = [];
$call = function (string $label, string $method, string $path, ?array $body = null) use ($http, &$steps): array {
    $response = $http->request($method, $path, $body === null ? [] : ['json' => $body]);
    $decoded = json_decode((string) $response->getBody(), true);
    $steps[] = ['step' => $label, 'request' => $body, 'status' => $response->getStatusCode(), 'response' => $decoded];

    return is_array($decoded) ? $decoded : [];
};

$base = ['name' => "T-065 probe {$suffix}", 'senders' => ['koKr' => ['companyName' => 'T-065 probe', 'email' => 'billing@example.com']], 'events' => ['PAID']];
$call('spec body only', 'POST', '/invoice-email-templates', $base);
$created = $call('with top-level fromEmail', 'POST', '/invoice-email-templates', $base + ['fromEmail' => 'billing@example.com']);
$id = $created['invoiceEmailTemplate']['id'] ?? $created['id'] ?? null;

if (is_string($id)) {
    $call('get', 'GET', "/invoice-email-templates/{$id}");
    $call('list', 'GET', '/invoice-email-templates');
    $call('patch name only', 'PATCH', "/invoice-email-templates/{$id}", ['name' => "T-065 probe {$suffix} updated"]);
    $call('deactivate', 'POST', "/invoice-email-templates/{$id}/deactivate");
    $call('activate', 'POST', "/invoice-email-templates/{$id}/activate");
    $call('delete', 'DELETE', "/invoice-email-templates/{$id}");
}

file_put_contents(__DIR__.'/observation.json', json_encode(['recordedAt' => gmdate(DATE_ATOM), 'steps' => $steps], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
foreach ($steps as $step) {
    echo $step['status'], ' ', $step['step'], ' ', substr(json_encode($step['response'], JSON_UNESCAPED_UNICODE), 0, 600), "\n";
}
