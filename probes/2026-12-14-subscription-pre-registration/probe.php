<?php

declare(strict_types=1);

// T-059: observe PortOne subscription pre-registration and the browser
// subscription registration SDK (PRODUCT_SPEC.md "PortOne V2 subscriptions
// open items" U10) on the live test store. Independent of the Package's own
// code: only cable8mm/portone-php is used on the server.
//
// Prerequisites: router.php served on 127.0.0.1:8001 and `composer tunnel`
// running, so the PortOne console webhook URL reaches the router.
//
// Usage:
//   php probes/2026-12-14-subscription-pre-registration/probe.php pre      # product + preRegisterSubscription
//   (a human opens http://127.0.0.1:8001/ and registers the test card)
//   php probes/2026-12-14-subscription-pre-registration/probe.php after    # read the results
//   php probes/2026-12-14-subscription-pre-registration/probe.php cleanup  # cancel and archive
//
// Writes observation.json (sanitized, committed); state.local.json,
// captures.local.jsonl, and results.local.jsonl stay local (gitignored).

use Cable8mm\PortonePhp\Client\BillingKeyClient;
use Cable8mm\PortonePhp\Client\PaymentClient;
use Cable8mm\PortonePhp\Client\SubscriptionClient;
use Cable8mm\PortonePhp\Client\SubscriptionCustomerClient;
use Cable8mm\PortonePhp\Client\SubscriptionProductClient;
use Cable8mm\PortonePhp\Exception\PortOneException;
use Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';

Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();

const CAPTURES = __DIR__.'/captures.local.jsonl';
const RESULTS = __DIR__.'/results.local.jsonl';
const STATE = __DIR__.'/state.local.json';
const OBSERVATION = __DIR__.'/observation.json';

/** Replace every secret, billing key, card number, BIN, approval number, and raw PG response at any depth. */
function sanitize(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    foreach ($value as $key => $item) {
        $value[$key] = (in_array($key, ['registrationSecret', 'billingKey', 'billingKeys', 'bin', 'approvalNumber', 'pgResponse'], true) || ($key === 'number' && is_string($item))) ? '[REDACTED]' : sanitize($item);
    }

    return $value;
}

/** @return list<array<string,mixed>> */
function readJsonl(string $file): array
{
    if (! is_file($file)) {
        return [];
    }

    return array_values(array_map(fn (string $line) => json_decode($line, true), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []));
}

function utcNow(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

$phase = $argv[1] ?? 'pre';
$state = is_file(STATE) ? json_decode((string) file_get_contents(STATE), true) : [];
$state['steps'] ??= [];
$state['derived'] ??= [];
$saveState = static function () use (&$state): void {
    file_put_contents(STATE, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
};

$step = static function (string $scenario, string $name, callable $call) use (&$state, $saveState): ?array {
    $startedAt = utcNow();
    try {
        $result = $call();
        $data = is_object($result) && property_exists($result, 'data') ? $result->data : $result;
        $state['steps'][] = ['scenario' => $scenario, 'step' => $name, 'at' => $startedAt, 'status' => 'success', 'response' => sanitize($data)];
        echo "[ok] {$scenario} {$name}".PHP_EOL;
        $saveState();

        return is_array($data) ? $data : [];
    } catch (Throwable $exception) {
        $state['steps'][] = [
            'scenario' => $scenario, 'step' => $name, 'at' => $startedAt, 'status' => 'failure',
            'exception' => $exception::class,
            'httpStatus' => $exception instanceof PortOneException ? $exception->status : null,
            'errorType' => $exception instanceof PortOneException ? $exception->errorType : null,
            'message' => $exception->getMessage(),
            'responseBody' => $exception instanceof PortOneException ? sanitize(json_decode((string) $exception->responseBody, true) ?? $exception->responseBody) : null,
        ];
        echo "[fail] {$scenario} {$name}: ".$exception::class.' '.$exception->getMessage().PHP_EOL;
        $saveState();

        return null;
    }
};

$apiSecret = (string) ($_ENV['PORTONE_API_SECRET'] ?? '');
$payments = new PaymentClient($apiSecret);
$billingKeys = new BillingKeyClient($apiSecret);
$customers = new SubscriptionCustomerClient($apiSecret);
$products = new SubscriptionProductClient($apiSecret);
$subscriptions = new SubscriptionClient($apiSecret);

if ($phase === 'pre') {
    $suffix = bin2hex(random_bytes(4));
    $state = ['steps' => [], 'derived' => [], 'runStartedAt' => utcNow()];
    $ids = ['product' => "t059-product-{$suffix}", 'c1' => "t059-c1-{$suffix}", 's1' => "t059-s1-{$suffix}"];
    $state['ids'] = $ids;
    $saveState();
    $step('setup', 'createSubscriptionProduct MONTH 1000', fn () => $products->createSubscriptionProduct(id: $ids['product'], name: 'T-059 product', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 1000, currency: 'KRW'));
    $pre = $step('U10', 'preRegisterSubscription S1 (new customer C1)', fn () => $subscriptions->preRegisterSubscription(
        id: $ids['s1'], customer: ['id' => $ids['c1'], 'name' => 'T-059 probe C1', 'email' => 'probe@example.com'],
        items: [['productId' => $ids['product'], 'quantity' => 1]], sendInvoiceEmail: false,
    ));
    // $step returns the raw response; only the stored copy is sanitized. The secret stays in state.local.json for the page.
    $state['registrationSecret'] = $pre['registrationSecret'] ?? null;
    $state['derived']['registrationSecret present'] = is_string($state['registrationSecret']) && $state['registrationSecret'] !== '';
    $state['derived']['registrationSecret length'] = is_string($state['registrationSecret']) ? strlen($state['registrationSecret']) : null;
    $saveState();
    sleep(5);
    $step('U10', 'getSubscription S1 before registration', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
    $step('U10', 'getSubscriptionCustomer C1 before registration', fn () => $customers->getSubscriptionCustomer(customerId: $ids['c1']));
    $step('U10', 'getSubscriptionInvoices S1 before registration', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s1']));
    $step('U10', 'previewSubscriptionInvoice S1 before registration', fn () => $subscriptions->previewSubscriptionInvoice(subscriptionId: $ids['s1']));
    $step('U10', 'updateSubscription S1 nextBillingDate before registration', fn () => $subscriptions->updateSubscription(subscriptionId: $ids['s1'], nextBillingDate: (new DateTimeImmutable('+3 days', new DateTimeZone('Asia/Seoul')))->format('Y-m-d')));
    echo 'Open http://127.0.0.1:8001/ and register the test card.'.PHP_EOL;
}

if ($phase === 'after') {
    $ids = $state['ids'];
    $results = readJsonl(RESULTS);
    $promise = null;
    foreach ($results as $result) {
        if (($result['source'] ?? null) === 'promise') {
            $promise = $result['body']['response'] ?? null;
        }
    }
    $sub = $step('U10', 'getSubscription S1 after registration', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
    $customer = $step('U10', 'getSubscriptionCustomer C1 after registration', fn () => $customers->getSubscriptionCustomer(customerId: $ids['c1']));
    $invoices = $step('U10', 'getSubscriptionInvoices S1 after registration', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s1']));
    $paymentId = $invoices['items'][0]['payment']['paymentId'] ?? ($promise['paymentId'] ?? null);
    if (is_string($paymentId)) {
        $payment = $step('U10', 'getPayment first invoice payment', fn () => $payments->getPayment(paymentId: $paymentId));
        $state['derived']['promise paymentId equals invoice paymentId'] = isset($promise['paymentId']) ? $promise['paymentId'] === ($invoices['items'][0]['payment']['paymentId'] ?? null) : null;
        $state['derived']['getPayment billingKey equals customer billingKey'] = ($payment['billingKey'] ?? null) !== null && ($payment['billingKey'] ?? null) === ($customer['customer']['billingKey'] ?? null);
    }
    $key = $customer['customer']['billingKey'] ?? null;
    if (is_string($key)) {
        $step('U10', 'getBillingKeyInfo customer billing key', fn () => $billingKeys->getBillingKeyInfo(billingKey: $key));
    }
    $state['afterAt'] = utcNow();
}

if ($phase === 'cleanup') {
    $ids = $state['ids'];
    $current = $step('cleanup', 'getSubscription S1', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
    if (in_array($current['subscription']['status'] ?? null, ['ACTIVE', 'PAUSED', 'INCOMPLETE'], true)) {
        $step('cleanup', 'cancelSubscription S1', fn () => $subscriptions->cancelSubscription(subscriptionId: $ids['s1']));
    }
    sleep(10);
    $step('cleanup', 'archiveSubscriptionProduct', fn () => $products->archiveSubscriptionProduct(productId: $ids['product']));
    $state['cleanupAt'] = utcNow();
}

$saveState();

$since = $state['runStartedAt'] ?? '';
file_put_contents(OBSERVATION, json_encode(sanitize([
    'task' => 'T-059',
    'ids' => $state['ids'] ?? [],
    'runStartedAt' => $since,
    'afterAt' => $state['afterAt'] ?? null,
    'cleanupAt' => $state['cleanupAt'] ?? null,
    'derived' => $state['derived'],
    'steps' => $state['steps'],
    'browserResults' => array_values(array_filter(readJsonl(RESULTS), fn (array $r) => ($r['receivedAt'] ?? '') >= $since)),
    'webhooks' => array_map(fn (array $c) => ['receivedAt' => $c['receivedAt'], 'verified' => $c['verified'] ?? null, 'webhookId' => $c['webhookId'] ?? null, 'body' => $c['body']], array_values(array_filter(readJsonl(CAPTURES), fn (array $c) => ($c['receivedAt'] ?? '') >= $since))),
]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
echo 'observation.json written'.PHP_EOL;
