<?php

declare(strict_types=1);

namespace Tests\Unit;

use Cable8mm\LaravelPortone\Concerns\Billable;
use Cable8mm\LaravelPortone\Coupon;
use Cable8mm\LaravelPortone\DiscountDuration;
use Cable8mm\LaravelPortone\Events\PaymentEventSource;
use Cable8mm\LaravelPortone\Events\SubscriptionCancelled;
use Cable8mm\LaravelPortone\Events\SubscriptionDiscountApplied;
use Cable8mm\LaravelPortone\Events\SubscriptionDiscountRemoved;
use Cable8mm\LaravelPortone\Events\SubscriptionEnded;
use Cable8mm\LaravelPortone\Events\SubscriptionPaused;
use Cable8mm\LaravelPortone\Events\SubscriptionResumed;
use Cable8mm\LaravelPortone\Events\SubscriptionUnpaused;
use Cable8mm\LaravelPortone\Events\SubscriptionUpdated;
use Cable8mm\LaravelPortone\Exceptions\InvalidBillingKeyException;
use Cable8mm\LaravelPortone\Exceptions\InvalidCouponException;
use Cable8mm\LaravelPortone\Exceptions\InvalidSubscriptionStatusException;
use Cable8mm\LaravelPortone\Models\BillingKey;
use Cable8mm\LaravelPortone\Models\Customer;
use Cable8mm\LaravelPortone\Models\Subscription;
use Cable8mm\LaravelPortone\PortOneServiceProvider;
use Cable8mm\LaravelPortone\SubscriptionGateway;
use Cable8mm\LaravelPortone\SubscriptionOperations;
use Cable8mm\LaravelPortone\Testing\SignedWebhook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Throwable;

/**
 * T-063: subscription changes and coupons (SF-20; EL-081 to EL-083, EL-094 to EL-096, EL-098, EL-099, EL-105 to EL-110;
 * FR-181 to FR-189, FR-195; ERR-027, ERR-029, ERR-030; AC-124, AC-126 to AC-131, AC-133).
 *
 * The PortOne subscription is T-058 S1 (probes/2026-12-11-subscription-changes): items P1 x2 and P2 x1, nextBillingAt
 * 2027-01-11T03:03:00Z (12:03 in Asia/Seoul), and its discounts. How the fake gateway changes it is traced in
 * FakeSubscriptionGateway: updateSubscription (T-057 U4, T-058 U9 and U11, portone-php T-075), pause and resume
 * (PRODUCT_SPEC External Systems), addSubscriptionDiscount and removeSubscriptionDiscount (T-058 U8 and U9).
 */
class SubscriptionChangeTest extends TestCase
{
    private const S1 = 't058-s1-e8f40f18';

    private const P1 = 't058-p1-e8f40f18';

    private const P2 = 't058-p2-e8f40f18';

    private FakeSubscriptionGateway $portone;

    /** @var list<object> */
    private array $events = [];

    protected function getPackageProviders($app): array
    {
        return [PortOneServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('portone.webhook_secret', 'whsec_'.base64_encode(str_repeat('s', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [] as $migration) {
            $this->artisan('migrate', ['--path' => $migration, '--realpath' => true, '--force' => true])->assertExitCode(0);
        }

        Schema::create('subscription_change_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
        });

        $this->portone = new FakeSubscriptionGateway;
        $this->app->instance(SubscriptionGateway::class, $this->portone);
        $this->portone->subscriptions[self::S1] = $this->t058Active();
        $this->travelTo(Carbon::parse('2026-12-14 03:00:00'));

        Event::listen('Cable8mm\LaravelPortone\Events\Subscription*', function (string $name, array $payload): void {
            $this->events[] = $payload[0];
        });
    }

    public function test_cancel_ends_at_the_next_billing_date_in_seoul_once_and_resume_clears_it(): void
    {
        $subscription = $this->subscription();

        $this->assertSame($subscription, $subscription->cancel());
        $this->assertSame([['updateSubscription '.self::S1, ['endDate' => '2027-01-11']]], $this->writes());
        $this->assertSame(['ACTIVE', '2027-01-11'], [$subscription->status, $subscription->ends_at?->copy()->setTimezone('Asia/Seoul')->toDateString()]);
        $this->assertSame([SubscriptionCancelled::class], $this->eventClasses());

        $this->reset();
        $subscription->cancel();
        $this->assertSame([], $this->writes());
        $this->assertSame([], $this->events);

        $subscription->resume();
        $this->assertSame([['updateSubscription '.self::S1, ['endDate' => null]]], $this->writes());
        $this->assertSame([null, '2027-01-11 03:03:00'], [$subscription->ends_at, $subscription->next_billing_at?->toDateTimeString()]);
        $this->assertSame([SubscriptionResumed::class], $this->eventClasses());

        $this->reset();
        $this->assertInstanceOf(InvalidSubscriptionStatusException::class, $this->caught(fn () => $subscription->resume()));
        $this->assertSame([], $this->writes());
    }

    public function test_cancel_now_ends_the_subscription_and_an_ended_record_refuses_every_change(): void
    {
        $subscription = $this->subscription();

        $subscription->cancelNow();

        $this->assertSame(['cancelSubscription '.self::S1], $this->writes());
        $this->assertSame('ENDED', $subscription->status);
        $this->assertContains(SubscriptionEnded::class, $this->eventClasses());

        $this->reset();
        $before = $subscription->fresh()?->toArray();
        $calls = [
            fn () => $subscription->cancel(),
            fn () => $subscription->resume(),
            fn () => $subscription->cancelNow(),
            fn () => $subscription->pause(),
            fn () => $subscription->unpause(),
            fn () => $subscription->changeBillingKey('issue-1'),
            fn () => $subscription->swap([self::P1]),
            fn () => $subscription->updateQuantity(self::P1, 3),
            fn () => $subscription->addProduct(self::P2),
            fn () => $subscription->removeProduct(self::P2),
            fn () => $subscription->applyCoupon(new Coupon('t058-d-percent-e8f40f18', DiscountDuration::once())),
            fn () => $subscription->removeCoupon('t058-d-percent-e8f40f18'),
            fn () => $subscription->changeBillingDate(Carbon::parse('2026-12-20')),
            fn () => $subscription->sendInvoiceEmails(true),
        ];

        foreach ($calls as $index => $call) {
            $this->assertInstanceOf(InvalidSubscriptionStatusException::class, $this->caught($call), (string) $index);
        }

        $this->assertSame([], $this->writes());
        $this->assertSame($before, $subscription->fresh()?->toArray());
        $this->assertSame([], $this->events);
    }

    public function test_pause_and_unpause(): void
    {
        $subscription = $this->subscription();

        $subscription->pause();
        $this->assertSame(['pauseSubscription '.self::S1], $this->writes());
        $this->assertSame('PAUSED', $subscription->status);
        $this->assertSame([SubscriptionPaused::class], $this->eventClasses());
        $this->assertInstanceOf(InvalidSubscriptionStatusException::class, $this->caught(fn () => $subscription->pause()));
        $this->assertInstanceOf(InvalidSubscriptionStatusException::class, $this->caught(fn () => $subscription->changeBillingDate(Carbon::parse('2026-12-20'))));

        $this->reset();
        $subscription->unpause();
        $this->assertSame(['resumeSubscription '.self::S1], $this->writes());
        $this->assertSame('ACTIVE', $subscription->status);
        $this->assertSame([SubscriptionUnpaused::class], $this->eventClasses());
        $this->assertInstanceOf(InvalidSubscriptionStatusException::class, $this->caught(fn () => $subscription->unpause()));
    }

    public function test_item_changes_send_the_complete_list_and_mirror_the_records(): void
    {
        $subscription = $this->subscription();

        $subscription->updateQuantity(self::P2, 3);
        $this->assertSame([['updateSubscription '.self::S1, ['items' => [['productId' => self::P1, 'quantity' => 2], ['productId' => self::P2, 'quantity' => 3]]]]], $this->writes());
        $this->assertSame([[self::P1, 2], [self::P2, 3]], $this->items($subscription));
        $this->assertSame([SubscriptionUpdated::class], $this->eventClasses());

        $this->reset();
        $subscription->addProduct('t058-p3-e8f40f18');
        $subscription->removeProduct(self::P1);
        $this->assertSame([[self::P2, 3], ['t058-p3-e8f40f18', 1]], $this->items($subscription));

        $this->reset();
        $subscription->swap([self::P1 => 4]);
        $this->assertSame([['updateSubscription '.self::S1, ['items' => [['productId' => self::P1, 'quantity' => 4]]]]], $this->writes());
        $this->assertSame([[self::P1, 4]], $this->items($subscription));

        $this->reset();
        foreach ([
            fn () => $subscription->removeProduct(self::P1),
            fn () => $subscription->swap([]),
            fn () => $subscription->swap([self::P1 => 0]),
            fn () => $subscription->updateQuantity(self::P1, 0),
            fn () => $subscription->updateQuantity(self::P2, 1),
            fn () => $subscription->addProduct(self::P2, 0),
            fn () => $subscription->removeProduct(self::P2),
        ] as $index => $call) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $this->caught($call), (string) $index);
        }
        $this->assertSame([], $this->writes());
    }

    public function test_apply_coupon_checks_the_discount_first_and_remove_coupon_removes_every_application(): void
    {
        $subscription = $this->subscription();
        $this->portone->discounts = [
            't058-d-percent-e8f40f18' => ['id' => 't058-d-percent-e8f40f18', 'name' => 'T-058 10%', 'type' => 'PERCENT', 'value' => 10, 'archived' => false],
            't058-d-archived-e8f40f18' => ['id' => 't058-d-archived-e8f40f18', 'name' => 'T-058 archived', 'type' => 'PERCENT', 'value' => 5, 'archived' => true],
            't058-d-amount-e8f40f18' => ['id' => 't058-d-amount-e8f40f18', 'name' => 'T-058 300 KRW', 'type' => 'AMOUNT', 'value' => 300, 'redeemBy' => '2026-12-11', 'archived' => false],
        ];
        $this->portone->subscriptions[self::S1]['discounts'] = [];
        $subscription = app(SubscriptionOperations::class)->sync($subscription->id, PaymentEventSource::Subscription);
        $this->reset();

        $subscription->applyCoupon(new Coupon('t058-d-percent-e8f40f18', DiscountDuration::cycles(2)));
        $subscription->applyCoupon(new Coupon('t058-d-percent-e8f40f18', DiscountDuration::forever(), [self::P2]));

        $this->assertSame([
            'getSubscriptionDiscount t058-d-percent-e8f40f18',
            ['addSubscriptionDiscount '.self::S1, ['discountId' => 't058-d-percent-e8f40f18', 'appliesTo' => ['type' => 'SUBSCRIPTION'], 'duration' => ['type' => 'CYCLES', 'count' => 2]]],
        ], array_slice($this->portone->requests, 0, 2));
        $this->assertSame([['SUBSCRIPTION', 'ACTIVE', 2], ['PRODUCTS', 'ACTIVE', null]], array_map(static fn (array $discount): array => [$discount['appliesTo']['type'], $discount['status'], $discount['remainingCount'] ?? null], $subscription->discounts));
        $this->assertSame([SubscriptionDiscountApplied::class, SubscriptionDiscountApplied::class], $this->eventClasses());

        $this->reset();
        foreach (['t058-d-archived-e8f40f18', 't058-d-amount-e8f40f18', 't058-d-missing'] as $discountId) {
            $exception = $this->caught(fn () => $subscription->applyCoupon(new Coupon($discountId, DiscountDuration::once())));
            $this->assertInstanceOf(InvalidCouponException::class, $exception);
            $this->assertSame($discountId, $exception->discountId());
        }
        $this->assertSame(['getSubscriptionDiscount t058-d-archived-e8f40f18', 'getSubscriptionDiscount t058-d-amount-e8f40f18', 'getSubscriptionDiscount t058-d-missing'], $this->portone->requests);

        $this->reset();
        $subscription->removeCoupon('t058-d-percent-e8f40f18');
        $this->assertSame(['removeSubscriptionDiscount '.self::S1.' t058-d-percent-e8f40f18'], $this->writes());
        $this->assertSame([], $subscription->discounts);
        $this->assertSame([SubscriptionDiscountRemoved::class, SubscriptionDiscountRemoved::class], $this->eventClasses());
    }

    public function test_billing_date_and_invoice_email(): void
    {
        $subscription = $this->subscription();

        $subscription->changeBillingDate(Carbon::parse('2026-12-20 16:00:00'));
        $this->assertSame([['updateSubscription '.self::S1, ['nextBillingDate' => '2026-12-21']]], $this->writes());
        $this->assertSame('2026-12-21 03:03:00', $subscription->next_billing_at?->toDateTimeString());

        $this->reset();
        $subscription->sendInvoiceEmails(true);
        $this->assertSame([['updateSubscription '.self::S1, ['sendInvoiceEmail' => true]]], $this->writes());
        $this->assertTrue($subscription->send_invoice_email);
    }

    public function test_change_billing_key_registers_the_new_key_and_payment_method_revoked_clears_it(): void
    {
        $subscription = $this->subscription();
        $user = ChangeUser::query()->sole();
        $issued = $this->billingKey($user, 'issue-2', 'ISSUED');
        $deleted = $this->billingKey($user, 'issue-3', 'DELETED');

        $this->assertInstanceOf(InvalidBillingKeyException::class, $this->caught(fn () => $subscription->changeBillingKey($deleted->issue_id)));
        $this->assertInstanceOf(InvalidBillingKeyException::class, $this->caught(fn () => $subscription->changeBillingKey('missing')));
        $this->assertSame([], $this->writes());

        $subscription->changeBillingKey($issued->issue_id);

        $this->assertSame(['createSubscriptionCustomer '.$user->portOneId(), 'getSubscription '.self::S1, 'getSubscriptionInvoices '.self::S1], $this->portone->requests);
        $this->assertSame($issued->id, Customer::query()->sole()->subscription_billing_key_id);

        $body = json_encode(['type' => 'Customer.PaymentMethodRevoked', 'timestamp' => '2026-12-10T07:14:06.107942Z', 'data' => ['storeId' => 'store-720c15ca-0a45-4811-9e40-c8321ca05e8e', 'customerId' => $user->portOneId()]], JSON_THROW_ON_ERROR);
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach (SignedWebhook::headers($body) as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $this->call('POST', route('portone.webhook', absolute: false), [], [], [], $server, $body)->assertOk();

        $this->assertNull(Customer::query()->sole()->subscription_billing_key_id);
    }

    private function subscription(): Subscription
    {
        $user = ChangeUser::query()->create(['name' => 'Hong']);
        $user->createOrGetPortOneCustomerId();

        $record = Subscription::query()->create([
            'billable_type' => $user->getMorphClass(),
            'billable_id' => (string) $user->getKey(),
            'portone_subscription_id' => self::S1,
            'name' => 'Pro',
            'status' => 'INCOMPLETE',
            'discounts' => [],
        ]);
        $record = app(SubscriptionOperations::class)->sync($record->id, PaymentEventSource::Subscription);
        $this->reset();

        return $record;
    }

    private function billingKey(ChangeUser $user, string $issueId, string $status): BillingKey
    {
        return BillingKey::query()->create([
            'issue_id' => $issueId, 'billable_type' => $user->getMorphClass(), 'billable_id' => (string) $user->getKey(),
            'customer_id' => $user->portOneId(), 'issue_name' => 'Card', 'billing_key' => Crypt::encryptString('billing-key-'.$issueId), 'status' => $status, 'issued_at' => now(),
        ]);
    }

    /** @return list<array{0: string, 1: int}> */
    private function items(Subscription $subscription): array
    {
        return $subscription->items()->get()->map(static fn ($item): array => [$item->product_id, $item->quantity])->values()->all();
    }

    /**
     * The requests other than the reads of the sync (getSubscription, getSubscriptionInvoices).
     *
     * @return list<string|array{0: string, 1: array<string, mixed>}>
     */
    private function writes(): array
    {
        return array_values(array_filter($this->portone->requests, static fn (string|array $request): bool => ! is_string($request) || ! str_starts_with($request, 'getSubscription')));
    }

    private function reset(): void
    {
        $this->portone->requests = [];
        $this->events = [];
    }

    /**
     * @return list<class-string>
     *
     * @phpstan-impure
     */
    private function eventClasses(): array
    {
        return array_map(static fn (object $event): string => $event::class, $this->events);
    }

    private function caught(\Closure $operation): ?Throwable
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function t058Active(): array
    {
        return ['id' => self::S1, 'customerId' => 't058-c1-e8f40f18', 'items' => [['productId' => self::P1, 'quantity' => 2], ['productId' => self::P2, 'quantity' => 1]], 'interval' => ['unit' => 'MONTH', 'count' => 1], 'billStartDate' => '2026-12-11', 'anchorDate' => '2026-12-11', 'anchorTime' => '12:03', 'lastBilledAt' => '2026-12-11T03:03:59.963613Z', 'nextBillingAt' => '2027-01-11T03:03:00Z', 'discounts' => [], 'sendInvoiceEmail' => false, 'status' => 'ACTIVE', 'metadata' => [], 'paymentOptions' => [], 'isTest' => true];
    }
}

class ChangeUser extends Model
{
    use Billable;

    protected $table = 'subscription_change_users';

    public $timestamps = false;

    protected $guarded = [];
}
