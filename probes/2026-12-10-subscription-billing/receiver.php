<?php

declare(strict_types=1);

// T-057 webhook receiver. Router for:
//   php -S 127.0.0.1:8001 probes/2026-12-10-subscription-billing/receiver.php
// The cloudflared tunnel (composer tunnel) forwards the PortOne console webhook URL here.
// Each POST is verified with the real webhook secret and appended to
// captures.local.jsonl (gitignored). Independent of the Package's own code.

use Cable8mm\PortonePhp\Webhook\WebhookVerifier;
use Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';

Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    echo "ok\n";

    return true;
}

$body = (string) file_get_contents('php://input');
$headers = array_change_key_case(getallheaders() ?: [], CASE_LOWER);
$record = [
    'receivedAt' => gmdate('Y-m-d\TH:i:s\Z'),
    'path' => $_SERVER['REQUEST_URI'] ?? '',
    'webhookId' => $headers['webhook-id'] ?? null,
    'contentType' => $headers['content-type'] ?? null,
    'body' => json_decode($body, true) ?? $body,
];

try {
    $secret = (string) ($_ENV['PORTONE_WEBHOOK_SECRET'] ?? getenv('PORTONE_WEBHOOK_SECRET'));
    $webhook = (new WebhookVerifier($secret))->verify(
        $body,
        $headers['webhook-id'] ?? null,
        $headers['webhook-signature'] ?? null,
        $headers['webhook-timestamp'] ?? null,
    );
    $record['verified'] = true;
    $record['resultClass'] = $webhook::class;
} catch (Throwable $exception) {
    $record['verified'] = false;
    $record['error'] = $exception::class.': '.$exception->getMessage();
}

file_put_contents(__DIR__.'/captures.local.jsonl', json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL, FILE_APPEND | LOCK_EX);
echo "ok\n";

return true;
