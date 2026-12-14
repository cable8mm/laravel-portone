<?php

declare(strict_types=1);

// T-058: observe PortOne subscription changes, quantities, and discounts
// (PRODUCT_SPEC.md "PortOne V2 subscriptions open items" U6, U8, U9, U11)
// on the live test store. Independent of the Package's own code: only
// cable8mm/portone-php is used.
//
// Prerequisites: receiver.php served on 127.0.0.1:8001 and `composer tunnel`
// running, so the PortOne console webhook URL reaches the receiver.
//
// Usage:
//   php probes/2026-12-11-subscription-changes/probe.php run     # same-day scenarios
//   php probes/2026-12-11-subscription-changes/probe.php remove  # removal without appliesTo (U9)
//   php probes/2026-12-11-subscription-changes/probe.php u11     # U11 again after check cancelled S3 early
//   php probes/2026-12-11-subscription-changes/probe.php u11check  # after the moved billing time of S5
//   php probes/2026-12-11-subscription-changes/probe.php u11b      # U11 a third time on S6
//   php probes/2026-12-11-subscription-changes/probe.php u11watch  # read-only poll of S6 from its due time
//   php probes/2026-12-11-subscription-changes/probe.php u11cleanup
//   php probes/2026-12-11-subscription-changes/probe.php check   # after the moved nextBillingDate of U11
//
// Writes observation.json (sanitized, committed); state.local.json and
// captures.local.jsonl stay local (gitignored).

use Cable8mm\PortonePhp\Client\BillingKeyClient;
use Cable8mm\PortonePhp\Client\PaymentClient;
use Cable8mm\PortonePhp\Client\SubscriptionClient;
use Cable8mm\PortonePhp\Client\SubscriptionCustomerClient;
use Cable8mm\PortonePhp\Client\SubscriptionDiscountClient;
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
function waitFor(string $type, string $key, ?string $value, string $since, int $timeout = 60): ?array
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

$derive = static function (string $name, mixed $value) use (&$state, $saveState): void {
    $state['derived'][$name] = $value;
    echo "  [derived] {$name} = ".json_encode($value).PHP_EOL;
    $saveState();
};

$apiSecret = probeEnv('PORTONE_API_SECRET');
$billingKeys = new BillingKeyClient($apiSecret);
$payments = new PaymentClient($apiSecret);
$customers = new SubscriptionCustomerClient($apiSecret);
$products = new SubscriptionProductClient($apiSecret);
$discounts = new SubscriptionDiscountClient($apiSecret);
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

/** Charge the next cycle now and record the invoice and its payment. */
$charge = static function (string $scenario, string $subscriptionId, string $label) use ($step, $subscriptions, $payments): ?array {
    $since = utcNow();
    $charged = $step($scenario, "chargeTestSubscription {$label}", fn () => $subscriptions->chargeTestSubscription(subscriptionId: $subscriptionId));
    waitFor('Invoice.Paid', 'subscriptionId', $subscriptionId, $since);
    $paymentId = $charged['invoice']['payment']['paymentId'] ?? null;
    if (is_string($paymentId)) {
        $step($scenario, "getPayment {$label}", fn () => $payments->getPayment(paymentId: $paymentId));
    }
    $step($scenario, "getSubscriptionDiscountUsages after {$label}", fn () => $subscriptions->getSubscriptionDiscountUsages(subscriptionId: $subscriptionId));

    return $charged;
};

$sub = static fn (string $id, array $items, array $discountList = []) => static fn () => $subscriptions->createSubscription(
    id: $id, customerId: $GLOBALS['ids']['c1'], items: $items, discounts: $discountList === [] ? null : $discountList, sendInvoiceEmail: false,
);

if ($phase === 'run') {
    $suffix = bin2hex(random_bytes(4));
    $state['suffix'] = $suffix;
    $state['runStartedAt'] = utcNow();
    $ids = [
        'c1' => "t058-c1-{$suffix}", 'c2' => "t058-c2-{$suffix}",
        'p1' => "t058-p1-{$suffix}", 'p2' => "t058-p2-{$suffix}", 'p3' => "t058-p3-{$suffix}",
        'dPercent' => "t058-d-percent-{$suffix}", 'dAmount' => "t058-d-amount-{$suffix}", 'dPercent2' => "t058-d-percent2-{$suffix}",
        'dArchived' => "t058-d-archived-{$suffix}", 'dPast' => "t058-d-past-{$suffix}", 'dToday' => "t058-d-today-{$suffix}",
        's1' => "t058-s1-{$suffix}", 's2' => "t058-s2-{$suffix}", 's3' => "t058-s3-{$suffix}", 's4' => "t058-s4-{$suffix}",
    ];
    $GLOBALS['ids'] = $ids;
    $state['ids'] = $ids;
    $saveState();
    $kst = new DateTimeZone('Asia/Seoul');
    $today = (new DateTimeImmutable('now', $kst))->format('Y-m-d');
    $yesterday = (new DateTimeImmutable('yesterday', $kst))->format('Y-m-d');
    $tomorrow = (new DateTimeImmutable('tomorrow', $kst))->format('Y-m-d');

    // Setup
    $k1 = $issueKey('setup', 'K1') ?? throw new RuntimeException('No billing key; stopping.');
    $step('setup', 'createSubscriptionCustomer C1', fn () => $customers->createSubscriptionCustomer(id: $ids['c1'], name: 'T-058 probe C1', billingKey: $k1));
    $step('setup', 'createSubscriptionProduct P1 MONTH 1000', fn () => $products->createSubscriptionProduct(id: $ids['p1'], name: 'T-058 P1', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 1000, currency: 'KRW'));
    $step('setup', 'createSubscriptionProduct P2 MONTH 2500', fn () => $products->createSubscriptionProduct(id: $ids['p2'], name: 'T-058 P2', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 2500, currency: 'KRW'));
    $step('setup', 'createSubscriptionProduct P3 YEAR 1000', fn () => $products->createSubscriptionProduct(id: $ids['p3'], name: 'T-058 P3', pricingType: 'RECURRING', interval: ['unit' => 'YEAR', 'count' => 1], amount: 1000, currency: 'KRW'));
    $step('setup', 'createSubscriptionDiscount PERCENT 10', fn () => $discounts->createSubscriptionDiscount(id: $ids['dPercent'], name: 'T-058 10%', type: 'PERCENT', value: 10));
    $step('setup', 'createSubscriptionDiscount AMOUNT 300', fn () => $discounts->createSubscriptionDiscount(id: $ids['dAmount'], name: 'T-058 300 KRW', type: 'AMOUNT', value: 300, currency: 'KRW'));
    $step('setup', 'createSubscriptionDiscount PERCENT 20', fn () => $discounts->createSubscriptionDiscount(id: $ids['dPercent2'], name: 'T-058 20%', type: 'PERCENT', value: 20));
    $step('setup', 'createSubscriptionDiscount archived', fn () => $discounts->createSubscriptionDiscount(id: $ids['dArchived'], name: 'T-058 archived', type: 'PERCENT', value: 5));
    $step('setup', 'archiveSubscriptionDiscount archived', fn () => $discounts->archiveSubscriptionDiscount(discountId: $ids['dArchived']));
    $step('U9', "createSubscriptionDiscount redeemBy yesterday {$yesterday}", fn () => $discounts->createSubscriptionDiscount(id: $ids['dPast'], name: 'T-058 past', type: 'PERCENT', value: 5, redeemBy: $yesterday));
    $step('U9', "createSubscriptionDiscount redeemBy today {$today}", fn () => $discounts->createSubscriptionDiscount(id: $ids['dToday'], name: 'T-058 today', type: 'PERCENT', value: 5, redeemBy: $today));

    // U8: quantity 2, two products, PERCENT ONCE on the subscription, AMOUNT CYCLES 2 on P2.
    $since = utcNow();
    $created = $step('U8', 'createSubscription S1 (P1 x2, P2 x1, 10% ONCE, 300 KRW on P2 CYCLES 2)', $sub($ids['s1'],
        [['productId' => $ids['p1'], 'quantity' => 2], ['productId' => $ids['p2'], 'quantity' => 1]],
        [['discountId' => $ids['dPercent'], 'appliesTo' => ['type' => 'SUBSCRIPTION'], 'duration' => ['type' => 'ONCE']],
            ['discountId' => $ids['dAmount'], 'appliesTo' => ['type' => 'PRODUCTS', 'productIds' => [$ids['p2']]], 'duration' => ['type' => 'CYCLES', 'count' => 2]]],
    ));
    $paid = waitFor('Invoice.Paid', 'subscriptionId', $ids['s1'], $since);
    $firstInvoiceId = $paid['data']['invoiceId'] ?? null;
    if (is_string($firstInvoiceId)) {
        $first = $step('U8', 'getSubscriptionInvoice S1 first', fn () => $invoices->getSubscriptionInvoice(invoiceId: $firstInvoiceId));
        $paymentId = $first['invoice']['payment']['paymentId'] ?? null;
        if (is_string($paymentId)) {
            $step('U8', 'getPayment S1 first', fn () => $payments->getPayment(paymentId: $paymentId));
        }
    }
    $step('U8', 'getSubscription S1', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));
    $step('U8', 'getSubscriptionDiscountUsages S1 after first', fn () => $subscriptions->getSubscriptionDiscountUsages(subscriptionId: $ids['s1']));
    $step('U8', 'previewSubscriptionInvoice S1 before second', fn () => $subscriptions->previewSubscriptionInvoice(subscriptionId: $ids['s1']));
    foreach (['second', 'third', 'fourth'] as $label) {
        $charge('U8', $ids['s1'], "S1 {$label}");
    }
    $step('U8', 'getSubscription S1 after fourth', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s1']));

    // U9: discount refusals and mixed intervals.
    $step('U9', 'createSubscription S2 (P1, P2)', $sub($ids['s2'], [['productId' => $ids['p1'], 'quantity' => 1], ['productId' => $ids['p2'], 'quantity' => 1]]));
    sleep(3);
    $step('U9', 'addSubscriptionDiscount archived', fn () => $subscriptions->addSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids['dArchived'], appliesTo: ['type' => 'SUBSCRIPTION'], duration: ['type' => 'FOREVER']));
    foreach (['dPast' => 'redeemBy yesterday', 'dToday' => 'redeemBy today'] as $key => $label) {
        $step('U9', "addSubscriptionDiscount {$label}", fn () => $subscriptions->addSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids[$key], appliesTo: ['type' => 'SUBSCRIPTION'], duration: ['type' => 'ONCE']));
    }
    $since = utcNow();
    $step('U9', 'addSubscriptionDiscount 10% SUBSCRIPTION FOREVER', fn () => $subscriptions->addSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids['dPercent'], appliesTo: ['type' => 'SUBSCRIPTION'], duration: ['type' => 'FOREVER']));
    waitFor('Subscription.DiscountAdded', 'subscriptionId', $ids['s2'], $since, 20);
    $step('U9', 'addSubscriptionDiscount 20% second SUBSCRIPTION', fn () => $subscriptions->addSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids['dPercent2'], appliesTo: ['type' => 'SUBSCRIPTION'], duration: ['type' => 'FOREVER']));
    $step('U9', 'addSubscriptionDiscount 300 KRW PRODUCTS [P1]', fn () => $subscriptions->addSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids['dAmount'], appliesTo: ['type' => 'PRODUCTS', 'productIds' => [$ids['p1']]], duration: ['type' => 'FOREVER']));
    $step('U9', 'addSubscriptionDiscount 20% PRODUCTS [P1, P2] overlapping', fn () => $subscriptions->addSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids['dPercent2'], appliesTo: ['type' => 'PRODUCTS', 'productIds' => [$ids['p1'], $ids['p2']]], duration: ['type' => 'FOREVER']));
    $step('U9', 'addSubscriptionDiscount 20% PRODUCTS [P2] not overlapping', fn () => $subscriptions->addSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids['dPercent2'], appliesTo: ['type' => 'PRODUCTS', 'productIds' => [$ids['p2']]], duration: ['type' => 'FOREVER']));
    $step('U9', 'addSubscriptionDiscount 10% again SUBSCRIPTION', fn () => $subscriptions->addSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids['dPercent'], appliesTo: ['type' => 'SUBSCRIPTION'], duration: ['type' => 'ONCE']));
    $step('U9', 'getSubscription S2 after discounts', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s2']));
    $step('U9', 'previewSubscriptionInvoice S2', fn () => $subscriptions->previewSubscriptionInvoice(subscriptionId: $ids['s2']));
    $since = utcNow();
    $step('U9', 'removeSubscriptionDiscount 300 KRW PRODUCTS [P1]', fn () => $subscriptions->removeSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids['dAmount'], appliesTo: ['type' => 'PRODUCTS', 'productIds' => [$ids['p1']]]));
    waitFor('Subscription.DiscountRemoved', 'subscriptionId', $ids['s2'], $since, 20);
    $step('U9', 'updateSubscription S2 items P1 MONTH + P3 YEAR', fn () => $subscriptions->updateSubscription(subscriptionId: $ids['s2'], items: [['productId' => $ids['p1'], 'quantity' => 1], ['productId' => $ids['p3'], 'quantity' => 1]]));
    $step('U9', 'createSubscription S2b P1 MONTH + P3 YEAR', $sub($ids['s2'].'b', [['productId' => $ids['p1'], 'quantity' => 1], ['productId' => $ids['p3'], 'quantity' => 1]]));
    $step('U9', 'archiveSubscriptionProduct P3', fn () => $products->archiveSubscriptionProduct(productId: $ids['p3']));
    $step('U9', 'updateSubscription S2 items with archived P3 only', fn () => $subscriptions->updateSubscription(subscriptionId: $ids['s2'], items: [['productId' => $ids['p3'], 'quantity' => 1]]));
    $step('U9', 'getSubscription S2 final', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s2']));

    // U11: move nextBillingDate.
    $since = utcNow();
    $step('U11', 'createSubscription S3 (P1)', $sub($ids['s3'], [['productId' => $ids['p1'], 'quantity' => 1]]));
    waitFor('Invoice.Paid', 'subscriptionId', $ids['s3'], $since);
    $step('U11', "updateSubscription S3 nextBillingDate today {$today}", fn () => $subscriptions->updateSubscription(subscriptionId: $ids['s3'], nextBillingDate: $today));
    $since = utcNow();
    $step('U11', "updateSubscription S3 nextBillingDate tomorrow {$tomorrow}", fn () => $subscriptions->updateSubscription(subscriptionId: $ids['s3'], nextBillingDate: $tomorrow));
    waitFor('Subscription.Updated', 'subscriptionId', $ids['s3'], $since, 20);
    $step('U11', 'getSubscription S3 after move', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s3']));
    $step('U11', 'previewSubscriptionInvoice S3 after move', fn () => $subscriptions->previewSubscriptionInvoice(subscriptionId: $ids['s3']));
    $state['u11PendingUntil'] = $tomorrow;

    // U6: replace the billing key of an existing subscription customer.
    $k2 = $issueKey('U6', 'K2');
    $k3 = $issueKey('U6', 'K3');
    if ($k2 !== null && $k3 !== null) {
        $step('U6', 'createSubscriptionCustomer C2 with K2', fn () => $customers->createSubscriptionCustomer(id: $ids['c2'], name: 'T-058 probe C2', billingKey: $k2));
        $since = utcNow();
        $step('U6', 'createSubscription S4 for C2', fn () => $subscriptions->createSubscription(id: $ids['s4'], customerId: $ids['c2'], items: [['productId' => $ids['p1'], 'quantity' => 1]], sendInvoiceEmail: false));
        waitFor('Invoice.Paid', 'subscriptionId', $ids['s4'], $since);
        $since = utcNow();
        $replaced = $step('U6', 'createSubscriptionCustomer C2 again with K3', fn () => $customers->createSubscriptionCustomer(id: $ids['c2'], name: 'T-058 probe C2', billingKey: $k3));
        sleep(10);
        $derive('U6 response customer.billingKey is K3', ($replaced['customer']['billingKey'] ?? null) === $k3);
        $customer = $step('U6', 'getSubscriptionCustomer C2 after replacement', fn () => $customers->getSubscriptionCustomer(customerId: $ids['c2']));
        $derive('U6 customer.billingKey is K3', ($customer['customer']['billingKey'] ?? null) === $k3);
        $derive('U6 customer.billingKey is K2', ($customer['customer']['billingKey'] ?? null) === $k2);
        $step('U6', 'getBillingKeyInfo K2 (previous)', fn () => $billingKeys->getBillingKeyInfo(billingKey: $k2));
        $step('U6', 'getBillingKeyInfo K3 (new)', fn () => $billingKeys->getBillingKeyInfo(billingKey: $k3));
        $charged = $step('U6', 'chargeTestSubscription S4 after replacement', fn () => $subscriptions->chargeTestSubscription(subscriptionId: $ids['s4']));
        $derive('U6 charged invoice payment.billingKey is K3', ($charged['invoice']['payment']['billingKey'] ?? null) === $k3);
        $paymentId = $charged['invoice']['payment']['paymentId'] ?? null;
        if (is_string($paymentId)) {
            $payment = $step('U6', 'getPayment S4 after replacement', fn () => $payments->getPayment(paymentId: $paymentId));
            $derive('U6 getPayment billingKey is K3', ($payment['billingKey'] ?? null) === $k3);
        }
        $step('U6', 'getSubscription S4 after replacement', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s4']));
    }
    $state['runFinishedAt'] = utcNow();
    sleep(20);
}

if ($phase === 'remove') {
    // U9: removeSubscriptionDiscount without appliesTo when one discount is attached twice.
    $ids = $state['ids'];
    $since = utcNow();
    $step('U9', 'removeSubscriptionDiscount 20% without appliesTo', fn () => $subscriptions->removeSubscriptionDiscount(subscriptionId: $ids['s2'], discountId: $ids['dPercent2']));
    sleep(10);
    $step('U9', 'getSubscription S2 after removal without appliesTo', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s2']));
}

if ($phase === 'u11') {
    // U11 again: the first S3 was cancelled by `check` before its moved billing time.
    $ids = $state['ids'];
    $ids['p4'] = $ids['p1'].'-u11';
    $ids['s5'] = $ids['s3'].'-u11';
    $state['ids'] = $ids;
    $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Seoul')))->format('Y-m-d');
    $step('U11', 'createSubscriptionProduct P4 MONTH 1000', fn () => $products->createSubscriptionProduct(id: $ids['p4'], name: 'T-058 P4', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 1000, currency: 'KRW'));
    $since = utcNow();
    $step('U11', 'createSubscription S5 (P4)', fn () => $subscriptions->createSubscription(id: $ids['s5'], customerId: $ids['c1'], items: [['productId' => $ids['p4'], 'quantity' => 1]], sendInvoiceEmail: false));
    waitFor('Invoice.Paid', 'subscriptionId', $ids['s5'], $since);
    $since = utcNow();
    $step('U11', "updateSubscription S5 nextBillingDate tomorrow {$tomorrow}", fn () => $subscriptions->updateSubscription(subscriptionId: $ids['s5'], nextBillingDate: $tomorrow));
    waitFor('Subscription.Updated', 'subscriptionId', $ids['s5'], $since, 20);
    $step('U11', 'getSubscription S5 after move', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s5']));
}

if ($phase === 'u11b') {
    // U11 a third time: `u11check` found S5 not billed 2 minutes after its moved time and cancelled it.
    $ids = $state['ids'];
    $ids['p6'] = $ids['p1'].'-u11b';
    $ids['s6'] = $ids['s3'].'-u11b';
    $state['ids'] = $ids;
    $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Seoul')))->format('Y-m-d');
    $step('U11', 'createSubscriptionProduct P6 MONTH 1000', fn () => $products->createSubscriptionProduct(id: $ids['p6'], name: 'T-058 P6', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 1000, currency: 'KRW'));
    $since = utcNow();
    $step('U11', 'createSubscription S6 (P6)', fn () => $subscriptions->createSubscription(id: $ids['s6'], customerId: $ids['c1'], items: [['productId' => $ids['p6'], 'quantity' => 1]], sendInvoiceEmail: false));
    waitFor('Invoice.Paid', 'subscriptionId', $ids['s6'], $since);
    $step('U11', "updateSubscription S6 nextBillingDate tomorrow {$tomorrow}", fn () => $subscriptions->updateSubscription(subscriptionId: $ids['s6'], nextBillingDate: $tomorrow));
    $moved = $step('U11', 'getSubscription S6 after move', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s6']));
    $state['s6DueAt'] = $moved['subscription']['nextBillingAt'] ?? null;
}

if ($phase === 'u11watch') {
    // Read-only: poll S6 every 5 minutes from its due time until it is billed or 24 hours pass. No cleanup.
    $ids = $state['ids'];
    $due = strtotime((string) $state['s6DueAt']);
    while (time() < $due) {
        sleep(60);
    }
    $deadline = $due + 86400;
    do {
        $current = $step('U11', 'getSubscription S6 (watch '.utcNow().')', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s6']));
        $billed = ($current['subscription']['nextBillingAt'] ?? null) !== $state['s6DueAt'];
        if (! $billed) {
            array_pop($state['steps']); // keep only the first unbilled read and the billed one
            if (! isset($state['s6FirstUnbilledAt'])) {
                $state['s6FirstUnbilledAt'] = utcNow();
            }
            $saveState();
            sleep(300);
        }
    } while (! $billed && time() < $deadline);
    $state['s6BilledSeenAt'] = $billed ? utcNow() : null;
    sleep(30);
    $step('U11', 'getSubscriptionInvoices S6 (watch)', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s6']));
}

if ($phase === 'u11cleanup') {
    $ids = $state['ids'];
    $step('cleanup', 'cancelSubscription s6', fn () => $subscriptions->cancelSubscription(subscriptionId: $ids['s6']));
    sleep(10);
    $step('cleanup', 'archiveSubscriptionProduct p6', fn () => $products->archiveSubscriptionProduct(productId: $ids['p6']));
}

if ($phase === 'u11check') {
    $ids = $state['ids'];
    $current = $step('U11', 'getSubscription S5 (u11check)', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s5']));
    $step('U11', 'getSubscriptionInvoices S5 (u11check)', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s5']));
    if (($current['subscription']['status'] ?? null) === 'ACTIVE') {
        $step('cleanup', 'cancelSubscription s5', fn () => $subscriptions->cancelSubscription(subscriptionId: $ids['s5']));
    }
    sleep(10);
    $step('cleanup', 'archiveSubscriptionProduct p4', fn () => $products->archiveSubscriptionProduct(productId: $ids['p4']));
}

if ($phase === 'check') {
    $ids = $state['ids'];
    $step('U11', 'getSubscription S3 (check)', fn () => $subscriptions->getSubscription(subscriptionId: $ids['s3']));
    $step('U11', 'getSubscriptionInvoices S3 (check)', fn () => $subscriptions->getSubscriptionInvoices(subscriptionId: $ids['s3']));
    // U9: a discount whose redeemBy has passed since it was created and attached.
    $step('U9', 'getSubscriptionDiscount redeemBy passed (check)', fn () => $discounts->getSubscriptionDiscount(discountId: $ids['dToday']));
    $step('U9', 'addSubscriptionDiscount redeemBy passed to S4 (check)', fn () => $subscriptions->addSubscriptionDiscount(subscriptionId: $ids['s4'], discountId: $ids['dToday'], appliesTo: ['type' => 'SUBSCRIPTION'], duration: ['type' => 'ONCE']));
    $step('U9', 'previewSubscriptionInvoice S2 with redeemBy passed (check)', fn () => $subscriptions->previewSubscriptionInvoice(subscriptionId: $ids['s2']));
    foreach (['s1', 's2', 's2b', 's3', 's4'] as $key) {
        $id = $ids[$key] ?? $ids['s2'].'b';
        $current = $step('cleanup', "getSubscription {$key}", fn () => $subscriptions->getSubscription(subscriptionId: $id));
        if (in_array($current['subscription']['status'] ?? null, ['ACTIVE', 'PAUSED', 'INCOMPLETE'], true)) {
            $step('cleanup', "cancelSubscription {$key}", fn () => $subscriptions->cancelSubscription(subscriptionId: $id));
        }
    }
    sleep(10);
    foreach (['p1', 'p2'] as $key) {
        $step('cleanup', "archiveSubscriptionProduct {$key}", fn () => $products->archiveSubscriptionProduct(productId: $ids[$key]));
    }
    foreach (['dPercent', 'dAmount', 'dPercent2', 'dPast', 'dToday'] as $key) {
        $step('cleanup', "archiveSubscriptionDiscount {$key}", fn () => $discounts->archiveSubscriptionDiscount(discountId: $ids[$key]));
    }
    $state['checkFinishedAt'] = utcNow();
}

$saveState();

// Sanitized observation: every step, the derived key comparisons, and every webhook received since the run started.
$webhooks = array_values(array_filter(captures(), fn (array $c) => ($c['receivedAt'] ?? '') >= ($state['runStartedAt'] ?? '')));
file_put_contents(OBSERVATION, json_encode(sanitize([
    'task' => 'T-058',
    'ids' => $state['ids'] ?? [],
    'runStartedAt' => $state['runStartedAt'] ?? null,
    'runFinishedAt' => $state['runFinishedAt'] ?? null,
    'checkFinishedAt' => $state['checkFinishedAt'] ?? null,
    'derived' => $state['derived'],
    'steps' => $state['steps'],
    'webhooks' => array_map(fn (array $c) => ['receivedAt' => $c['receivedAt'], 'verified' => $c['verified'] ?? null, 'webhookId' => $c['webhookId'] ?? null, 'body' => $c['body']], $webhooks),
]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
echo 'observation.json written'.PHP_EOL;
