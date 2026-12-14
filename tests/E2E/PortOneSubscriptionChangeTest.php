<?php

declare(strict_types=1);

namespace Tests\E2E;

use Cable8mm\LaravelPortone\Coupon;
use Cable8mm\LaravelPortone\DiscountDuration;
use Cable8mm\LaravelPortone\Events\SubscriptionEvent;
use Cable8mm\LaravelPortone\Models\BillingKey;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\Models\SubscriptionItem;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\PortonePhp\Client\BillingKeyClient;
use Cable8mm\PortonePhp\Client\SubscriptionClient;
use Cable8mm\PortonePhp\Client\SubscriptionDiscountClient;
use Cable8mm\PortonePhp\Client\SubscriptionProductClient;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Throwable;
use Workbench\Database\Factories\UserFactory;

/**
 * T-063: live subscription changes (SF-20; FR-181 to FR-188).
 *
 * A Package subscription is started with a test-card billing key issued through the PortOne API (as in T-061). Each
 * change is then called on the Subscription record, and after each call the record must match getSubscription:
 * quantity change, product swap, a PERCENT coupon applied and removed, billing date change, cancel at period end and
 * resume, pause and unpause, and cancelNow. Everything the test created at PortOne is removed at the end.
 */
class PortOneSubscriptionChangeTest extends TestCase
{
    private const OBSERVATION = 'portone-subscription-change-observation.json';

    public function test_every_change_matches_portone_after_the_call(): void
    {
        $apiSecret = (string) config('portone.api_secret');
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
        Event::listen('Cable8mm\LaravelPortone\Events\Subscription*', function (string $name, array $payload) use (&$events): void {
            $event = $payload[0];
            $events[] = class_basename($event).($event instanceof SubscriptionEvent ? ' '.$event->subscription->status : '');
        });

        $suffix = bin2hex(random_bytes(4));
        $billingKeys = new BillingKeyClient($apiSecret);
        $products = new SubscriptionProductClient($apiSecret);
        $discounts = new SubscriptionDiscountClient($apiSecret);
        $subscriptions = new SubscriptionClient($apiSecret);
        [$p1, $p2] = ["t063-p1-{$suffix}", "t063-p2-{$suffix}"];
        $discountId = "t063-d-percent-{$suffix}";
        $plainKey = null;
        $subscription = null;
        $steps = [];

        try {
            $plainKey = $billingKeys->issueBillingKey(method: ['card' => ['credential' => $card]], channelKey: $channelKey)->billingKeyInfo->billingKey;
            $products->createSubscriptionProduct(id: $p1, name: 'T-063 P1', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 1000, currency: 'KRW');
            $products->createSubscriptionProduct(id: $p2, name: 'T-063 P2', pricingType: 'RECURRING', interval: ['unit' => 'MONTH', 'count' => 1], amount: 2000, currency: 'KRW');
            $discounts->createSubscriptionDiscount(id: $discountId, name: 'T-063 10%', type: 'PERCENT', value: 10);

            $user = UserFactory::new()->create();
            $record = BillingKey::query()->create([
                'issue_id' => "t063-issue-{$suffix}",
                'billable_type' => $user->getMorphClass(),
                'billable_id' => (string) $user->getKey(),
                'customer_id' => $user->createOrGetPortOneCustomerId(),
                'issue_name' => 'T-063 test card',
                'billing_key' => Crypt::encryptString($plainKey),
                'status' => 'ISSUED',
                'issued_at' => now(),
            ]);

            $subscription = $user->subscribe($record->issue_id, 'T-063 Pro', [$p1], sendInvoiceEmail: false);
            $steps['subscribe'] = $this->matchPortOne($subscription);

            $subscription->updateQuantity($p1, 2);
            $steps['updateQuantity'] = $this->matchPortOne($subscription);
            self::assertSame([['productId' => $p1, 'quantity' => 2]], $steps['updateQuantity']['items']);

            $subscription->swap([$p2 => 1]);
            $steps['swap'] = $this->matchPortOne($subscription);
            self::assertSame([['productId' => $p2, 'quantity' => 1]], $steps['swap']['items']);

            $subscription->applyCoupon(new Coupon($discountId, DiscountDuration::cycles(2)));
            $steps['applyCoupon'] = $this->matchPortOne($subscription);
            self::assertSame([[$discountId, 'SUBSCRIPTION', 'ACTIVE', 2]], array_map(static fn (array $discount): array => [$discount['discountId'], $discount['appliesTo']['type'], $discount['status'], $discount['remainingCount'] ?? null], $subscription->discounts));

            $subscription->removeCoupon($discountId);
            $steps['removeCoupon'] = $this->matchPortOne($subscription);
            self::assertSame([], $subscription->discounts);

            $date = now('Asia/Seoul')->addDays(3);
            $subscription->changeBillingDate($date);
            $steps['changeBillingDate'] = $this->matchPortOne($subscription);
            self::assertSame($date->toDateString(), $subscription->next_billing_at?->copy()->setTimezone('Asia/Seoul')->toDateString());

            $subscription->cancel();
            $steps['cancel'] = $this->matchPortOne($subscription);
            self::assertSame($date->toDateString(), $steps['cancel']['endDate']);

            $subscription->resume();
            $steps['resume'] = $this->matchPortOne($subscription);
            self::assertNull($steps['resume']['endDate']);
            self::assertNull($subscription->ends_at);

            $subscription->pause();
            $steps['pause'] = $this->matchPortOne($subscription);
            self::assertSame('PAUSED', $subscription->status);

            $subscription->unpause();
            $steps['unpause'] = $this->matchPortOne($subscription);
            self::assertSame('ACTIVE', $subscription->status);

            $subscription->cancelNow();
            $steps['cancelNow'] = $this->matchPortOne($subscription);
            self::assertSame(['ENDED', 'CANCELED'], [$subscription->status, $subscription->end_reason]);

            self::assertSame([
                'SubscriptionStarted ACTIVE',
                'SubscriptionUpdated ACTIVE',
                'SubscriptionUpdated ACTIVE',
                'SubscriptionDiscountApplied ACTIVE',
                'SubscriptionDiscountRemoved ACTIVE',
                'SubscriptionCancelled ACTIVE',
                'SubscriptionResumed ACTIVE',
                'SubscriptionPaused PAUSED',
                'SubscriptionUnpaused ACTIVE',
                'SubscriptionEnded ENDED',
            ], $events);

            $this->recordObservation(self::OBSERVATION, [
                'recordedAt' => gmdate(DATE_ATOM),
                'client' => 'cable8mm/portone-php through cable8mm/laravel-portone',
                'steps' => array_map(static fn (array $step): array => array_diff_key($step, ['nextBillingAt' => true]), $steps),
                'events' => $events,
            ]);
        } finally {
            $this->cleanUp($subscriptions, $products, $discounts, $billingKeys, $subscription, [$p1, $p2], $discountId, $plainKey);
        }
    }

    /**
     * Read the PortOne subscription and check that the record mirrors it.
     *
     * @return array{status: mixed, items: mixed, discountIds: list<mixed>, endDate: mixed, nextBillingAt: mixed}
     */
    private function matchPortOne(Subscription $subscription): array
    {
        $remote = $this->app->make(SubscriptionGateway::class)->subscription($subscription->portone_subscription_id);
        $fresh = $subscription->fresh();
        self::assertNotNull($fresh);

        self::assertSame($remote['status'] ?? null, $fresh->status === 'PAST_DUE' ? 'ACTIVE' : $fresh->status);
        self::assertSame(
            array_map(static fn (array $item): array => [$item['productId'], $item['quantity']], $remote['items'] ?? []),
            $fresh->items()->get()->map(static fn (SubscriptionItem $item): array => [$item->product_id, $item->quantity])->all(),
        );
        self::assertSame(array_column($remote['discounts'] ?? [], 'discountId'), array_column($fresh->discounts ?? [], 'discountId'));
        self::assertSame($remote['endDate'] ?? null, $fresh->ends_at?->copy()->setTimezone('Asia/Seoul')->toDateString());
        self::assertSame($remote['nextBillingAt'] ?? null, $fresh->next_billing_at?->utc()->format('Y-m-d\TH:i:s\Z'));

        return [
            'status' => $remote['status'] ?? null,
            'items' => $remote['items'] ?? null,
            'discountIds' => array_column($remote['discounts'] ?? [], 'discountId'),
            'endDate' => $remote['endDate'] ?? null,
            'nextBillingAt' => $remote['nextBillingAt'] ?? null,
        ];
    }

    /**
     * @param  list<string>  $productIds
     */
    private function cleanUp(SubscriptionClient $subscriptions, SubscriptionProductClient $products, SubscriptionDiscountClient $discounts, BillingKeyClient $billingKeys, ?Subscription $subscription, array $productIds, string $discountId, ?string $plainKey): void
    {
        $steps = [];

        if ($subscription !== null && $subscription->fresh()?->status !== 'ENDED') {
            $steps[] = fn () => $subscriptions->cancelSubscription(subscriptionId: $subscription->portone_subscription_id);
        }

        foreach ($productIds as $productId) {
            $steps[] = fn () => $products->archiveSubscriptionProduct(productId: $productId);
        }

        $steps[] = fn () => $discounts->archiveSubscriptionDiscount(discountId: $discountId);

        if ($plainKey !== null) {
            $steps[] = fn () => $billingKeys->deleteBillingKey(billingKey: $plainKey, reason: 'T-063 live test cleanup');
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
