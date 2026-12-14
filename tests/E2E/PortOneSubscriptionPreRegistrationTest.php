<?php

declare(strict_types=1);

namespace Tests\E2E;

use Cable8mm\LaravelPortone\Events\PaymentCompleted;
use Cable8mm\LaravelPortone\Events\SubscriptionStarted;
use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\PortonePhp\Client\BillingKeyClient;
use Cable8mm\PortonePhp\Client\SubscriptionClient;
use Cable8mm\PortonePhp\Client\SubscriptionCustomerClient;
use Cable8mm\PortonePhp\Client\SubscriptionProductClient;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Throwable;
use Workbench\Database\Factories\UserFactory;

/**
 * T-064: live subscription pre-registration (EL-103, EL-104, FR-190, FR-191, FLOW-009, AC-132).
 *
 * The Package pre-registers a subscription; the Workbench page passes registrationParameters() to the browser
 * subscription registration SDK, and the human registers the test card in the KCP window. The webhooks that follow
 * reach the Workbench app through the cloudflared tunnel and make the record ACTIVE with SubscriptionStarted and a
 * PAID first invoice payment with PaymentCompleted from the webhook. Everything the test created at PortOne is removed
 * at the end.
 */
class PortOneSubscriptionPreRegistrationTest extends TestCase
{
    private const OBSERVATION = 'portone-subscription-pre-registration-observation.json';

    /** Seconds to wait for a webhook after the registration. */
    private const WEBHOOK_TIMEOUT = 120;

    private static string $observationDirectory;

    public static function setUpBeforeClass(): void
    {
        self::$observationDirectory = sys_get_temp_dir().'/portone-subscription-pre-registration-'.bin2hex(random_bytes(6));
        mkdir(self::$observationDirectory);
        putenv('PORTONE_WEBHOOK_OBSERVATION_DIR='.self::$observationDirectory);
        $_ENV['PORTONE_WEBHOOK_OBSERVATION_DIR'] = $_SERVER['PORTONE_WEBHOOK_OBSERVATION_DIR'] = self::$observationDirectory;

        parent::setUpBeforeClass();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // EL-057 billing_channel_key; when it is unset the KCP test channel of T-059 (PORTONE_E2E_CHANNEL_KEY).
        $app['config']->set('portone.billing_channel_key', self::env('PORTONE_BILLING_CHANNEL_KEY') ?? self::env('PORTONE_E2E_CHANNEL_KEY'));
    }

    public function test_a_pre_registered_subscription_becomes_active_after_the_payer_registers_a_card(): void
    {
        $publicUrl = self::env('PORTONE_WEBHOOK_PUBLIC_URL') ?? '';

        if ($publicUrl === '' || config('portone.billing_channel_key') === null) {
            self::markTestSkipped('Set PORTONE_WEBHOOK_PUBLIC_URL (the cloudflared tunnel) and PORTONE_E2E_CHANNEL_KEY in the local .env file.');
        }

        self::assertNotEmpty(config('portone.webhook_secret'), 'PORTONE_WEBHOOK_SECRET must be set in the local .env file.');

        $apiSecret = (string) config('portone.api_secret');
        $suffix = bin2hex(random_bytes(4));
        $products = new SubscriptionProductClient($apiSecret);
        $productId = "t064-p1-{$suffix}";
        $subscription = null;
        $user = null;

        try {
            $products->createSubscriptionProduct(id: $productId, name: 'T-064 P1', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 1000, currency: 'KRW');

            $user = UserFactory::new()->create();
            $subscription = $user->preRegister('T-064 Pro', [$productId], sendInvoiceEmail: false);
            self::assertSame('INCOMPLETE', $subscription->status);
            self::assertNotSame($subscription->registration_secret, DB::table('portone_subscriptions')->where('id', $subscription->id)->value('registration_secret'), 'registration_secret must be stored encrypted.');
            $parameters = $subscription->registrationParameters();
            self::assertSame([config('portone.store_id'), config('portone.billing_channel_key'), $subscription->portone_subscription_id], [$parameters['storeId'], $parameters['channelKey'], $parameters['subscriptionId']]);

            $this->browse(function (Browser $browser) use ($user, $subscription, $publicUrl): void {
                $browser->loginAs($user)
                    ->visit(route('workbench.subscription', ['subscription' => $subscription->id], false))
                    ->waitFor('button#workbench-subscription-button:enabled')
                    ->click('#workbench-subscription-button');

                $this->instruct("Register a test card in the KCP window (subscription {$subscription->portone_subscription_id}). Confirm the PortOne webhook URL is {$publicUrl}.");
                $browser->waitFor('[data-workbench-subscription]:not([data-result="pending"])', self::PAYER_TIMEOUT);
                self::assertSame('registered', $browser->attribute('[data-workbench-subscription]', 'data-result'), 'The subscription registration did not complete.');
            });

            $this->instruct('Waiting for the subscription webhooks to reach the Workbench app.');
            $started = $this->waitForSubscriptionEvent(self::$observationDirectory, SubscriptionStarted::class, $subscription->portone_subscription_id, self::WEBHOOK_TIMEOUT);
            self::assertSame('ACTIVE', $started['event']['recordStatus']);

            $invoices = $this->app->make(SubscriptionGateway::class)->subscriptionInvoices($subscription->portone_subscription_id);
            self::assertCount(1, $invoices);
            $paymentId = $invoices[0]['payment']['paymentId'] ?? null;
            self::assertIsString($paymentId);
            $completed = $this->waitForPaymentEvent(self::$observationDirectory, PaymentCompleted::class, $paymentId);
            self::assertSame('webhook', $completed['event']['source'] ?? null);

            $final = $subscription->fresh();
            self::assertNotNull($final);
            self::assertSame(['ACTIVE', null], [$final->status, $final->registration_secret]);
            self::assertNull(DB::table('portone_subscriptions')->where('id', $subscription->id)->value('registration_secret'));
            $payment = Payment::query()->where('payment_id', $paymentId)->sole();
            self::assertSame(['PAID', 1000, true, $subscription->id], [$payment->status, $payment->amount, $payment->for_subscription, $payment->subscription_id]);

            $this->recordObservation(self::OBSERVATION, [
                'recordedAt' => gmdate(DATE_ATOM),
                'client' => 'cable8mm/portone-php through cable8mm/laravel-portone',
                'webhooks' => array_map(static fn (array $request): array => [
                    'type' => json_decode((string) ($request['body'] ?? ''), true)['type'] ?? null,
                    'status' => $request['response']['status'] ?? null,
                ], $this->readJsonLines(self::$observationDirectory.'/requests.jsonl')),
                'subscriptionEvents' => array_map(static fn (array $event): array => [
                    'event' => class_basename((string) $event['event']),
                    'recordStatus' => $event['recordStatus'],
                    'fromWebhook' => $event['webhookId'] !== null,
                ], $this->readJsonLines(self::$observationDirectory.'/subscription-events.jsonl')),
                'firstInvoice' => ['status' => $invoices[0]['status'] ?? null, 'sequence' => $invoices[0]['sequence'] ?? null, 'totalAmount' => $invoices[0]['totalAmount'] ?? null],
                'paymentRecord' => ['status' => $payment->status, 'amount' => $payment->amount, 'forSubscription' => $payment->for_subscription, 'completedBy' => $completed['event']['source']],
                'finalRecord' => ['status' => $final->status, 'registrationSecretCleared' => $final->registration_secret === null],
            ]);
        } finally {
            $this->cleanUp($apiSecret, $subscription?->portone_subscription_id, $user?->portOneId(), $productId);
        }
    }

    private function cleanUp(string $apiSecret, ?string $subscriptionId, ?string $customerId, string $productId): void
    {
        $subscriptions = new SubscriptionClient($apiSecret);
        $customers = new SubscriptionCustomerClient($apiSecret);
        $steps = [];

        if ($subscriptionId !== null) {
            $steps[] = fn () => $subscriptions->cancelSubscription(subscriptionId: $subscriptionId);
        }

        if ($customerId !== null) {
            // The billing key registered in the browser belongs to the subscription customer.
            $steps[] = function () use ($customers, $customerId, $apiSecret): void {
                $billingKey = $customers->getSubscriptionCustomer(customerId: $customerId)->customer['billingKey'] ?? null;
                $customers->revokeSubscriptionCustomerPaymentMethod(customerId: $customerId, reason: 'T-064 live test cleanup');

                if (is_string($billingKey)) {
                    (new BillingKeyClient($apiSecret))->deleteBillingKey(billingKey: $billingKey, reason: 'T-064 live test cleanup');
                }
            };
        }

        $steps[] = fn () => (new SubscriptionProductClient($apiSecret))->archiveSubscriptionProduct(productId: $productId);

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
