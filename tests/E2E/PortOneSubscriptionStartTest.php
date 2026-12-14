<?php

declare(strict_types=1);

namespace Tests\E2E;

use Cable8mm\LaravelPortone\Coupon;
use Cable8mm\LaravelPortone\DiscountDuration;
use Cable8mm\LaravelPortone\Events\PaymentCompleted;
use Cable8mm\LaravelPortone\Events\SubscriptionEvent;
use Cable8mm\LaravelPortone\Exceptions\InvalidCouponException;
use Cable8mm\LaravelPortone\Models\BillingKey;
use Cable8mm\LaravelPortone\Models\Customer;
use Cable8mm\LaravelPortone\Models\Payment;
use Cable8mm\LaravelPortone\Models\SubscriptionItem;
use Cable8mm\LaravelPortone\PaymentGateway;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\PortonePhp\Client\BillingKeyClient;
use Cable8mm\PortonePhp\Client\SubscriptionClient;
use Cable8mm\PortonePhp\Client\SubscriptionProductClient;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Throwable;
use Workbench\Database\Factories\UserFactory;

/**
 * T-061: a live subscription start through the Package (EL-079, FR-168 to FR-171, FR-187, SF-19).
 *
 * The test issues a test-card billing key through the PortOne API (the T-057 and T-058 probes did the same with the
 * PORTONE_E2E_* card values of the local .env file) and stores it as an ISSUED record, creates two monthly products,
 * and calls subscribe() with quantities 1 and 2. The Subscription record, its items, and the Payment record of the first
 * invoice must match PortOne. A Coupon with an unknown discount is refused before any write. Everything the test created
 * at PortOne is cancelled, archived, or deleted at the end. No billing key or card value is recorded.
 */
class PortOneSubscriptionStartTest extends TestCase
{
    private const OBSERVATION = 'portone-subscription-start-observation.json';

    public function test_live_subscribe_starts_a_subscription_whose_first_invoice_is_paid(): void
    {
        $apiSecret = (string) config('portone.api_secret');
        self::assertNotSame('', $apiSecret, 'PORTONE_API_SECRET must be set in the local .env file.');
        $channelKey = self::env('PORTONE_E2E_CHANNEL_KEY');
        $card = array_filter([
            'number' => self::env('PORTONE_E2E_CARD_NUMBER'),
            'expiryYear' => self::env('PORTONE_E2E_CARD_EXPIRY_YEAR'),
            'expiryMonth' => self::env('PORTONE_E2E_CARD_EXPIRY_MONTH'),
            'birthOrBusinessRegistrationNumber' => self::env('PORTONE_E2E_BIRTH_OR_BUSINESS_NUMBER'),
            'passwordTwoDigits' => self::env('PORTONE_E2E_PASSWORD_TWO_DIGITS'),
        ]);

        if ($channelKey === null || ! isset($card['number'], $card['expiryYear'], $card['expiryMonth'])) {
            self::markTestSkipped('Set PORTONE_E2E_CHANNEL_KEY and the PORTONE_E2E_CARD_* test card values in the local .env file.');
        }

        $events = [];
        Event::listen([PaymentCompleted::class, 'Cable8mm\LaravelPortone\Events\Subscription*'], function (string|object $name, array $payload = []) use (&$events): void {
            $event = is_object($name) ? $name : $payload[0];
            $events[] = class_basename($event).($event instanceof SubscriptionEvent ? ' '.$event->subscription->status : '');
        });

        $suffix = bin2hex(random_bytes(4));
        $billingKeys = new BillingKeyClient($apiSecret);
        $products = new SubscriptionProductClient($apiSecret);
        $subscriptions = new SubscriptionClient($apiSecret);
        $productIds = ["t061-p1-{$suffix}", "t061-p2-{$suffix}"];
        $plainKey = null;
        $subscription = null;

        try {
            $issued = $billingKeys->issueBillingKey(method: ['card' => ['credential' => $card]], channelKey: $channelKey);
            $plainKey = $issued->billingKeyInfo->billingKey;

            foreach ($productIds as $index => $productId) {
                $products->createSubscriptionProduct(id: $productId, name: 'T-061 P'.($index + 1), pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 1000 * ($index + 1), currency: 'KRW');
            }

            $user = UserFactory::new()->create();
            $record = BillingKey::query()->create([
                'issue_id' => "t061-issue-{$suffix}",
                'billable_type' => $user->getMorphClass(),
                'billable_id' => (string) $user->getKey(),
                'customer_id' => $user->createOrGetPortOneCustomerId(),
                'issue_name' => 'T-061 test card',
                'billing_key' => Crypt::encryptString($plainKey),
                'status' => 'ISSUED',
                'issued_at' => now(),
            ]);

            // FR-187: an unknown discount is refused before the customer or the subscription is written.
            try {
                $user->subscribe($record->issue_id, 'T-061 Pro', [$productIds[0]], [new Coupon("t061-missing-{$suffix}", DiscountDuration::once())], false);
                self::fail('A Coupon with an unknown discount must be refused.');
            } catch (InvalidCouponException $exception) {
                self::assertSame("t061-missing-{$suffix}", $exception->discountId());
            }
            self::assertNull(Customer::query()->sole()->subscription_billing_key_id);

            $subscription = $user->subscribe($record->issue_id, 'T-061 Pro', [$productIds[0] => 1, $productIds[1] => 2], sendInvoiceEmail: false);

            $remote = $this->app->make(SubscriptionGateway::class)->subscription($subscription->portone_subscription_id);
            $invoices = $this->app->make(SubscriptionGateway::class)->subscriptionInvoices($subscription->portone_subscription_id);
            self::assertCount(1, $invoices);
            $invoice = $invoices[0];
            self::assertSame('PAID', $invoice['status'] ?? null);
            $paymentId = $invoice['payment']['paymentId'] ?? null;
            self::assertIsString($paymentId);

            self::assertSame(['ACTIVE', 'ACTIVE'], [$remote['status'] ?? null, $subscription->status]);
            self::assertSame('1 MONTH', $subscription->interval);
            self::assertSame($remote['nextBillingAt'] ?? null, $subscription->next_billing_at?->utc()->format('Y-m-d\TH:i:s\Z'));
            self::assertSame([[$productIds[0], 1], [$productIds[1], 2]], $subscription->items()->get()->map(fn (SubscriptionItem $item): array => [$item->product_id, $item->quantity])->all());
            self::assertSame($remote['items'] ?? null, [['productId' => $productIds[0], 'quantity' => 1], ['productId' => $productIds[1], 'quantity' => 2]]);
            self::assertSame($record->id, Customer::query()->sole()->subscription_billing_key_id);

            $payment = Payment::query()->where('payment_id', $paymentId)->sole();
            $lookup = $this->app->make(PaymentGateway::class)->lookup($paymentId);
            self::assertSame(['PAID', 5000, 5000, true, $subscription->id], [$payment->status, $invoice['totalAmount'] ?? null, $payment->paid_amount, $payment->for_subscription, $payment->subscription_id]);
            self::assertSame(['PAID', 5000], [$lookup->status, $lookup->totalAmount]);
            self::assertSame(['SubscriptionStarted ACTIVE', 'PaymentCompleted'], $events);

            $this->recordObservation(self::OBSERVATION, [
                'recordedAt' => gmdate(DATE_ATOM),
                'client' => 'cable8mm/portone-php through cable8mm/laravel-portone',
                'subscription' => [
                    'portoneStatus' => $remote['status'] ?? null,
                    'recordStatus' => $subscription->status,
                    'interval' => $subscription->interval,
                    'items' => $remote['items'] ?? null,
                    'recordItems' => $subscription->items()->get()->map(fn (SubscriptionItem $item): array => ['productId' => $item->product_id, 'quantity' => $item->quantity])->all(),
                    'sendInvoiceEmail' => $remote['sendInvoiceEmail'] ?? null,
                ],
                'firstInvoice' => [
                    'status' => $invoice['status'],
                    'sequence' => $invoice['sequence'] ?? null,
                    'totalAmount' => $invoice['totalAmount'] ?? null,
                    'paymentStatus' => $lookup->status,
                    'paymentRecordStatus' => $payment->status,
                    'forSubscription' => $payment->for_subscription,
                ],
                'events' => $events,
                'unknownCoupon' => 'InvalidCouponException before any write (SUBSCRIPTION_DISCOUNT_NOT_FOUND)',
            ]);
        } finally {
            $this->cleanUp($subscriptions, $products, $billingKeys, $subscription?->portone_subscription_id, $productIds, $plainKey);
        }
    }

    /**
     * Cancels the subscription, archives the products, and deletes the billing key at PortOne. A failed step does not
     * stop the others.
     *
     * @param  list<string>  $productIds
     */
    private function cleanUp(SubscriptionClient $subscriptions, SubscriptionProductClient $products, BillingKeyClient $billingKeys, ?string $subscriptionId, array $productIds, ?string $plainKey): void
    {
        $steps = [];

        if ($subscriptionId !== null) {
            $steps[] = fn () => $subscriptions->cancelSubscription(subscriptionId: $subscriptionId);
        }

        foreach ($productIds as $productId) {
            $steps[] = fn () => $products->archiveSubscriptionProduct(productId: $productId);
        }

        if ($plainKey !== null) {
            $steps[] = fn () => $billingKeys->deleteBillingKey(billingKey: $plainKey, reason: 'T-061 live test cleanup');
        }

        foreach ($steps as $step) {
            try {
                $step();
            } catch (Throwable) {
                // A product that was never created cannot be archived; nothing else to undo.
            }
        }
    }

    private static function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
