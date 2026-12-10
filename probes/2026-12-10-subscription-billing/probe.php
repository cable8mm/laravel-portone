<?php

declare(strict_types=1);

// T-057: observe PortOne subscription billing, failure, retry, end, and the
// invoice webhooks (PRODUCT_SPEC.md U1 to U5, U7, U12) on the live test store.
// Independent of the Package's own code: only cable8mm/portone-php is used.
//
// Prerequisites: receiver.php served on 127.0.0.1:8001 and `composer tunnel`
// running, so the PortOne console webhook URL reaches the receiver.
//
// Usage:
//   php probes/2026-12-10-subscription-billing/probe.php run     # same-day scenarios
//   php probes/2026-12-10-subscription-billing/probe.php lists   # invoice lists again (U7)
//   php probes/2026-12-10-subscription-billing/probe.php check   # after the endDate of U4 has passed
//
// Writes observation.json (sanitized, committed); state.local.json and
// captures.local.jsonl stay local (gitignored).

use Cable8mm\PortonePhp\Client\BillingKeyClient;
use Cable8mm\PortonePhp\Client\PaymentClient;
use Cable8mm\PortonePhp\Client\SubscriptionClient;
use Cable8mm\PortonePhp\Client\SubscriptionCustomerClient;
use Cable8mm\PortonePhp\Client\SubscriptionInvoiceClient;
use Cable8mm\PortonePhp\Client\SubscriptionProductClient;
use Cable8mm\PortonePhp\Exception\PortOneException;
use Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';

Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();

const CAPTURES = __DIR__.'/captures.local.jsonl';
const STATE = __DIR__.'/state.local.json';
const OBSERVATION = __DIR__.'/observation.json';

function probeEnv(string $name, bool $required = true): ?string
{
    $value = $_ENV[$name] ?? getenv($name);
    if (! is_string($value) || $value === '') {
        if ($required) {
            throw new RuntimeException($name.' is not set.');
        }

        return null;
    }

    return $value;
}

/** Replace every billing key, card number, BIN, approval number, and raw PG response at any depth. */
function sanitize(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    foreach ($value as $key => $item) {
        $value[$key] = (in_array($key, ['billingKey', 'billingKeys', 'bin', 'approvalNumber', 'pgResponse'], true) || ($key === 'number' && is_string($item))) ? '[REDACTED]' : sanitize($item);
    }

    return $value;
}

/** @return list<array<string,mixed>> */
function captures(): array
{
    if (! is_file(CAPTURES)) {
        return [];
    }
    $lines = file(CAPTURES, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

    return array_values(array_map(fn (string $line) => json_decode($line, true), $lines));
}

/** Wait until a webhook of $type whose data[$key] equals $value arrives after $since. */
function waitFor(string $type, string $key, ?string $value, string $since, int $timeout = 90): ?array
{
    $deadline = time() + $timeout;
    do {
        foreach (captures() as $capture) {
            $body = $capture['body'] ?? [];
            if (($capture['receivedAt'] ?? '') >= $since && ($body['type'] ?? null) === $type
                && ($value === null || ($body['data'][$key] ?? null) === $value)) {
                echo "  [webhook] {$type}".PHP_EOL;

                return $body;
            }
        }
        sleep(2);
    } while (time() < $deadline);
    echo "  [webhook] {$type} not received within {$timeout}s".PHP_EOL;

    return null;
}

function utcNow(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

$phase = $argv[1] ?? 'run';
$state = is_file(STATE) ? json_decode((string) file_get_contents(STATE), true) : [];
$state['steps'] ??= [];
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

$apiSecret = probeEnv('PORTONE_API_SECRET');
$billingKeys = new BillingKeyClient($apiSecret);
$payments = new PaymentClient($apiSecret);
$customers = new SubscriptionCustomerClient($apiSecret);
$products = new SubscriptionProductClient($apiSecret);
$subscriptions = new SubscriptionClient($apiSecret);
$invoices = new SubscriptionInvoiceClient($apiSecret);

$issueKey = static function (string $scenario, string $label) use ($step, $billingKeys): ?string {
    $credential = [
        'number' => probeEnv('PORTONE_E2E_CARD_NUMBER'),
        'expiryYear' => probeEnv('PORTONE_E2E_CARD_EXPIRY_YEAR'),
        'expiryMonth' => probeEnv('PORTONE_E2E_CARD_EXPIRY_MONTH'),
    ];
    if (($birth = probeEnv('PORTONE_E2E_BIRTH_OR_BUSINESS_NUMBER', false)) !== null) {
        $credential['birthOrBusinessRegistrationNumber'] = $birth;
    }
    if (($password = probeEnv('PORTONE_E2E_PASSWORD_TWO_DIGITS', false)) !== null) {
        $credential['passwordTwoDigits'] = $password;
    }
    $issued = $step($scenario, 'issueBillingKey '.$label, fn () => $billingKeys->issueBillingKey(
        method: ['card' => ['credential' => $credential]],
        channelKey: probeEnv('PORTONE_E2E_CHANNEL_KEY'),
    ));
    // $step returns the raw response; only the stored copy is sanitized.
    $key = $issued['billingKeyInfo']['billingKey'] ?? null;

    return is_string($key) ? $key : null;
};

if ($phase === 'run') {
    $suffix = bin2hex(random_bytes(4));
    $state['suffix'] = $suffix;
    $state['runStartedAt'] = utcNow();
    $ids = [
        'product' => "t057-product-{$suffix}",
        'c1' => "t057-c1-{$suffix}", 's1' => "t057-s1-{$suffix}",
        'c2' => "t057-c2-{$suffix}", 's2' => "t057-s2-{$suffix}",
        'c3' => "t057-c3-{$suffix}", 's3' => "t057-s3-{$suffix}",
        'c4' => "t057-c4-{$suffix}", 's4' => "t057-s4-{$suffix}",
    ];
    $state['ids'] = $ids;
    $saveState();

    // Setup
    $k1 = $issueKey('setup', 'K1');
    if ($k1 === null) {
        throw new RuntimeException('No billing key; stopping.');
    }
    $step('setup', 'createSubscriptionCustomer C1', fn () => $customers->createSubscriptionCustomer(id: $ids['c1'], name: 'T-057 probe C1', billingKey: $k1));
    $step('setup', 'createSubscriptionProduct', fn () => $products->createSubscriptionProduct(id: $ids['product'], name: 'T-057 probe product', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 1000, currency: 'KRW'));

    // U1: paid first invoice
    $since = utcNow();
    $step('U1', 'createSubscription S1', fn () => $subscriptions->createSubscription(id: $ids['s1'], customerId: $ids['c1'], items: [['productId' => $ids['product'], 'quantity' => 1]], sendInvoiceEmail: false));
    $paid = waitFor('Invoice.Paid', 'subscriptionId', $ids['s1'], $since);
    sleep(10); // leave time for any Transaction webhook of the same payment
    $firstInvoiceId = $paid['data']['invoiceId'] ?? null;
    $state['firstInvoiceId'] = $firstInvoiceId;
    $step('U1', 'getSubscription S1', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
    $invoice = $firstInvoiceId ? $step('U1', 'getSubscriptionInvoice first', fn () => $invoices->getSubscriptionInvoice(invoiceId: $firstInvoiceId)) : null;
    $firstPaymentId = $invoice['invoice']['payment']['paymentId'] ?? null;
    $state['firstPaymentId'] = $firstPaymentId;
    if (is_string($firstPaymentId)) {
        $step('U1', 'getPayment first invoice payment', fn () => $payments->getPayment(paymentId: $firstPaymentId));
    }

    // U2, U7: failed invoice payment
    $since = utcNow();
    $step('U2', 'chargeTestSubscription S1 simulateFailure', fn () => $subscriptions->chargeTestSubscription(subscriptionId: $ids['s1'], simulateFailure: true));
    $failed = waitFor('Invoice.PaymentFailed', 'subscriptionId', $ids['s1'], $since);
    $f1 = $failed['data']['invoiceId'] ?? null;
    $state['f1'] = $f1;
    $step('U2', 'getSubscription S1 after failure', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
    if (is_string($f1)) {
        $step('U2', 'getSubscriptionInvoice F1', fn () => $invoices->getSubscriptionInvoice(invoiceId: $f1));
    }
    $step('U7', 'getSubscriptionInvoices S1 default page', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s1']));
    $step('U7', 'getSubscriptionInvoicesAll statuses FAILED', fn () => $invoices->getSubscriptionInvoicesAll(statuses: ['FAILED']));
    $step('U7', 'getSubscriptionCustomerInvoices C1', fn () => $customers->getSubscriptionCustomerInvoices(customerId: $ids['c1']));

    // U3: retry succeeds
    if (is_string($f1)) {
        $since = utcNow();
        $step('U3', 'retrySubscriptionInvoice F1', fn () => $invoices->retrySubscriptionInvoice(invoiceId: $f1));
        waitFor('Invoice.Paid', 'invoiceId', $f1, $since, 60);
        sleep(10);
        $retried = $step('U3', 'getSubscriptionInvoice F1 after retry', fn () => $invoices->getSubscriptionInvoice(invoiceId: $f1));
        $step('U3', 'getSubscription S1 after retry', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
        $retryPaymentId = $retried['invoice']['payment']['paymentId'] ?? null;
        if (is_string($retryPaymentId)) {
            $step('U3', 'getPayment F1 payment', fn () => $payments->getPayment(paymentId: $retryPaymentId));
        }
    }

    // U12: Invoice.Canceled and Invoice.Regenerated
    $since = utcNow();
    $step('U12', 'chargeTestSubscription S1 simulateFailure (F2)', fn () => $subscriptions->chargeTestSubscription(subscriptionId: $ids['s1'], simulateFailure: true));
    $f2 = waitFor('Invoice.PaymentFailed', 'subscriptionId', $ids['s1'], $since)['data']['invoiceId'] ?? null;
    if (is_string($f2)) {
        $since = utcNow();
        $step('U12', 'cancelSubscriptionInvoice F2', fn () => $invoices->cancelSubscriptionInvoice(invoiceId: $f2));
        waitFor('Invoice.Canceled', 'invoiceId', $f2, $since, 60);
        $step('U12', 'getSubscriptionInvoice F2 after cancel', fn () => $invoices->getSubscriptionInvoice(invoiceId: $f2));
        $since = utcNow();
        $step('U12', 'regenerateSubscriptionInvoice F2', fn () => $invoices->regenerateSubscriptionInvoice(invoiceId: $f2));
        waitFor('Invoice.Regenerated', 'subscriptionId', $ids['s1'], $since, 60);
        sleep(15);
        $step('U12', 'getSubscriptionInvoice F2 after regenerate', fn () => $invoices->getSubscriptionInvoice(invoiceId: $f2));
        $step('U12', 'getSubscriptionInvoices S1 after regenerate', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s1']));
        $step('U12', 'getSubscription S1 after regenerate', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
    }

    // U12: Invoice.PaymentRefunded
    if (is_string($firstPaymentId) && is_string($firstInvoiceId)) {
        $since = utcNow();
        $step('U12', 'cancelPayment first invoice payment', fn () => $payments->cancelPayment(paymentId: $firstPaymentId, reason: 'T-057 probe refund'));
        waitFor('Invoice.PaymentRefunded', 'invoiceId', $firstInvoiceId, $since, 60);
        sleep(10);
        $step('U12', 'getSubscriptionInvoice first after refund', fn () => $invoices->getSubscriptionInvoice(invoiceId: $firstInvoiceId));
        $step('U12', 'getSubscription S1 after refund', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
    }

    // U3: retry fails (payment method revoked)
    $since = utcNow();
    $step('U3', 'chargeTestSubscription S1 simulateFailure (F3)', fn () => $subscriptions->chargeTestSubscription(subscriptionId: $ids['s1'], simulateFailure: true));
    $f3 = waitFor('Invoice.PaymentFailed', 'subscriptionId', $ids['s1'], $since)['data']['invoiceId'] ?? null;
    $state['f3'] = $f3;
    $step('U3', 'revokeSubscriptionCustomerPaymentMethod C1', fn () => $customers->revokeSubscriptionCustomerPaymentMethod(customerId: $ids['c1'], reason: 'T-057 probe'));
    sleep(5);
    if (is_string($f3)) {
        $since = utcNow();
        $step('U3', 'retrySubscriptionInvoice F3 without payment method', fn () => $invoices->retrySubscriptionInvoice(invoiceId: $f3));
        sleep(30);
        $step('U3', 'getSubscriptionInvoice F3 after failed retry', fn () => $invoices->getSubscriptionInvoice(invoiceId: $f3));
        $step('U3', 'getSubscription S1 after failed retry', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
    }

    // U5a: subscription for a customer without a payment method
    $step('U5', 'createSubscriptionCustomer C2 without billing key', fn () => $customers->createSubscriptionCustomer(id: $ids['c2'], name: 'T-057 probe C2'));
    $since = utcNow();
    $step('U5', 'createSubscription S2 (no payment method)', fn () => $subscriptions->createSubscription(id: $ids['s2'], customerId: $ids['c2'], items: [['productId' => $ids['product'], 'quantity' => 1]], sendInvoiceEmail: false));
    sleep(30);
    $step('U5', 'getSubscription S2', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s2']));
    $step('U5', 'getSubscriptionInvoices S2', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s2']));

    // U5b: first invoice fails because the billing key was deleted at PortOne
    $k3 = $issueKey('U5', 'K3');
    if ($k3 !== null) {
        $step('U5', 'createSubscriptionCustomer C4', fn () => $customers->createSubscriptionCustomer(id: $ids['c4'], name: 'T-057 probe C4', billingKey: $k3));
        $step('U5', 'deleteBillingKey K3', fn () => $billingKeys->deleteBillingKey(billingKey: $k3, reason: 'T-057 probe'));
        sleep(5);
        $step('U5', 'getSubscriptionCustomer C4 after key deletion', fn () => $customers->getSubscriptionCustomer(customerId: $ids['c4']));
        $step('U5', 'createSubscription S4 (deleted key)', fn () => $subscriptions->createSubscription(id: $ids['s4'], customerId: $ids['c4'], items: [['productId' => $ids['product'], 'quantity' => 1]], sendInvoiceEmail: false));
        sleep(30);
        $step('U5', 'getSubscription S4', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s4']));
        $step('U5', 'getSubscriptionInvoices S4', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s4']));
    }

    // U4: end date
    $k2 = $issueKey('U4', 'K2');
    if ($k2 !== null) {
        $step('U4', 'createSubscriptionCustomer C3', fn () => $customers->createSubscriptionCustomer(id: $ids['c3'], name: 'T-057 probe C3', billingKey: $k2));
        $since = utcNow();
        $step('U4', 'createSubscription S3', fn () => $subscriptions->createSubscription(id: $ids['s3'], customerId: $ids['c3'], items: [['productId' => $ids['product'], 'quantity' => 1]], sendInvoiceEmail: false));
        waitFor('Invoice.Paid', 'subscriptionId', $ids['s3'], $since);
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Seoul')))->format('Y-m-d');
        $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Seoul')))->format('Y-m-d');
        $since = utcNow();
        $todayResult = $step('U4', "updateSubscription S3 endDate today {$today}", fn () => $subscriptions->updateSubscription(subscriptionId: $ids['s3'], endDate: $today));
        sleep(20);
        $s3 = $step('U4', 'getSubscription S3 after endDate today', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s3']));
        if (($s3['subscription']['status'] ?? null) !== 'ENDED') {
            $step('U4', "updateSubscription S3 endDate tomorrow {$tomorrow}", fn () => $subscriptions->updateSubscription(subscriptionId: $ids['s3'], endDate: $tomorrow));
            $step('U4', 'getSubscription S3 after endDate tomorrow', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s3']));
            $state['u4PendingUntil'] = $tomorrow;
        }
    }
    $state['runFinishedAt'] = utcNow();
    sleep(20);
}

if ($phase === 'lists') {
    // U7: the invoice lists again, minutes after the run.
    $ids = $state['ids'];
    $step('U7', 'getSubscriptionInvoices S1 (later)', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s1']));
    $step('U7', 'getSubscriptionInvoicesAll statuses FAILED (later)', fn () => $invoices->getSubscriptionInvoicesAll(statuses: ['FAILED']));
    $step('U7', 'getSubscriptionInvoicesAll (later)', fn () => $invoices->getSubscriptionInvoicesAll(page: ['number' => 0, 'size' => 20]));
    $step('U7', 'getSubscriptionCustomerInvoices C1 (later)', fn () => $customers->getSubscriptionCustomerInvoices(customerId: $ids['c1']));
}

if ($phase === 'check') {
    $ids = $state['ids'];
    $step('U4', 'getSubscription S3 (check)', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s3']));
    $step('U4', 'getSubscriptionInvoices S3 (check)', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s3']));
    foreach (['s1', 's2', 's4'] as $key) {
        $current = $step('cleanup', "getSubscription {$key}", fn () => $subscriptions->getSubscription(subscriptionId: $ids[$key]));
        if (in_array($current['subscription']['status'] ?? null, ['ACTIVE', 'PAUSED', 'INCOMPLETE'], true)) {
            $step('cleanup', "cancelSubscription {$key}", fn () => $subscriptions->cancelSubscription(subscriptionId: $ids[$key]));
        }
    }
    sleep(20);
    $step('cleanup', 'archiveSubscriptionProduct', fn () => $products->archiveSubscriptionProduct(productId: $ids['product']));
    $state['checkFinishedAt'] = utcNow();
}

$saveState();

// Sanitized observation: every step and every webhook received since the run started.
$webhooks = array_values(array_filter(captures(), fn (array $c) => ($c['receivedAt'] ?? '') >= ($state['runStartedAt'] ?? '')));
file_put_contents(OBSERVATION, json_encode(sanitize([
    'task' => 'T-057',
    'ids' => $state['ids'] ?? [],
    'runStartedAt' => $state['runStartedAt'] ?? null,
    'runFinishedAt' => $state['runFinishedAt'] ?? null,
    'checkFinishedAt' => $state['checkFinishedAt'] ?? null,
    'steps' => $state['steps'],
    'webhooks' => array_map(fn (array $c) => ['receivedAt' => $c['receivedAt'], 'verified' => $c['verified'] ?? null, 'webhookId' => $c['webhookId'] ?? null, 'body' => $c['body']], $webhooks),
]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
echo 'observation.json written'.PHP_EOL;
