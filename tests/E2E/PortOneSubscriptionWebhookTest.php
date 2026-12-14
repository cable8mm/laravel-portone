<?php

declare(strict_types=1);

namespace Tests\E2E;

use Cable8mm\LaravelPortone\Events\SubscriptionRenewalFailed;
use Cable8mm\LaravelPortone\Events\SubscriptionRenewed;
use Cable8mm\LaravelPortone\Models\BillingKey;
use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\PortonePhp\Client\BillingKeyClient;
use Cable8mm\PortonePhp\Client\SubscriptionClient;
use Cable8mm\PortonePhp\Client\SubscriptionProductClient;
use Illuminate\Support\Facades\Crypt;
use Throwable;
use Workbench\Database\Factories\UserFactory;

/**
 * T-062: live subscription webhooks and retry (FR-175 to FR-180, SF-18, SF-21).
 *
 * A Package subscription is started with a test-card billing key issued through the PortOne API (as in T-061). Its
 * invoices then reach the Workbench app through the cloudflared tunnel: chargeTestSubscription with simulateFailure
 * produces Invoice.PaymentFailed, which makes the record PAST_DUE; portone:retry-subscriptions then queues EL-085,
 * which retries the FAILED invoice once, and the Invoice.Paid that follows makes the record ACTIVE again with a PAID
 * Payment record for the retried invoice. Everything the test created at PortOne is removed at the end.
 */
class PortOneSubscriptionWebhookTest extends TestCase
{
    private const OBSERVATION = 'portone-subscription-webhook-observation.json';

    /** Seconds to wait for a webhook to reach the Workbench app. */
    private const WEBHOOK_TIMEOUT = 120;

    private static string $observationDirectory;

    public static function setUpBeforeClass(): void
    {
        // The Workbench app records webhook deliveries and subscription events (with the record it saw) here.
        self::$observationDirectory = sys_get_temp_dir().'/portone-subscription-webhook-'.bin2hex(random_bytes(6));
        mkdir(self::$observationDirectory);
        putenv('PORTONE_WEBHOOK_OBSERVATION_DIR='.self::$observationDirectory);
        $_ENV['PORTONE_WEBHOOK_OBSERVATION_DIR'] = $_SERVER['PORTONE_WEBHOOK_OBSERVATION_DIR'] = self::$observationDirectory;

        parent::setUpBeforeClass();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.default', 'sync');
    }

    public function test_a_failed_invoice_is_retried_once_and_its_paid_webhook_restores_the_subscription(): void
    {
        $publicUrl = self::env('PORTONE_WEBHOOK_PUBLIC_URL') ?? '';
        $channelKey = self::env('PORTONE_E2E_CHANNEL_KEY');
        $card = array_filter([
            'number' => self::env('PORTONE_E2E_CARD_NUMBER'),
            'expiryYear' => self::env('PORTONE_E2E_CARD_EXPIRY_YEAR'),
            'expiryMonth' => self::env('PORTONE_E2E_CARD_EXPIRY_MONTH'),
            'birthOrBusinessRegistrationNumber' => self::env('PORTONE_E2E_BIRTH_OR_BUSINESS_NUMBER'),
            'passwordTwoDigits' => self::env('PORTONE_E2E_PASSWORD_TWO_DIGITS'),
        ]);

        if ($publicUrl === '' || $channelKey === null || ! isset($card['number'], $card['expiryYear'], $card['expiryMonth'])) {
            self::markTestSkipped('Set PORTONE_WEBHOOK_PUBLIC_URL (the cloudflared tunnel), PORTONE_E2E_CHANNEL_KEY, and the PORTONE_E2E_CARD_* test card values in the local .env file.');
        }

        self::assertNotEmpty(config('portone.webhook_secret'), 'PORTONE_WEBHOOK_SECRET must be set in the local .env file.');

        $apiSecret = (string) config('portone.api_secret');
        $suffix = bin2hex(random_bytes(4));
        $billingKeys = new BillingKeyClient($apiSecret);
        $products = new SubscriptionProductClient($apiSecret);
        $subscriptions = new SubscriptionClient($apiSecret);
        $productId = "t062-p1-{$suffix}";
        $plainKey = null;
        $portoneSubscriptionId = null;

        try {
            $plainKey = $billingKeys->issueBillingKey(method: ['card' => ['credential' => $card]], channelKey: $channelKey)->billingKeyInfo->billingKey;
            $products->createSubscriptionProduct(id: $productId, name: 'T-062 P1', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 1000, currency: 'KRW');

            $user = UserFactory::new()->create();
            $record = BillingKey::query()->create([
                'issue_id' => "t062-issue-{$suffix}",
                'billable_type' => $user->getMorphClass(),
                'billable_id' => (string) $user->getKey(),
                'customer_id' => $user->createOrGetPortOneCustomerId(),
                'issue_name' => 'T-062 test card',
                'billing_key' => Crypt::encryptString($plainKey),
                'status' => 'ISSUED',
                'issued_at' => now(),
            ]);

            $subscription = $user->subscribe($record->issue_id, 'T-062 Pro', [$productId], sendInvoiceEmail: false);
            $portoneSubscriptionId = $subscription->portone_subscription_id;
            self::assertSame('ACTIVE', $subscription->status);

            // A failed renewal: only Invoice.PaymentFailed arrives (T-057 U2).
            $this->instruct('Waiting for Invoice.PaymentFailed to reach the Workbench app through the tunnel.');
            $subscriptions->chargeTestSubscription(subscriptionId: $portoneSubscriptionId, simulateFailure: true);
            $failed = $this->waitForSubscriptionEvent(SubscriptionRenewalFailed::class, $portoneSubscriptionId);
            self::assertSame(['PAST_DUE', 1, 1], [$failed['event']['recordStatus'], $failed['event']['failedAttempts'], $failed['event']['attempt']]);

            $pastDue = $subscription->fresh();
            self::assertNotNull($pastDue);
            $failedInvoiceId = $pastDue->failed_invoice_id;
            self::assertIsString($failedInvoiceId);
            self::assertSame('FAILED', $this->app->make(SubscriptionGateway::class)->subscriptionInvoice($failedInvoiceId)['status'] ?? null);

            // Make the retry due now instead of in a day, then let EL-084 queue EL-085 (sync queue).
            Subscription::query()->whereKey($pastDue->id)->update(['next_retry_at' => now()->subMinute()]);
            $this->instruct('Waiting for Invoice.Paid of the retried invoice.');
            $this->artisan('portone:retry-subscriptions')->assertExitCode(0);
            $renewed = $this->waitForSubscriptionEvent(SubscriptionRenewed::class, $portoneSubscriptionId);
            self::assertSame('ACTIVE', $renewed['event']['recordStatus']);

            $final = $subscription->fresh();
            self::assertNotNull($final);
            self::assertSame(['ACTIVE', null, 0, null], [$final->status, $final->failed_invoice_id, $final->failed_attempts, $final->next_retry_at]);

            $invoice = $this->app->make(SubscriptionGateway::class)->subscriptionInvoice($failedInvoiceId);
            $paymentId = $invoice['payment']['paymentId'] ?? null;
            self::assertIsString($paymentId);
            self::assertSame(['PAID', 2], [$invoice['status'] ?? null, $invoice['payment']['attemptCount'] ?? null]);
            $payment = Payment::query()->where('payment_id', $paymentId)->sole();
            self::assertSame(['PAID', 1000, true, $subscription->id], [$payment->status, $payment->amount, $payment->for_subscription, $payment->subscription_id]);
            self::assertSame(2, Payment::query()->where('subscription_id', $subscription->id)->count());

            $requests = $this->readJsonLines(self::$observationDirectory.'/requests.jsonl');
            $this->recordObservation(self::OBSERVATION, [
                'recordedAt' => gmdate(DATE_ATOM),
                'client' => 'cable8mm/portone-php through cable8mm/laravel-portone',
                'webhooks' => array_map(static fn (array $request): array => [
                    'type' => json_decode((string) ($request['body'] ?? ''), true)['type'] ?? null,
                    'status' => $request['response']['status'] ?? null,
                ], $requests),
                'subscriptionEvents' => array_map(static fn (array $event): array => [
                    'event' => class_basename((string) $event['event']),
                    'recordStatus' => $event['recordStatus'],
                    'failedAttempts' => $event['failedAttempts'],
                    'attempt' => $event['attempt'],
                    'fromWebhook' => $event['webhookId'] !== null,
                ], $this->readJsonLines(self::$observationDirectory.'/subscription-events.jsonl')),
                'retriedInvoice' => ['status' => $invoice['status'] ?? null, 'sequence' => $invoice['sequence'] ?? null, 'attemptCount' => $invoice['payment']['attemptCount'] ?? null],
                'paymentRecord' => ['status' => $payment->status, 'amount' => $payment->amount, 'forSubscription' => $payment->for_subscription],
                'finalRecord' => ['status' => $final->status, 'failedAttempts' => $final->failed_attempts],
            ]);
        } finally {
            $this->cleanUp($subscriptions, $products, $billingKeys, $portoneSubscriptionId, $productId, $plainKey);
        }
    }

    /**
     * Wait until the Workbench app records the subscription event for the PortOne subscription from a webhook.
     *
     * @return array{event: array<string, mixed>}
     */
    private function waitForSubscriptionEvent(string $eventClass, string $portoneSubscriptionId): array
    {
        $deadline = time() + self::WEBHOOK_TIMEOUT;

        while (time() < $deadline) {
            foreach ($this->readJsonLines(self::$observationDirectory.'/subscription-events.jsonl') as $event) {
                if (($event['event'] ?? null) === $eventClass && ($event['portoneSubscriptionId'] ?? null) === $portoneSubscriptionId && ($event['webhookId'] ?? null) !== null) {
                    return ['event' => $event];
                }
            }

            usleep(250_000);
        }

        throw new \RuntimeException("Timed out waiting for {$eventClass} of {$portoneSubscriptionId}.");
    }

    private function cleanUp(SubscriptionClient $subscriptions, SubscriptionProductClient $products, BillingKeyClient $billingKeys, ?string $subscriptionId, string $productId, ?string $plainKey): void
    {
        $steps = [fn () => $products->archiveSubscriptionProduct(productId: $productId)];

        if ($subscriptionId !== null) {
            array_unshift($steps, fn () => $subscriptions->cancelSubscription(subscriptionId: $subscriptionId));
        }

        if ($plainKey !== null) {
            $steps[] = fn () => $billingKeys->deleteBillingKey(billingKey: $plainKey, reason: 'T-062 live test cleanup');
        }

        foreach ($steps as $step) {
            try {
                $step();
            } catch (Throwable) {
                // Nothing else to undo for a step that cannot run.
            }
        }
    }

    private static function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
