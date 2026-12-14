<?php

declare(strict_types=1);

// T-059 router for:
//   php -S 127.0.0.1:8001 probes/2026-12-14-subscription-pre-registration/router.php
// The cloudflared tunnel (composer tunnel) forwards the PortOne console webhook URL here.
//   POST /webhook   verified with the real webhook secret, appended to captures.local.jsonl
//   GET  /          the registration page (registrationSecret in the body, never in a URL)
//   POST /result    the SDK promise result posted by the page, appended to results.local.jsonl
//   GET  /redirect  the redirect query, appended to results.local.jsonl
// Independent of the Package's own code. *.local.* files are gitignored.

use Cable8mm\PortonePhp\Webhook\WebhookVerifier;
use Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';

Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$append = static function (string $file, array $record): void {
    file_put_contents(__DIR__.'/'.$file, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL, FILE_APPEND | LOCK_EX);
};

if ($method === 'POST' && $path === '/webhook') {
    $body = (string) file_get_contents('php://input');
    $headers = array_change_key_case(getallheaders() ?: [], CASE_LOWER);
    $record = ['receivedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'webhookId' => $headers['webhook-id'] ?? null, 'body' => json_decode($body, true) ?? $body];
    try {
        $secret = (string) ($_ENV['PORTONE_WEBHOOK_SECRET'] ?? getenv('PORTONE_WEBHOOK_SECRET'));
        $webhook = (new WebhookVerifier($secret))->verify($body, $headers['webhook-id'] ?? null, $headers['webhook-signature'] ?? null, $headers['webhook-timestamp'] ?? null);
        $record['verified'] = true;
        $record['resultClass'] = $webhook::class;
    } catch (Throwable $exception) {
        $record['verified'] = false;
        $record['error'] = $exception::class.': '.$exception->getMessage();
    }
    $append('captures.local.jsonl', $record);
    echo "ok\n";

    return true;
}

if ($method === 'POST' && $path === '/result') {
    $append('results.local.jsonl', ['receivedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'source' => 'promise', 'body' => json_decode((string) file_get_contents('php://input'), true)]);
    echo "ok\n";

    return true;
}

if ($path === '/redirect') {
    $append('results.local.jsonl', ['receivedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'source' => 'redirect', 'query' => $_GET]);
    echo '<!doctype html><meta charset="utf-8"><p>Redirect recorded. You can close this page.</p>';

    return true;
}

if ($path === '/') {
    $state = is_file(__DIR__.'/state.local.json') ? json_decode((string) file_get_contents(__DIR__.'/state.local.json'), true) : [];
    $config = [
        'storeId' => (string) ($_ENV['PORTONE_STORE_ID'] ?? ''),
        'channelKey' => (string) ($_ENV['PORTONE_E2E_CHANNEL_KEY'] ?? ''),
        'subscriptionId' => (string) ($state['ids']['s1'] ?? ''),
        'registrationSecret' => (string) ($state['registrationSecret'] ?? ''),
        'redirectUrl' => 'http://127.0.0.1:8001/redirect',
    ];
    $json = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    echo <<<HTML
<!doctype html>
<html lang="ko">
<meta charset="utf-8">
<title>T-059 subscription registration probe</title>
<script src="https://cdn.portone.io/v2/browser-sdk.js"></script>
<body style="font-family: sans-serif; max-width: 40rem; margin: 2rem auto">
<h1>T-059 구독 등록</h1>
<p>구독: <code id="sub"></code></p>
<button id="register" style="font-size: 1.2rem; padding: .6rem 1.2rem">결제수단 등록</button>
<pre id="out"></pre>
<script>
const config = {$json};
document.getElementById('sub').textContent = config.subscriptionId;
const out = document.getElementById('out');
const post = (body) => fetch('/result', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
document.getElementById('register').addEventListener('click', async () => {
  const request = {
    storeId: config.storeId,
    channelKey: config.channelKey,
    subscriptionId: config.subscriptionId,
    registrationSecret: config.registrationSecret,
    billingKeyMethod: 'CARD',
    issueName: 'T-059 probe',
    issueId: 't059-issue-' + Date.now(),
    redirectUrl: config.redirectUrl,
  };
  out.textContent = 'opening...';
  try {
    const response = await PortOne.requestSubscriptionRegistration(request);
    const safe = response ? { ...response, billingKey: response.billingKey ? '[REDACTED]' : response.billingKey } : response;
    await post({ sdkVersion: PortOne.version ?? null, response: safe });
    out.textContent = JSON.stringify(safe, null, 2);
  } catch (error) {
    await post({ thrown: { name: error?.name, message: error?.message, code: error?.code } });
    out.textContent = 'error: ' + (error?.message ?? error);
  }
});
</script>
</body>
</html>
HTML;

    return true;
}

http_response_code(404);
echo "not found\n";

return true;
